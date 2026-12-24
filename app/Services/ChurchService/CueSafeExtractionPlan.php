<?php

declare(strict_types=1);

namespace App\Services\ChurchService;

use App\Actions\HoldSectionForContentReview;
use App\Actions\TrimSermonLeadingQuiet;
use App\Data\ChurchServiceTranscript;
use App\Enums\ServiceSectionType;
use App\Enums\SoundClass;
use App\Exceptions\OutputEdgeTimingsMissing;
use App\Models\MediaProcessingLog;
use App\Models\ServiceSection;
use App\Models\Song;
use App\Services\ChurchService\Structure\DeadFeedInsideSection;
use App\Services\ChurchService\Structure\ServiceStructureValidator;
use App\Services\ChurchService\Structure\SongMusicalIntroduction;
use App\Services\ChurchService\Structure\SongSpeechEdges;
use App\Services\ChurchService\Structure\UntranscribedSpeechBeforeSection;
use App\Services\Media\Audio\AudioTimeline;
use App\Services\Media\Audio\LeadingQuietAssessment;
use App\Services\Media\Audio\RmsAnalysisService;
use App\Services\Media\Audio\SustainedNotes;
use App\Services\Media\Audio\SustainedNotesTrack;
use App\Services\Media\Audio\UntranscribedSpeechRecovery;
use App\Services\Processing\RequiredMediaOutputs;
use App\Services\Sermon\SermonExtractionPlanResolver;
use App\Support\ServiceArtifactDisk;
use App\Support\ServiceTimestamp;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Throwable;

/** Put output edges in measured word pauses; no-word windows retain whole-cue widening. */
class CueSafeExtractionPlan
{
    /** Seconds within which an output edge counts as sitting on a cue's boundary. */
    private const CUE_BOUNDARY_TOLERANCE = 0.05;

    /** How near the cut a wide-decode word must end to say the sentence already stops there. */
    private const SENTENCE_STOP_AT_CUT = 0.6;

    /**
     * An opening invitation or a reading's announcement (K19, T4): "do have your Bibles open at Luke
     * chapter 13", "Will you turn with me", "Deuteronomy chapter 24, verses 1-4". The singular "Bible"
     * is left out: a leader's handover names "the Bible reading" and is not the reading's.
     */
    private const OPENING_INVITATION = '/\\b(?:bibles|chapters?|verses?|turn\\s+(?:with|to|in)|open\\s+(?:at|to|your|with))\\b/iu';

    /** The Bible's books, as a regular-expression alternation. */
    private const BIBLE_BOOKS = 'genesis|exodus|leviticus|numbers|deuteronomy|joshua|judges|ruth|samuel|kings|chronicles|ezra|nehemiah|esther|job|psalms?|proverbs|ecclesiastes|song\\s+of\\s+(?:songs|solomon)|isaiah|jeremiah|lamentations|ezekiel|daniel|hosea|joel|amos|obadiah|jonah|micah|nahum|habakkuk|zephaniah|haggai|zechariah|malachi|matthew|mark|luke|john|acts|romans|corinthians|galatians|ephesians|philippians|colossians|thessalonians|timothy|titus|philemon|hebrews|james|peter|jude|revelation';

    /** The books of the Bible, as an announcement names them. */
    private const BIBLE_BOOK = '/\\b('.self::BIBLE_BOOKS.')\\b/iu';

    /** A clause that is only a reference: "Psalm 85.", "2 Chronicles chapter 30.", "Hosea and chapter 8". */
    private const BARE_REFERENCE = '/^(?:\\d\\s+)?(?:'.self::BIBLE_BOOKS.')(?:\\s+(?:and|chapters?|verses?|to|\\d+))*[\\s,]*[.!?]?$/iu';

    /**
     * How far after the next cue's start a K16 kept line's last word may be decoded and still be that line's:
     * whole-second cues ran 0.01–0.30 s ahead of the words at 1193, 1031 and 1375 (defect-fix plan F6, 10-30).
     */
    private const KEPT_WORD_CUE_DRIFT = 0.5;

    /**
     * A cut this near a kept word's decoded end is not clipping it: decodes end words early. The operator heard
     * cuts 0.02 s (1135, 3722.2 against 3722.22), 0.12 s (1154, 1623.4 against 1623.52) and 0.15 s (1135, 1586.22
     * against 1586.37) inside a decoded end as right; the heard defects are 0.3 s (249ce9a3) and 0.96 s (3c21ce64) in.
     */
    private const CLIPPED_WORD_MARGIN = 0.2;

    /** Seconds from the cue boundary within which its edge word must be heard to anchor the cut. */
    private const ANCHOR_REACH = 2.0;

    /** Words of the cue's opening or closing run that must be heard in order to anchor the cut. */
    private const ANCHOR_RUN = 3;

    /**
     * The audit reason for an edge on a cue boundary whose opening or closing run is heard more
     * than once within reach: the words cannot say which occurrence the cue starts or ends with.
     */
    public const AMBIGUOUS_CUE_ANCHOR = 'ambiguous_cue_anchor';

    /**
     * How far past a song's end its outro may run before the rule gives up and the word pause
     * places the edge as for speech.
     */
    private const SONG_END_REACH = 30.0;

    /**
     * A cue whose words come again this close by is a repeated line, not the onset of a
     * spoken phrase a held word may not run into (1023): the whole of a song end's reach.
     */
    private const HELD_WORD_REPEATED_CUE = self::SONG_END_REACH;

    /** A cue starting this close before a song's end can be the speech that ends it (1304's benediction). */
    private const SONG_END_LEAD = 0.5;

    /** Seconds of a song's own singing before its end that the pause ending it may reach back into. */
    private const SONG_END_PAUSE_REACH = 1.0;

    /** A cue mostly below the run's threshold is whisper hearing words in silence (1028's "Thank you."). */
    private const SILENT_CUE_SHARE = 0.8;

    /** Seconds below the threshold that count as the silence a song ends at. */
    private const SONG_END_SILENCE_SECONDS = 1.0;

    /** Seconds of the silence kept after the last sound, so the fade is not clipped. */
    private const SONG_END_SILENCE_TAIL = 0.3;

    /**
     * Seconds a spoken end keeps after its last word's decoded end. Decoded word ends run early:
     * 21 of the full pass's 22 endings ruled "word clipped" cut within 0.1 s of it, while no
     * ending with 0.2–0.5 s of tail was (operator listening, 2026-10-12).
     */
    private const SPOKEN_END_TAIL = 0.3;

    /**
     * Seconds after the last kept word's decoded end within which another decode's word with the same
     * text can start and be that word heard again, not the next one. 1070's Amen sounds 1628.7–1629.35;
     * two decodes heard it, 1628.78–1629.04 and 1629.07–1629.24 (operator 10-30: "B clips the
     * preachers amen").
     */
    private const SAME_WORD_GAP = 0.1;

    /**
     * Seconds below the levels threshold that make the same text two words: the congregation's Amen
     * answers the preacher's after a quiet (1202: 0.38 s, 1133: 0.72 s; both ruled right ending
     * before it), while one Amen heard by two decodes has none (1070).
     */
    private const SAME_WORD_QUIET = 0.1;

    /** Seconds without decoded words that can end an unpunctuated song announcement. */
    private const SONG_START_SENTENCE_PAUSE = 1.0;

    /**
     * Seconds past its decoded end a dropped sentence's last word may still sound (1023's "again",
     * 0.7 s). Sound running on longer is something else: the band playing in.
     */
    private const DROPPED_WORD_REACH = 1.0;

    /**
     * The quiet that shows the word dropped before a spoken start has stopped sounding, where the decode
     * heard a pause after it too: longer than a dip between syllables, shorter than 1302's 0.24 s.
     */
    private const DROPPED_WORD_QUIET = 0.15;

    /** How far a spoken end follows its last word's sound: every clipped end of the 22 December audit stopped within it. */
    private const LAST_WORD_REACH = 0.3;

    /** The stretch before a cut whose loudest sound is the last word's own level. */
    private const LAST_WORD_LEVEL_SECONDS = 0.6;

    /** Kept after the last word's sound has stopped, so its final consonant is whole. */
    private const LAST_WORD_LINGER = 0.05;

    /**
     * A cut this far under its last word's loudest sound is in the word's fade or the room, not inside it. Every clipped
     * end the 22 December audit heard was within 8 dB; ends ruled right on 981, 1142 and 1201 were not, or faded into room noise.
     */
    private const LAST_WORD_FADED = 12.0;

    /** A rise this far off the quietest point after the cut is another voice: the congregation's own "Amen" (948, 1190). */
    private const ANOTHER_VOICE_RISE = 8.0;

    /** One level covers this much sound from its time on, so a level this near before a cut can already hold what follows it. */
    private const LEVEL_FRAME = 0.02;

    /** A gap before another voice is this far under the last word's sound; less is a dip within speech (1320's "morning. And"). */
    private const GAP_BEFORE_ANOTHER_VOICE = 6.0;

    /** The decoder times a window's first word within this of the window's start, wherever in the window it was said. */
    private const WINDOW_FIRST_WORD = 0.2;

    /** How far past a spoken start a song's last note may take to die away. */
    private const SONG_TAIL_REACH = 10.0;

    /** A stretch this much music, by the classifier, is a song's last note and not speech over it: 13 of 817 starts on 22 December, none with a speaker in a second transcription. */
    private const SONG_TAIL_MUSIC = 0.7;

    /** A whole line that only tells people to sit: an arrangement, no part of the item it comes before (operator, 12-22). */
    private const SEATING_LINE = '/^((good|thank you|do|can|could|will|would|you|please|now)[\s,.]+)*(be seated|sit down|sit|take (your|a) seats?|have a seat)([\s,.]+(please|everyone|now))?[\s.,!?]*$/i';

    /** A detected start this near the recording's own beginning opens with it. */
    private const RECORDING_OPENING = 0.5;

    /** How far either side of the detected start the quiet before a first word is looked for. */
    private const FIRST_WORD_QUIET_REACH = 0.5;

    /** Seconds before a spoken part's start within which a song's end runs straight into it. */
    private const SONG_BEFORE_REACH = 2.0;

    /** Seconds a spoken end may move outward before the classifier is asked whether it moved into music. */
    private const MUSIC_MOVE_SECONDS = 1.0;

    /** Seconds of undecoded quiet at a window's opening that show a sentence began after it, not before. */
    private const OPENING_MARGIN_PAUSE = 0.5;

    /**
     * The shortest and longest fade of a song's sound into the speech after it (operator,
     * 2026-10-07): the fade spans the gap from the last sung sound, within these bounds, and ends
     * at the cut. A longer outro plays on until its last seconds.
     */
    private const SONG_END_FADE_MIN = 1.5;

    private const SONG_END_FADE_MAX = 4.0;

    /**
     * The classifier's speech score from which the window a transcript line opens in holds speech
     * over a song's last music. The five song ends heard right at the line's start with the fade
     * opened in windows of 0.25–0.49; the lines that open before anyone speaks (1012, 1111, 1216),
     * in 0.00–0.08. Over the round, any value from 0.1 to 0.25 moves the same ruled ends.
     */
    private const SPEECH_OVER_MUSIC = 0.2;

    /**
     * The classifier's music score from which that speech is over music, in the window the line
     * opens in or the one before it (the music can stop as a window ends: 971, 1259, 1363, 0.60–0.69
     * before). Every moved end has at least 0.22 (1104); 992 §163678, a song section of the leader
     * reading the words with the recording ending before the singing, has 0.02.
     */
    private const MUSIC_UNDER_SPEECH = 0.2;

    /**
     * How far before a song's end its singing may stop and speech start inside the section: the
     * window around the end reaches back over the cues touching it (1028 §1400's benediction
     * started 29 s before it, 1108 §1896's "Thank you, Aled" 15 s).
     */
    private const SONG_END_INSIDE_REACH = 30.0;

    /**
     * A decoded word longer than this is smeared over sound it was not said in (1108's "close"
     * over 7 s of outro, "Thank" over 10 s of silence); spoken words measured under 1.5 s.
     */
    private const LONGEST_HEARD_WORD = 1.5;

    /**
     * Words the classifier hears as speech come at speaking pace: every speech onset canary 12
     * misplaced began with two words under a second each ("May the", "That truly", "the
     * benediction"), while 1311 §4931's last sung line decoded as "was" (1.3 s) "a" "great" (1.8 s).
     */
    private const LONGEST_SPOKEN_WORD = 1.0;

    /**
     * The time a smeared opening word is taken to have been said in, each, before the first word
     * heard at speaking pace: 1250 §3131's "Marlene" before "is" (heard ≈1739.0, 10-29), 1326
     * §4134's "Well, I'm just" before "having" (ruled 610.13).
     */
    private const SMEARED_WORD_SECONDS = 0.33;

    /** A decode window margin before a word at least this long shows nothing was said there. */
    private const OBSERVED_GAP = 0.1;

    /**
     * An end on the next word's decoded onset moves into a quiet this many decibels under the sound
     * beside the cut: a decode dates a word from its first clear sound, so its onset is already
     * heard there (1288, 928, 1340, 1303; operator 10-29). Ends whose words run together dip
     * 12.6 dB or less and have no quiet to end in; the four heard ones dip 21.7 dB or more.
     */
    private const ONSET_DIP_DECIBELS = 20.0;

    /** How far before such an end its quiet is looked for. */
    private const ONSET_DIP_REACH = 0.25;

    /** Decibels over the speech threshold at which the next word's sound counts as up at the cut. */
    private const ONSET_HEARD_ABOVE = 10.0;

    /** How far past a kept word the next word's rising sound is looked for when an end is placed by sound (J1). */
    private const NEXT_WORD_REACH = 3.0;

    /**
     * A gap this long after a long word is observed whatever that word was: 1250 §4911's held
     * "all" before 6.9 s of outro. Shorter gaps after a smeared word are not (1304's "Music" ran
     * to 0.02 s before "In", 1108's "you" to 0.44 s before "Aled").
     */
    private const OBSERVED_PAUSE = 0.5;

    /** The shortest quiet an unresolved song end may sit in: a pause between phrases. */
    private const SONG_END_QUIET_SECONDS = 0.25;

    /**
     * The audit reason for a song end with nothing to say where speech after it starts: no heard
     * word, cue or classifier window before the reach. Whether the cut is right is a question, so
     * a consumer must not execute the plan unasked.
     */
    public const SONG_END_UNRESOLVED = 'song_end_onset_unresolved';

    /**
     * The audit reason for a song end at speech whose onset the evidence cannot establish (canary
     * 12, B1): its opening words are not heard, or only the cue or the classifier says where the
     * speech starts. Canary 13 refused 23 of 92 song ends this way. Its sound fades out instead
     * (operator, 2026-10-07): any unidentified words at the cut fade with the song, which sounds
     * deliberate, so the cut is no longer a question.
     */
    public const SONG_END_FADE = 'song_end_fade';

    /**
     * The audit reason for a song end where speech starts over its last music: the end is the
     * speech's first transcript line, and the music under it fades ({@see self::songEnd()}).
     */
    public const SONG_END_SPEECH_OVER_MUSIC = 'song_end_speech_over_music';

    /**
     * The audit reason for a song faded into speech no decodes agree on, whose outro the separated
     * voice track finds dying away before the talking ({@see SongEndOutro::endingFromTheVoiceTrack()}).
     * Like {@see SongEndSpeechOnset::REASON}, it keeps the cut it replaced.
     */
    public const SONG_END_VOICE_TRACK_TALKING = 'song_end_voice_track_talking';

    /** The reasons that move a song's end past a cut while the next item keeps that cut ({@see self::cutBeforeTheMove()}). */
    private const SONG_END_PAST_THE_CUT = [SongEndSpeechOnset::REASON, self::SONG_END_VOICE_TRACK_TALKING];

    /**
     * The audit reason for a cut widened over speech recovery left without words (F11): it goes
     * into both outputs bordering it (operator, 2026-10-06), since no edge rule can place it.
     */
    public const UNRESOLVED_INTERVAL = 'unresolved_interval_in_both';

    /**
     * The audit reason for a sermon end beside a song whose last spoken line leaves its thought
     * unfinished, where nothing shows the next line is speech: whether to cut there is asked.
     */
    public const SPOKEN_END_UNRESOLVED = 'spoken_end_thought_unresolved';

    /** The audit reason for a spoken start moved back to the first word of its sentence (J2). */
    public const SPOKEN_START_SENTENCE = 'spoken_start_sentence';

    /**
     * The audit reason for a spoken start that is not at the start of a sentence, with none to be
     * found within reach, or only inside music: where to start is asked (J2).
     */
    public const SPOKEN_START_UNRESOLVED = 'spoken_start_sentence_unresolved';

    /** The audit reason for a spoken start moved on to its first heard word, past silence or a smeared lead-in (J3). */
    public const SPOKEN_START_FIRST_WORD = 'spoken_start_first_word';

    /** A talk's start moved over a long opening silence ({@see LeadingQuietAssessment}). */
    public const TALK_LEADING_QUIET = 'talk_leading_quiet';

    /** A start taken off a first word the decoder timed at its window's start, over the sound of the item before. */
    public const SPOKEN_START_OFF_WINDOW_START = 'spoken_start_off_window_start';

    /** A start moved on past the last note of a song it opened on. */
    public const SPOKEN_START_AFTER_LAST_NOTE = 'spoken_start_after_last_note';

    /** A start put back at the recording's opening, whose first sentence it had been moved into. */
    public const RECORDING_JOINS_SENTENCE = 'recording_joins_sentence';

    /** A start in a pause this long, with the sentence's first word after it, is at a sentence start: speakers do not pause so within one. */
    private const SENTENCE_START_LONG_PAUSE = 3.0;

    /** The quiet after an Amen that a start waits out: shorter ones sit inside speech. */
    private const AMEN_QUIET_SECONDS = 1.0;

    /** How long after an Amen's decoded end that quiet may begin, since its sound can outlast the decode. */
    private const AMEN_QUIET_REACH = 0.3;

    /** How far before its first heard word a start is cut, where nothing smeared the word's timing. */
    private const FIRST_WORD_LEAD = 0.5;

    /** Allow for quiet opening words before the first strong speech frame (960, 1257). */
    private const SMEARED_START_SOUND_LEAD = 1.0;

    /** How far before the denoised stretch's first speech a split join's start may be cut. */
    private const SPLIT_START_MARGIN = 1.0;

    /** The audit reason of an edge of a split join ({@see self::splitJoinEdge()}). */
    public const SPLIT_JOIN_EDGE = 'split_join_edge';

    /** A word decoded over this long is smeared wherever it falls (68c88f92's "do", 17 s); no word is said so slowly. */
    private const SMEARED_ANYWHERE = 3.0;

    /** A pause this long before a word makes it a start when no sentence-final stop is in reach. */
    private const SENTENCE_START_PAUSE = 0.5;

    /** How far a start may sit from a word's edge and still be taken as beside it. */
    private const SENTENCE_START_SLACK = 0.05;

    /** Words decoded this close together, three of them at once, are stacked, not said ({@see self::stackedAfter()}). */
    private const STACKED_WORDS_SECONDS = 0.05;

    /** The share of the stretch a start moves back over that may be music: none is wanted (J2). */
    private const SENTENCE_START_MUSIC = 0.2;

    /** Where an operator's answers to refused edges are kept on the run. */
    public const EDGE_ANSWERS_KEY = 'unresolved_edge_answers';

    /** The audit reason for a refused edge an operator has answered; its old reason is kept. */
    public const OPERATOR_ANSWERED_EDGE = 'operator_answered_edge';

    /** The audit reason for an output edge the operator set by ear ({@see OutputEdgeAnswers}); the planner's own is kept. */
    public const OPERATOR_SET_EDGE = 'operator_set_edge';

    /** The audit reason for an operator's edge the plan cannot apply: the planner's edge stands, and the plan is invalid. */
    public const OPERATOR_EDGE_REFUSED = 'operator_edge_refused';

    /** Seconds within which a section's bound borders an unresolved interval. */
    private const INTERVAL_REACH = 0.5;

    /**
     * Seconds of dead feed a spoken edge may sit in before it moves to the sound: a pause between
     * items is shorter (operator, 2026-10-15). 1023's sermon opened on 16 s of a muted feed.
     */
    private const DEAD_FEED_SECONDS = 2.0;

    /**
     * How long live audio that reaches the run's threshold must last to count as sound. A quiet word
     * and a noise in a dead feed cannot be told apart by level: 1025's clipped last word (0.51 s,
     * peak −46 dB, 4 frames above a −51 dB threshold) matches the noises in 1023's dead stretch
     * (0.4 s, peak −45 dB, 1 frame above −49 dB), so both are kept and no word is lost (2026-10-15).
     */
    private const HEARD_SECONDS = 0.1;

    /** The shortest dead run an end moves back to: a single dropped frame is not where the feed died. */
    private const DEAD_FEED_RUN_SECONDS = 0.5;

    /** The share of a transcript cue's frames above the dropout floor that shows its words sound. */
    private const HEARD_CUE_LIVE_SHARE = 0.5;

    /** What a start moved out of a dead feed keeps before the first sound. */
    private const DEAD_FEED_LEAD = 0.3;

    /** Known RMS logs sample at least every 0.1 s; missing frames cannot prove digital zero. */
    private const SONG_SILENCE_MAXIMUM_SAMPLE_GAP = 0.1;

    /**
     * A change of song hidden by a broken transcript ({@see self::atSongChangeDip()}): the
     * transcript is read this far either side of the change, and one cue this long, or the same
     * line three times running, is not what was sung (1267's 30 s "Cumbered with the Lord of
     * care" cues; 1307's nine "Yes.").
     */
    private const SONG_CHANGE_TRANSCRIPT_REACH = 30.0;

    private const SONG_CHANGE_STRETCHED_CUE = 20.0;

    /** Where the quietest second is sought: before and after the detected change, and never this near either song's other edge. */
    private const SONG_CHANGE_SEARCH_BEFORE = 45.0;

    private const SONG_CHANGE_SEARCH_AFTER = 15.0;

    private const SONG_CHANGE_SONG_MINIMUM = 30.0;

    /**
     * Heard blind 10-20: of 24 such changes, the quietest second was right in all 8 where it lay
     * more than this before the cut, and a matter of taste or wrong where it lay after.
     */
    private const SONG_CHANGE_MOVE = 5.0;

    /** How far the quietest second falls below the median of the 30 s before it: 19.7 dB at least in those 8. */
    private const SONG_CHANGE_DEPTH = 15.0;

    /**
     * A section's own output: the section, or a talk with the reading it is answered to go with
     * ({@see TalkReadingPairing}), one span per section. The reading takes the pause before the
     * talk, so the two meet and play straight through, as a sermon's silent joins do. A talk's or song's
     * output takes the operator's start and end ({@see OutputEdgeAnswers}).
     *
     * @return array{segments: list<array{start_time: float, end_time: float}>, audio_segments?: list<array{start_time: float, end_time: float}>|null, cue_edge_widening: list<array<string, mixed>>, audio_fade_out: float|null, audio_voice_removal?: array{from: float, instruments: array{disk: string, path: string}, instruments_start: float}|null, dead_feed_excisions?: list<array<string, mixed>>, dead_feed_input_identity?: string}
     */
    public function forSection(ServiceSection $section, ?ChurchServiceTranscript $transcript = null): array
    {
        $sections = app(TalkReadingPairing::class)->sectionsCut($section);
        $spans = [];

        foreach ($sections as $index => $part) {
            $next = $sections[$index + 1] ?? null;
            $spans[] = ['start_time' => (float) $part->start_time, 'end_time' => $next === null ? (float) $part->end_time : (float) $next->start_time];
        }

        $plan = $this->forSpans(
            $section->processingLog,
            $spans,
            songEnds: $section->section_type === ServiceSectionType::Song,
            edgeAnswers: in_array($section->section_type, [ServiceSectionType::ShortTalk, ServiceSectionType::Song], true) ? OutputEdgeAnswers::of($section, $sections) : null,
            transcript: $transcript,
            songLyrics: $section->section_type === ServiceSectionType::Song ? $this->lyricsOf($section) : null,
        );
        if (! in_array($section->section_type, [ServiceSectionType::Sermon, ServiceSectionType::ShortTalk], true)) {
            return $plan;
        }
        if ($section->section_type === ServiceSectionType::ShortTalk) {
            $plan = [...$plan, ...$this->startingAtTheVoice($section->processingLog, $plan['segments'], $plan['cue_edge_widening'])];
        }
        $excision = app(DeadFeedExcision::class)->apply($section->processingLog, $sections, $plan['segments']);

        return [...$plan, ...$excision, 'dead_feed_input_identity' => app(DeadFeedExcision::class)->inputIdentity($section->processingLog)];
    }

    /**
     * A talk that opens on a long near-silence starts a second ahead of the voice, by the rule a sermon's cut follows
     * ({@see TrimSermonLeadingQuiet}). It is part of a talk's plan, not a step after it, because every
     * check on a talk's media compares it with this plan. A start the operator set stays.
     *
     * @param  list<array{start_time: float, end_time: float}>  $segments
     * @param  list<array<string, mixed>>  $audit
     * @return array{segments: list<array{start_time: float, end_time: float}>, cue_edge_widening: list<array<string, mixed>>}
     */
    private function startingAtTheVoice(MediaProcessingLog $log, array $segments, array $audit): array
    {
        $first = $segments[0] ?? null;
        $levels = $first === null ? null : $this->levels($log);
        if ($first === null || $levels === null || array_any($audit, static fn (array $entry): bool => $entry['edge'] === 'start'
            && $entry['span_index'] === 0 && in_array($entry['reason'], [self::OPERATOR_SET_EDGE, self::OPERATOR_ANSWERED_EDGE], true))) {
            return ['segments' => $segments, 'cue_edge_widening' => $audit];
        }
        $quiet = app(LeadingQuietAssessment::class)->assess($levels['samples'], $first['start_time'], $first['end_time'], app(OutputEdgeWordTimings::class)->cues($log));
        if ($quiet['new_start'] === null) {
            return ['segments' => $segments, 'cue_edge_widening' => $audit];
        }
        $audit[] = ['span_index' => 0, 'edge' => 'start', 'original_time' => $first['start_time'], 'time' => $quiet['new_start'],
            'seconds_added' => $quiet['new_start'] - $first['start_time'], 'seconds_moved' => $quiet['new_start'] - $first['start_time'],
            'window' => null, 'cue' => null, 'cues' => [], 'chosen_pause' => null, 'word_before' => null, 'word_after' => null,
            'reason' => self::TALK_LEADING_QUIET, 'leading_quiet' => $quiet, 'text_disagreement' => false];

        return ['segments' => [['start_time' => $quiet['new_start'], 'end_time' => $first['end_time']], ...array_slice($segments, 1)], 'cue_edge_widening' => $audit];
    }

    /**
     * Where the speech that ends each span would start, were the span a song: the edges whose word
     * timings {@see self::forSection()} reads for a song's end, beyond the span's own.
     *
     * @param  list<array{start_time: float, end_time: float}>  $spans
     * @return list<float>
     */
    public function songEndSpeechEdges(MediaProcessingLog $log, array $spans, ?ChurchServiceTranscript $transcript = null): array
    {
        $cues = $transcript->cues ?? app(OutputEdgeWordTimings::class)->cues($log);
        $levels = $this->levels($log);
        $timeline = $this->timeline($log);
        $starts = $this->songStarts($log);
        $edges = [];

        foreach ($spans as $span) {
            $end = (float) $span['end_time'];
            $cue = $this->speechAfterSong($cues, $end, $levels, $timeline, $this->singingStops($timeline, $end), $this->songAfter($starts, $end) !== null);

            if ($cue !== null) {
                $edges[] = $cue['start'];
            }
        }

        return $edges;
    }

    /**
     * @param  list<array{start_time: float, end_time: float}>  $spans
     * @param  bool  $songEnds  Each span is a song: its end runs on to silence or the next speech
     * @param  bool  $sermonEnd  The last span ends a sermon output: beside a song it ends where the banked introduction answer says (K16, {@see SermonSongIntroductionCheck})
     * @param  OutputEdgeAnswers|null  $edgeAnswers  The operator's start and end for this output, applied after every edge rule
     * @param  ChurchServiceTranscript|null  $transcript  Read-only candidate evidence; never installs a transcript on the run
     * @param  string|null  $songLyrics  The song's own lyrics, which protect its last sung word from the tail cut ({@see SongTailLastLyric})
     * @return array{segments: list<array{start_time: float, end_time: float}>, audio_segments: list<array{start_time: float, end_time: float}>|null, cue_edge_widening: list<array<string, mixed>>, audio_fade_out: float|null, audio_voice_removal?: array{from: float, instruments: array{disk: string, path: string}, instruments_start: float}|null, ended_before: list<array{start_time: float, end_time: float}>} `audio_segments`: a video run's MP3 spans where J4 splits a join the video keeps whole (J4b), else null; `ended_before`: the trailing parts a K16 end falls before, left out of the output; `audio_voice_removal`: where the song's voice gives way to its separated instruments (E29)
     */
    public function forSpans(MediaProcessingLog $log, array $spans, bool $songEnds = false, bool $sermonEnd = false, ?OutputEdgeAnswers $edgeAnswers = null, ?ChurchServiceTranscript $transcript = null, ?string $songLyrics = null, ?bool $splitJoins = null): array
    {
        $evidence = app(OutputEdgeWordTimings::class);
        $cues = $transcript->cues ?? $evidence->cues($log);
        $levels = $songEnds ? $this->levels($log) : null;
        $timeline = $songEnds || $sermonEnd ? $this->timeline($log) : null;
        // K16: a sermon followed by a song ends where the banked introduction answer says.
        $introduction = $sermonEnd ? app(SermonSongIntroductionCheck::class) : null;
        $introductionJoin = $introduction?->join($log, $spans);
        // The output as composed: the K16 question and the operator's answers are about it.
        $composedSpans = $spans;
        $introductionAnswer = $introductionJoin === null ? null : $introduction->read($log, $composedSpans);
        $keptLine = $introductionAnswer === null ? null : $this->whereKeptLineWasHeard($log, $cues, $this->atKeptCue($cues, $introductionAnswer), $introductionJoin['end']);
        // An earlier part with a song before the next part ends on its own last line the same way.
        $innerKeptLines = [];
        foreach ($introduction === null ? [] : $introduction->innerParts($log, $composedSpans) as $part) {
            $innerJoin = app(SermonSongIntroductionCheck::class)->join($log, $composedSpans, $part);
            $innerAnswer = app(SermonSongIntroductionCheck::class)->read($log, $composedSpans, $part);
            $innerKeptLines[$part] = $innerJoin === null || $innerAnswer === null ? null
                : $this->whereKeptLineWasHeard($log, $cues, $this->atKeptCue($cues, $innerAnswer), $innerJoin['end']);
        }
        // 962: the answer ends the sermon at its own last line, before a part of its own that follows
        // (the Lord's Prayer); the video ends there, so a part the end falls before is not in it.
        $endedBefore = [];
        while (($keptLine['end'] ?? null) !== null && count($spans) > 1 && $keptLine['end'] <= $spans[array_key_last($spans)]['start_time'] + 0.001) {
            $endedBefore = [$spans[array_key_last($spans)], ...$endedBefore];
            array_pop($spans);
        }
        $last = array_key_last($spans);
        $sectionSpans = $spans;
        // J4: on audio only, a join with more than 6 s of no voice is cut out, not played through.
        $audioOnly = ! $songEnds && ($splitJoins ?? ! app(RequiredMediaOutputs::class)->requiresMainVideo($log));
        $audit = [];
        /** @var list<array{start: float, end: float, word: string}>|null $heardWords */
        $heardWords = null;
        foreach ($spans as $index => &$span) {
            foreach (['start' => 'start_time', 'end' => 'end_time'] as $edge => $key) {
                $original = $span[$key];
                // Two parts that meet are one stretch of the output: no cut is made between them
                // (1050's reading ends where its sermon starts; placing both edges dropped the
                // sermon's first sentence).
                $neighbour = $edge === 'end' ? ($sectionSpans[$index + 1]['start_time'] ?? null) : ($sectionSpans[$index - 1]['end_time'] ?? null);
                $atSplitJoin = false;
                if ($neighbour !== null && abs($neighbour - $original) < 0.001) {
                    $atSplitJoin = $this->splitsAt($log, $original, $audioOnly);
                    if (! $atSplitJoin) {
                        continue;
                    }
                }
                $movedFrom = null;
                $besideSong = false;
                $thoughtComplete = true;
                $songIntroduction = null;
                $innerPart = $edge === 'end' && $index !== $last && array_key_exists($index, $innerKeptLines);
                if ($innerPart || ($edge === 'end' && $index === $last && $introductionJoin !== null)) {
                    $besideSong = true;
                    // Never asked is evidence not yet gathered, as undecoded words are: the edge
                    // step asks before it decodes. Asked with no line named leaves it to the operator.
                    $songIntroduction = ($innerPart ? $innerKeptLines[$index] : $keptLine)
                        ?? throw new OutputEdgeTimingsMissing(sprintf('edge_word_timings_missing: run %s has no answer on where its sermon ends beside the song (K16)', $log->processing_id));
                    $thoughtComplete = ($songIntroduction['end'] ?? null) !== null;
                    if ($thoughtComplete && abs($songIntroduction['end'] - $original) > 0.001) {
                        [$movedFrom, $original] = [$original, $songIntroduction['end']];
                    }
                }
                $time = $original;
                if ($atSplitJoin && ($placed = $this->splitJoinEdge($log, $original, $edge)) !== null) {
                    $span[$key] = $placed['time'];
                    $audit[] = ['span_index' => $index, 'edge' => $edge, 'original_time' => $original, 'time' => $placed['time'],
                        'seconds_added' => abs($placed['time'] - $original), 'seconds_moved' => $placed['time'] - $original,
                        'window' => null, 'cue' => null, 'cues' => [], 'chosen_pause' => $placed['chosen_pause'],
                        'word_before' => $placed['word_before'], 'word_after' => $placed['word_after'], 'reason' => self::SPLIT_JOIN_EDGE,
                        'sentence_check' => null, 'text_disagreement' => false, 'moved_beside_song_from' => null, 'song_introduction' => null];

                    continue;
                }
                $window = $evidence->timingWindow($cues, $original, $log->duration);
                if ($songEnds && $edge === 'end') {
                    $decision = $this->songEnd($log, $cues, $window, $original, $levels, $timeline,
                        start: max((float) $sectionSpans[$index]['start_time'], (float) $span['start_time']), lyrics: $songLyrics);
                    if ($decision !== null) {
                        $span[$key] = $decision['time'];
                        $audit[] = ['span_index' => $index, 'edge' => $edge, 'original_time' => $original,
                            'time' => $decision['time'], 'seconds_added' => abs($decision['time'] - $original),
                            'seconds_moved' => $decision['time'] - $original, 'window' => $window,
                            'cue' => $window['cues'][0] ?? null, 'cues' => $window['cues'] ?? [],
                            ...$decision, 'text_disagreement' => false];

                        continue;
                    }
                }
                if ($window !== null) {
                    $payload = $evidence->read($log, $window);
                    // A spoken edge is placed among speech: the decoder's "*music*" is no word of it (canary 163).
                    $words = $songEnds ? $payload['words'] : $payload['spoken_words'];
                    // J4: a phrase the decoder smeared over the dead air must not read as speech inside it (run 241).
                    $words = $atSplitJoin ? self::withoutSmear($words, $payload['tokens'] ?? $words) : $words;
                    if ($words !== []) {
                        $decision = $this->placedEdge($log, $words, $window, $cues, $original, $edge, $songEnds,
                            closingLine: $besideSong ? ($songIntroduction['line'] ?? null) : null,
                            untied: $besideSong && ($songIntroduction['ties_to_sermon'] ?? null) === false);
                        $sentenceStartMoved = false;
                        if ($songEnds && $edge === 'start') {
                            $afterSentence = $this->afterSongOpeningSentence($words, $window, $cues, $decision);
                            if ($afterSentence['time'] >= $span['end_time']) {
                                $afterSentence = $decision;
                            }
                            $sentenceWindow = $evidence->window($cues, $original, $log->duration, $log);
                            if ($sentenceWindow !== null && isset($sentenceWindow['window_rule'])) {
                                // A line that cannot have been said where it is timed is no sign that a
                                // sentence runs on past the decode (1005 §1240, an intro's invented 30 s line).
                                $said = array_values(array_filter($cues, static fn (array $cue): bool => ! TranscriptCueEvidence::isTimingSuspect($cue, $timeline)));
                                $sentenceWords = $this->sentenceEvidenceAtTiming($words, $evidence->read($log, $sentenceWindow)['words'], $sentenceWindow, $said);
                                $wideSentence = $this->afterSongOpeningSentence($sentenceWords, $sentenceWindow, $said, $afterSentence, textEvidence: true);
                                // Unknown wide text never retimes an existing cut. A confirmed stop can.
                                if ($wideSentence['time'] > $afterSentence['time']) {
                                    $afterSentence = $wideSentence;
                                }
                            }
                            if ($afterSentence['time'] > $decision['time'] && $afterSentence['time'] < $span['end_time']) {
                                $decision = $this->afterDroppedWordSounds($afterSentence, $this->levels($log));
                                $sentenceStartMoved = true;
                            }
                        }

                        if ($besideSong) {
                            $decision = $this->withTail($decision);
                        }
                        $reason = isset($decision['candidate_anchors']) ? self::AMBIGUOUS_CUE_ANCHOR
                            : ($sentenceStartMoved ? 'song_start_sentence' : 'word_pause');
                        $sentenceCheck = null;
                        if ($reason === 'word_pause') {
                            [$decision, $sentenceCheck] = $this->sentenceChecked($log, $cues, $words, $window, $original, $edge, $decision);
                            $reason = $sentenceCheck['moved'] ?? false ? 'sentence_check' : $reason;
                        }
                        // After the sentence check, whose banked answers are bound to the cut it was asked about.
                        if ($edge === 'start' && ! $songEnds) {
                            $decision = $this->afterClosingAmen($decision, $words);
                            if ($reason === 'word_pause' && ! ($sentenceCheck['asked'] ?? false)) {
                                $decision = $this->afterDroppedSentence($log, $cues, $original, $decision);
                            }
                            if ($reason === 'word_pause') {
                                $decision = $this->afterDroppedWordBeforeSpeech($log, $decision);
                            }
                        }
                        if ($edge === 'end' && ! $songEnds && ! $besideSong && $reason === 'word_pause' && ! ($sentenceCheck['asked'] ?? false)) {
                            $decision = $this->onToSentenceStop($log, $cues, $words, $original, $decision);
                        }
                        if ($edge === 'end') {
                            $heardWords ??= $evidence->heardWords($log, spokenOnly: ! $songEnds);
                            $endLevels = $levels ?? $this->levels($log);
                            $decision = $this->beforeWordHeardElsewhere($this->withSpokenEndTail($decision), $heardWords, $endLevels);
                            if ($besideSong && $thoughtComplete) {
                                $decision = $this->beforeNextLine($decision, $cues, $songIntroduction, $this->withWindow($words, $window), $endLevels);
                            }
                            $decision = $this->beforeNextWordSound($decision, $endLevels);
                            $decision = $songEnds ? $decision : $this->afterLastWordSounds($this->beforeWordInsideTheLast($decision, $endLevels), $endLevels);
                            $reason = ($decision['end_by_sound']['continuous_sound'] ?? false) ? self::SPOKEN_END_UNRESOLVED : $reason;
                            if (! $songEnds && ! $besideSong && $reason === 'word_pause' && $this->stopsInsideASentence($decision, $original)) {
                                $reason = self::SPOKEN_END_UNRESOLVED;
                            }
                        }
                        $span[$key] = $decision['time'];
                        $audit[] = ['span_index' => $index, 'edge' => $edge, 'original_time' => $movedFrom ?? $original,
                            'time' => $decision['time'], 'seconds_added' => abs($decision['time'] - ($movedFrom ?? $original)),
                            'seconds_moved' => $decision['time'] - ($movedFrom ?? $original), 'window' => $window,
                            'cue' => $window['cues'][0], 'cues' => $window['cues'],
                            ...$decision, 'reason' => $thoughtComplete ? $reason : self::SPOKEN_END_UNRESOLVED, 'sentence_check' => $sentenceCheck,
                            'text_disagreement' => $this->disagrees($words, $window['cues']),
                            'moved_beside_song_from' => $movedFrom, 'song_introduction' => $songIntroduction];

                        continue;
                    }
                }
                $included = [];
                do {
                    $before = $time;
                    foreach ($cues as $cue) {
                        // A cue of punctuation holds no words to keep whole (B2).
                        if (TranscriptCueEvidence::hasWords($cue) && $cue['start'] < $time - 0.001 && $cue['end'] > $time + 0.001) {
                            $time = $edge === 'start' ? min($time, $cue['start']) : max($time, $cue['end']);
                            if (! in_array($cue, $included, true)) {
                                $included[] = $cue;
                            }
                        }
                    }
                } while ($before !== $time);
                $lineDecision = $besideSong && $thoughtComplete ? $this->beforeNextLine(['time' => $time], $cues, $songIntroduction) : ['time' => $time];
                if ($edge === 'end' && ! $songEnds && ! $besideSong) {
                    $lineDecision = $this->afterItsLineSounds($cues, $lineDecision['time'], $this->levels($log));
                }
                $time = $lineDecision['time'];
                $span[$key] = $time;
                if ($time !== $original || $window !== null || $movedFrom !== null || ! $thoughtComplete) {
                    $included = array_values(array_filter($cues, static fn (array $cue): bool => $cue['start'] < max($time, $original) && $cue['end'] > min($time, $original)));
                    $audit[] = ['span_index' => $index, 'edge' => $edge, 'original_time' => $movedFrom ?? $original,
                        'time' => $time, 'seconds_added' => abs($time - ($movedFrom ?? $original)), 'seconds_moved' => $time - ($movedFrom ?? $original),
                        'cue' => $included[0] ?? ($window['cues'][0] ?? null), 'cues' => $included,
                        'window' => $window, 'chosen_pause' => null, 'word_before' => null, 'word_after' => null, ...$lineDecision,
                        'reason' => $thoughtComplete ? 'no_words_whole_cue' : self::SPOKEN_END_UNRESOLVED, 'text_disagreement' => false, 'moved_beside_song_from' => $movedFrom, 'song_introduction' => $songIntroduction];
                }
            }
        }
        unset($span);
        if (! $songEnds) {
            $spans = $this->afterSongSound($log, $cues, $sectionSpans, $spans, $audit);
            $spans = $this->keepingTheSentenceTheRecordingJoins($log, $cues, $sectionSpans, $spans, $audit);
            $spans = $this->withSentenceStarts($log, $cues, $sectionSpans, $spans, $audit);
            $spans = $this->withAudibleCueOpenings($log, $evidence, $cues, $spans, $audit);
            $spans = $this->pastTheSongsLastNote($log, $cues, $sectionSpans, $spans, $audit);
        }
        $spans = $this->outOfDeadFeed($log, $sectionSpans, $spans, $audit, songStartsOnly: $songEnds, levels: $levels, cues: $cues);
        if ($songEnds) {
            $spans = $this->atSongChangeDip($log, $cues, $sectionSpans, $spans, $audit, $levels);
            $spans = $this->atSongChangeDip($log, $cues, $sectionSpans, $spans, $audit, $levels, start: true);
            foreach ($spans as $index => &$span) {
                $cut = (float) $span['start_time'];
                $dependent = app(DependentSongOpening::class)->review($log, $cues, $cut, (float) $span['end_time'], (float) $sectionSpans[$index]['start_time']);
                if ($dependent['window'] === null) {
                    continue;
                }
                $entry = ['span_index' => $index, 'edge' => 'start', 'original_time' => $cut, 'time' => $cut,
                    'seconds_added' => 0.0, 'seconds_moved' => 0.0, 'reason' => DependentSongOpening::AUDIT_REASON,
                    'text_disagreement' => false, 'dependent_opening' => $dependent];
                if ($dependent['time'] > $cut) {
                    $decision = $this->afterDroppedWordSounds(['time' => $dependent['time'],
                        'chosen_pause' => ['start' => $dependent['time'], 'end' => min((float) $span['end_time'], $dependent['word_after']['start'] ?? $dependent['window']['end'])],
                        'word_before' => $dependent['word_before'], 'word_after' => $dependent['word_after']], $levels);
                    if ($decision['time'] < $span['end_time']) {
                        $span['start_time'] = $decision['time'];
                        $entry = [...$entry, ...$decision, 'seconds_added' => $decision['time'] - $cut, 'seconds_moved' => $decision['time'] - $cut];
                    }
                }
                $audit[] = $entry;
            }
            unset($span);
            $spans = $this->atTheSongsMusic($log, $cues, $sectionSpans, $spans, $audit, $timeline);
        } else {
            $spans = $this->withDeadFeedOpeningCheck($log, $cues, $spans, $audit);
        }
        $audit = $this->withAnswerIdentity($log, $composedSpans, $songEnds, $sermonEnd, $cues, $levels, $timeline, $audit);
        $spans = $this->withAnsweredEdges($log, $spans, $audit);
        $spans = $songEnds ? $spans : $this->withUnresolvedIntervals($log, $sectionSpans, $spans, $audit);
        $spans = $this->withOperatorEdges($log, $sectionSpans, $spans, $audit, $edgeAnswers);
        foreach ($spans as $index => &$span) {
            if ($log->duration !== null && SermonExtractionPlanResolver::endWithinRecording($span['end_time'], $log->duration) !== $span['end_time']) {
                $audit[] = ['span_index' => $index, 'edge' => 'end', 'original_time' => $span['end_time'],
                    'time' => (float) $log->duration, 'seconds_added' => $span['end_time'] - $log->duration,
                    'seconds_moved' => $log->duration - $span['end_time'], 'reason' => 'source_end', 'text_disagreement' => false];
                $span['end_time'] = (float) $log->duration;
            }
        }
        unset($span);
        $lastSpan = $last;
        $merged = [];
        foreach ($spans as $span) {
            $last = array_key_last($merged);
            // Parts that only meet stay apart: the video plays through the join, while each part's
            // sound is treated as its own (Codex review, 2026-10-13). Parts widened into each other merge.
            if ($last !== null && $span['start_time'] < $merged[$last]['end_time'] - 0.001) {
                $merged[$last] = ['start_time' => $merged[$last]['start_time'], 'end_time' => max($merged[$last]['end_time'], $span['end_time'])];

                continue;
            }
            $merged[] = $span;
        }

        $ending = array_values(array_filter($audit, static fn (array $entry): bool => ($entry['span_index'] ?? null) === $lastSpan
            && $entry['edge'] === 'end' && (isset($entry['fade_out']) || isset($entry['voice_removal']))))[0] ?? [];

        $plan = ['segments' => $merged, 'cue_edge_widening' => $audit, 'audio_fade_out' => $songEnds ? ($ending['fade_out'] ?? null) : null,
            'audio_voice_removal' => $songEnds ? ($ending['voice_removal'] ?? null) : null, 'ended_before' => $endedBefore,
            'audio_segments' => null];

        // J4b: a video keeps its touching parts whole, but its MP3 is split where J4 would split an audio-only run.
        if ($splitJoins === null && ! $songEnds && ! $audioOnly && $this->anyJoinSplits($log, $sectionSpans)) {
            $plan['audio_segments'] = $this->audioSegmentsFor($log, $plan['segments'], fn (): array => $this->forSpans(
                $log, $composedSpans, sermonEnd: $sermonEnd, edgeAnswers: $edgeAnswers, transcript: $transcript, songLyrics: $songLyrics, splitJoins: true,
            )['segments']);
        }

        return $plan;
    }

    /**
     * The MP3's spans for a video run (J4b), or null where the MP3 is cut with the video: no join splits, or the
     * split list breaks {@see AudioSpanPair}'s rule, in which case the one encode makes both as before.
     *
     * @param  list<array{start_time: float, end_time: float}>  $video
     * @param  \Closure(): list<array{start_time: float, end_time: float}>  $split
     * @return list<array{start_time: float, end_time: float}>|null
     */
    private function audioSegmentsFor(MediaProcessingLog $log, array $video, \Closure $split): ?array
    {
        try {
            $audio = AudioSpanPair::guarded($video, $split());
        } catch (\InvalidArgumentException|OutputEdgeTimingsMissing) {
            return null;
        }

        return AudioSpanPair::differs($video, $audio) ? $audio : null;
    }

    /**
     * @param  list<array{start_time: float, end_time: float}>  $spans
     */
    private function anyJoinSplits(MediaProcessingLog $log, array $spans): bool
    {
        foreach ($spans as $index => $span) {
            $next = $spans[$index + 1]['start_time'] ?? null;
            if ($next !== null && abs((float) $next - (float) $span['end_time']) < 0.001 && $this->splitsAt($log, (float) $span['end_time'], true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Where one edge of a split join (J4) goes: in the pause around the cut that the join check's banked words show,
     * with the decoder's smear taken out of them. An end sits {@see self::SPOKEN_END_TAIL} after the last heard word
     * (at most half the pause), a start {@see self::FIRST_WORD_LEAD} before the first (the smeared word's own
     * {@see self::SMEARED_WORD_SECONDS}). Null where the words were never banked, and the ordinary rules then place the edge.
     *
     * @return array{time: float, chosen_pause: array{start: float, end: float}, word_before: array<string, mixed>|null, word_after: array<string, mixed>|null}|null
     */
    private function splitJoinEdge(MediaProcessingLog $log, float $cut, string $edge): ?array
    {
        $banked = app(JoinSpeechEvidence::class)->wordsAround($log, $cut);
        if ($banked === null || $banked === []) {
            return null;
        }
        $join = app(JoinSpeechEvidence::class)->recordedJoinAt($log, $cut);

        return $this->splitEdgeFrom($banked, app(JoinSpeechEvidence::class)->window($cut, $log->duration), $join, $cut, $edge);
    }

    /**
     * {@see self::splitJoinEdge()} from the banked words, the stretch they cover and the join as the check recorded it.
     *
     * @param  list<array{start: float, end: float, word: string}>  $banked
     * @param  array{start: float, end: float}  $window
     * @param  array<string, mixed>|null  $join
     * @return array{time: float, chosen_pause: array{start: float, end: float}, word_before: array<string, mixed>|null, word_after: array<string, mixed>|null}|null
     */
    public function splitEdgeFrom(array $banked, array $window, ?array $join, float $cut, string $edge): ?array
    {
        $words = self::withoutSmear($banked, $banked);
        $pause = array_find($this->pauses($words, $window), static fn (array $pause): bool => $pause['start'] <= $cut + 0.001 && $pause['end'] >= $cut - 0.001);
        if ($pause === null) {
            return null;
        }
        if ($edge === 'end') {
            $from = max((float) ($pause['word_before']['end'] ?? $pause['start']), (float) $pause['start']);
            $time = $from + min(self::SPOKEN_END_TAIL, max(0.0, ((float) $pause['end'] - $from) / 2));
        } else {
            $lead = ($pause['word_after']['smeared'] ?? false) ? self::SMEARED_WORD_SECONDS : self::FIRST_WORD_LEAD;
            $time = max((float) $pause['start'], (float) ($pause['word_after']['start'] ?? $pause['end']) - $lead);
            // A phrase smeared over the whole gap keeps early word times even once retimed (241's "Tell me if I'm right"
            // sat 10 s early): the denoised stretch says where speech resumes, and the start is never earlier than a
            // second before it. It only bounds the start; the word rules still place it.
            if (is_numeric($join['dead_start'] ?? null)) {
                $time = max($time, $cut + (float) $join['dead_start'] - self::SPLIT_START_MARGIN);
            }
        }

        return ['time' => round($time, 3), 'chosen_pause' => ['start' => (float) $pause['start'], 'end' => (float) $pause['end']],
            'word_before' => $pause['word_before'], 'word_after' => $pause['word_after']];
    }

    /**
     * Whether the touching join at a cut is split (J4): the join check's banked measure says it keeps more
     * than 6 s with no voice, and the run's output is audio only.
     */
    private function splitsAt(MediaProcessingLog $log, float $cut, bool $audioOnly): bool
    {
        return $audioOnly && JoinSplit::splits(app(JoinSpeechEvidence::class)->recordedJoinAt($log, $cut), audioOnly: true);
    }

    /**
     * The sermon output's end {@see self::forSpans()} reads beside a song (K16): the banked
     * introduction answer's end, whose word timings the edge step must decode, beyond the spans' own.
     *
     * @param  list<array{start_time: float, end_time: float}>  $spans  The sermon output's spans
     * @return list<float>
     */
    public function spokenEndsBesideSongs(MediaProcessingLog $log, array $spans): array
    {
        if ($spans === []) {
            return [];
        }

        $introduction = app(SermonSongIntroductionCheck::class);
        $edges = [];
        foreach ([null, ...$introduction->innerParts($log, $spans)] as $part) {
            $end = (float) $spans[$part ?? array_key_last($spans)]['end_time'];
            $answer = $introduction->read($log, $spans, $part);
            if (($answer['end'] ?? null) !== null && abs($answer['end'] - $end) > 0.001) {
                $edges[] = $answer['end'];
            }
            $join = $answer === null ? null : $introduction->join($log, $spans, $part);
            if ($join !== null) {
                $cues = app(OutputEdgeWordTimings::class)->cues($log);
                foreach ($this->unheardKeptLineCopies($log, $cues, $this->atKeptCue($cues, $answer), $join['end']) as $copy) {
                    $edges[] = $copy['end'];
                }
            }
        }

        return $edges;
    }

    /**
     * K16's answer with its kept line as the cue that line ends on.
     *
     * K16 asks with cues joined into sentences (item 6, 11-04), so its kept line can span cues:
     * 1219's "Our trust must be in him, and in no one else." is two. The plan finds the kept line
     * among the raw cues (its later copies, the next line's start, the closing cue's pause), so it
     * reads the line's last cue, which is the line itself whenever K16 asked with the raw cues.
     *
     * @param  list<array{start: float, end: float, text: string}>  $cues
     * @param  array{end: float|null, ties_to_sermon: bool|null, line: string|null}  $introduction
     * @return array{end: float|null, ties_to_sermon: bool|null, line: string|null}
     */
    private function atKeptCue(array $cues, array $introduction): array
    {
        $line = $introduction['line'] === null ? null : trim($introduction['line']);
        if ($line === null || $introduction['end'] === null) {
            return $introduction;
        }

        foreach ($cues as $cue) {
            $text = trim($cue['text']);
            if (abs($cue['end'] - $introduction['end']) <= 0.001 && $text !== '' && $text !== $line && str_ends_with($line, ' '.$text)) {
                return [...$introduction, 'line' => $text];
            }
        }

        return $introduction;
    }

    /**
     * The line K16 keeps, where its words were said. A merged transcript can carry a passage twice:
     * 1219's whole-second cues run ~11 s early, so "and in no one else." is cued at 3834.9–3836.9,
     * where the decode heard "Jesus said, I am the way", and again on true times at 3852.52–3854.94.
     * When the line's last word is not heard at its cue, the first later copy before the song whose
     * decode heard it is the line; copies none of whose decodes heard it leave the end to the operator.
     * A line heard at its cue, or with no later copy, stands (most unheard lines are decoder spellings).
     *
     * @param  list<array{start: float, end: float, text: string}>  $cues
     * @param  array{end: float|null, ties_to_sermon: bool|null, line: string|null}  $introduction
     * @return array{end: float|null, ties_to_sermon: bool|null, line: string|null, unheard_at?: float|null}
     */
    private function whereKeptLineWasHeard(MediaProcessingLog $log, array $cues, array $introduction, float $until): array
    {
        $copies = $this->unheardKeptLineCopies($log, $cues, $introduction, $until);
        if ($copies === []) {
            return $introduction;
        }

        $tokens = TranscriptCueEvidence::tokens((string) $introduction['line']);
        foreach ($copies as $copy) {
            if ($this->lastWordHeardAt($log, $cues, $copy['end'], (string) end($tokens))) {
                return [...$introduction, 'end' => $copy['end'], 'unheard_at' => $introduction['end']];
            }
        }

        return [...$introduction, 'end' => null, 'unheard_at' => $introduction['end']];
    }

    /**
     * Later cues with the kept line's words before `$until`, when its own cue's decode did not hear its
     * last word; none otherwise, or while that decode is still to be made.
     *
     * @param  list<array{start: float, end: float, text: string}>  $cues
     * @param  array{end: float|null, ties_to_sermon: bool|null, line: string|null}  $introduction
     * @return list<array{start: float, end: float, text: string}>
     */
    private function unheardKeptLineCopies(MediaProcessingLog $log, array $cues, array $introduction, float $until): array
    {
        $tokens = $introduction['line'] === null ? [] : TranscriptCueEvidence::tokens($introduction['line']);
        if ($introduction['end'] === null || $tokens === []) {
            return [];
        }
        $end = $introduction['end'];
        $copies = array_values(array_filter($cues, static fn (array $cue): bool => $cue['start'] >= $end - 0.001
            && $cue['start'] < $until && abs($cue['end'] - $end) > 0.001 && TranscriptCueEvidence::tokens($cue['text']) === $tokens));
        if ($copies === []) {
            return [];
        }
        try {
            return $this->lastWordHeardAt($log, $cues, $end, end($tokens)) ? [] : $copies;
        } catch (OutputEdgeTimingsMissing) {
            return [];
        }
    }

    /** @param  list<array{start: float, end: float, text: string}>  $cues */
    private function lastWordHeardAt(MediaProcessingLog $log, array $cues, float $end, string $token): bool
    {
        $evidence = app(OutputEdgeWordTimings::class);
        $window = $evidence->timingWindow($cues, $end, $log->duration);
        if ($window === null) {
            return true;
        }

        return in_array($token, TranscriptCueEvidence::tokens(implode(' ', array_column($evidence->read($log, $window)['words'], 'word'))), true);
    }

    /** The run's classifier timeline, or null when it has none or it cannot be read. */
    public function audioTimeline(MediaProcessingLog $log): ?AudioTimeline
    {
        return $this->timeline($log);
    }

    /**
     * Each section's start in time order, and whether it is a song's.
     *
     * @return list<array{start: float, song: bool}>
     */
    private function songStarts(MediaProcessingLog $log): array
    {
        return array_values($log->serviceSections()->orderBy('start_time')->orderBy('id')->get(['section_type', 'start_time'])
            ->map(static fn (ServiceSection $section): array => ['start' => (float) $section->start_time, 'song' => $section->section_type === ServiceSectionType::Song])
            ->all());
    }

    /**
     * The start of the song a spoken end runs into: the next section to start, within a song
     * end's reach, when that section is a song. A spoken item between them keeps its own edge
     * (1117's hymn introduction is a section, not the sermon's stretch).
     *
     * @param  list<array{start: float, song: bool}>  $starts
     */
    private function songAfter(array $starts, float $end): ?float
    {
        foreach ($starts as $start) {
            if ($start['start'] >= $end - self::CUE_BOUNDARY_TOLERANCE) {
                return $start['song'] && $start['start'] <= $end + self::SONG_END_REACH ? $start['start'] : null;
            }
        }

        return null;
    }

    /**
     * A spoken end beside a song, moved off the decoded end of its last word into the pause after
     * it: decoded word ends run early (1028's "nine" clipped at "49"'s end).
     *
     * @param  array<string, mixed>  $decision
     * @return array<string, mixed>
     */
    private function withTail(array $decision): array
    {
        $pause = $decision['chosen_pause'] ?? null;

        if (! is_array($pause) || abs($decision['time'] - $pause['start']) > 0.001) {
            return $decision;
        }

        return [...$decision, 'time' => $pause['start'] + min(self::SONG_END_SILENCE_TAIL, ($pause['end'] - $pause['start']) / 2)];
    }

    /**
     * A song start after a dropped sentence, moved off the decoded end of its last word while that word
     * still sounds: decoded word ends run early, and 1023 §1361 opened on the tail of "again" (operator,
     * 10-27). The start goes to the first quiet that begins within {@see self::DROPPED_WORD_REACH},
     * never past the next decoded word; a quiet word end, or sound that runs on, leaves it where it is.
     *
     * @param  array{time: float, chosen_pause: array{start: float, end: float}, word_before: array{start: float, end: float, word: string}|null, word_after: array{start: float, end: float, word: string}|null}  $decision
     * @param  array{samples: list<array{time: float, rms: float}>, threshold: float}|null  $levels
     * @return array{time: float, chosen_pause: array{start: float, end: float}, word_before: array{start: float, end: float, word: string}|null, word_after: array{start: float, end: float, word: string}|null}
     */
    private function afterDroppedWordSounds(array $decision, ?array $levels): array
    {
        return [...$decision, 'time' => $this->soundStopsAfter($levels, $decision['time'], $decision['chosen_pause']['end'], self::SONG_END_QUIET_SECONDS)];
    }

    /**
     * Where the sound up at a word's decoded end first stops for $quietSeconds, within {@see self::DROPPED_WORD_REACH}
     * and before $until; the decoded end itself where it is already quiet there, or no such quiet is found.
     *
     * @param  array{samples: list<array{time: float, rms: float}>, threshold: float}|null  $levels
     */
    private function soundStopsAfter(?array $levels, float $end, float $until, float $quietSeconds): float
    {
        $nearest = null;
        foreach ($levels['samples'] ?? [] as $sample) {
            if ($nearest === null || abs($sample['time'] - $end) < abs($nearest['time'] - $end)) {
                $nearest = $sample;
            }
        }

        if ($levels === null || $nearest === null || $nearest['rms'] < $levels['threshold']) {
            return $end;
        }

        return $this->firstQuiet($levels, $end, min($until, $end + self::DROPPED_WORD_REACH), $quietSeconds)['start'] ?? $end;
    }

    /**
     * A spoken start placed on the decoded end of the word it drops waits for that word to stop sounding, as a
     * song start does ({@see self::afterDroppedWordSounds()}): 1244's sermon opened on the "-ing" of "this
     * morning.", 1011's on the "-ter" of "Peter?" (operator, 2026-12-22: "Fix this kind before publishing"). Only where
     * the decode heard a pause after the word. With none, the sound at the cut may be the start's own first word
     * (18433's "Will | you"), and the start stays.
     *
     * @param  array<string, mixed>  $decision
     * @return array<string, mixed>
     */
    private function afterDroppedWordBeforeSpeech(MediaProcessingLog $log, array $decision): array
    {
        $word = $decision['word_before'] ?? null;
        $pause = $decision['chosen_pause'] ?? null;
        $time = (float) $decision['time'];
        if (! is_array($word) || ! is_array($pause) || abs($time - (float) $word['end']) > 0.001
            || (float) $pause['end'] - $time < self::OBSERVED_GAP - 0.001) {
            return $decision;
        }

        $waited = $this->soundStopsAfter($this->levels($log), $time, (float) $pause['end'], self::DROPPED_WORD_QUIET);

        return $waited === $time ? $decision : [...$decision, 'time' => $waited, 'waited_from' => $time];
    }

    /**
     * A spoken end at least {@see self::SPOKEN_END_TAIL} past its last word's decoded end, never
     * past the middle of the pause after it: the word sounds on after its decoded end.
     *
     * @param  array<string, mixed>  $decision
     * @return array<string, mixed>
     */
    private function withSpokenEndTail(array $decision): array
    {
        $pause = $decision['chosen_pause'] ?? null;
        $word = $decision['word_before'] ?? null;

        if (! is_array($pause) || ! is_array($word)) {
            return $decision;
        }

        $from = max((float) $word['end'], (float) $pause['start']);
        $tail = min(self::SPOKEN_END_TAIL, max(0.0, ((float) $pause['end'] - $from) / 2));

        return [...$decision, 'time' => max((float) $decision['time'], $from + $tail)];
    }

    /**
     * A spoken end with its last word still sounding at the cut goes on to where that sound stops. Decodes misplace the
     * words either side: 1105's "Amen" was timed a second before it was said, another decode heard a word at 1279.43
     * inside 998's "follow", and 1028's "Well" was timed on the end of "preparation", 0.8 s before it. A next word timed at
     * the cut is believed when the sound runs on ({@see self::LAST_WORD_REACH}); 1093's "servant. The last hymn"
     * leaves no quiet, and stays. So does a cut already in the quiet, or in a word that has faded. Another voice coming in
     * before the quiet is not the last word: the end goes to the gap before it (register E32, no repeated Amen).
     *
     * @param  array<string, mixed>  $decision
     * @param  array{threshold: float, samples: list<array{time: float, rms: float}>}|null  $levels
     * @return array<string, mixed>
     */
    private function afterLastWordSounds(array $decision, ?array $levels): array
    {
        $word = $decision['word_before'] ?? null;
        if ($levels === null || ! is_array($word)) {
            return $decision;
        }
        $time = (float) $decision['time'];
        // The word's sound is read up to the cut, never past it: what starts at the cut is the next word. 1371's cut sat in the quiet
        // before "Let's sing", the decode having stretched "fear." over it.
        $before = array_column($this->samplesBetween($levels, $time - 0.101, $time - self::LEVEL_FRAME), 'rms');
        $recent = array_column($this->samplesBetween($levels, $time - self::LAST_WORD_LEVEL_SECONDS, $time - self::LEVEL_FRAME), 'rms');
        $at = $before === [] ? null : max($before);
        if ($at === null || $recent === [] || $at < $levels['threshold'] || $at < max($recent) - self::LAST_WORD_FADED) {
            return $decision;
        }
        // Nor what rises out of a dip just before it: 1287's cut sat 0.03 s inside "So", which another decode had timed late.
        $dip = null;
        foreach ($this->samplesBetween($levels, $time - self::DROPPED_WORD_QUIET, $time - self::LEVEL_FRAME) as $sample) {
            if ($dip !== null && $sample['rms'] >= $dip + self::ANOTHER_VOICE_RISE) {
                return $decision;
            }
            $dip = min($dip ?? INF, $sample['rms']);
        }

        $next = isset($decision['word_after']['start']) ? (float) $decision['word_after']['start'] : null;
        $atNext = ($next !== null && $next <= $time + self::OBSERVED_GAP) || isset($decision['next_word_heard_at']) || isset($decision['next_line_bound']);
        // A bound put inside the last word (1004's next line, 0.16 s before its decoded end) leaves the rest of it to follow.
        $reach = $atNext ? max($time, (float) $word['end']) + self::LAST_WORD_REACH : min($time + self::LAST_WORD_REACH, $next ?? INF);
        $quiet = $this->firstQuiet($levels, $time, $reach + self::DROPPED_WORD_QUIET, self::DROPPED_WORD_QUIET);
        $quiet = $quiet !== null && $quiet['start'] <= $reach + 0.001 ? $quiet : null;

        // Another voice, as loud as the word was, coming in before the sound stops: the end goes to the gap before it, or stays
        // when the cut is already in it.
        $lowest = ['time' => $time, 'rms' => $before[array_key_last($before)]];
        foreach ($this->samplesBetween($levels, $time + 0.001, $quiet['start'] ?? $reach) as $sample) {
            if ($sample['rms'] < $lowest['rms']) {
                $lowest = $sample;
            } elseif ($sample['rms'] >= $at && $sample['rms'] >= $lowest['rms'] + self::ANOTHER_VOICE_RISE) {
                return $lowest['rms'] > $at - self::GAP_BEFORE_ANOTHER_VOICE || $lowest['time'] <= $time ? $decision
                    : [...$decision, 'time' => $lowest['time'], 'after_last_word_sound' => ['placed_time' => $time, 'before_another_voice' => true]];
            }
        }
        // A quiet that begins at the cut is where the end already is.
        if ($quiet === null || $quiet['start'] - $time < self::LEVEL_FRAME) {
            return $decision;
        }

        return [...$decision, 'time' => $quiet['start'] + min(self::LAST_WORD_LINGER, ($quiet['end'] - $quiet['start']) / 2), 'after_last_word_sound' => ['placed_time' => $time]];
    }

    /**
     * A last word drawn out past {@see self::LONGEST_SPOKEN_WORD} up to the next word's start hides the pause between them,
     * and the next word can already be sounding in it: 951's update ended on "time. So", with "time." decoded over 1.3 s.
     * The end goes to the quiet inside that word, when the levels show one after the time it takes to say.
     *
     * @param  array<string, mixed>  $decision
     * @param  array{threshold: float, samples: list<array{time: float, rms: float}>}|null  $levels
     * @return array<string, mixed>
     */
    private function beforeWordInsideTheLast(array $decision, ?array $levels): array
    {
        $word = $decision['word_before'] ?? null;
        $time = (float) $decision['time'];
        if ($levels === null || ! is_array($word) || ! is_array($decision['word_after'] ?? null) || $word['end'] - $word['start'] <= self::LONGEST_SPOKEN_WORD
            || abs($time - (float) $word['end']) > 0.001 || (float) $decision['word_after']['start'] > $time + 0.001 || ($this->loudestNear($levels, $time) ?? -INF) < $levels['threshold'] + self::ONSET_HEARD_ABOVE) {
            return $decision;
        }
        $quiet = $this->firstQuiet($levels, (float) $word['start'] + self::SMEARED_WORD_SECONDS, $time, self::DROPPED_WORD_QUIET);

        return $quiet === null ? $decision : [...$decision, 'time' => $quiet['start'] + min(self::LAST_WORD_LINGER, ($quiet['end'] - $quiet['start']) / 2), 'before_word_inside_last' => ['placed_time' => $time]];
    }

    /**
     * A spoken end no decode places: its line's end and tail room, then on to where the last word stops sounding, as an end
     * placed by words does (1049's reading ended inside "reconciliation", its line's end 0.2 s before the word stopped).
     *
     * @param  list<array{start: float, end: float, text: string}>  $cues
     * @param  array{threshold: float, samples: list<array{time: float, rms: float}>}|null  $levels
     * @return array{time: float, after_last_word_sound?: array<string, mixed>}
     */
    private function afterItsLineSounds(array $cues, float $time, ?array $levels): array
    {
        $time = $this->withTailAfterItsLine($cues, $time, $levels);
        $followed = $this->afterLastWordSounds(['time' => $time, 'word_before' => ['end' => $time]], $levels);

        return isset($followed['after_last_word_sound']) ? ['time' => $followed['time'], 'after_last_word_sound' => $followed['after_last_word_sound']] : ['time' => $time];
    }

    /**
     * A spoken end no decode places keeps the tail room every spoken end does after its last line ({@see self::SPOKEN_END_TAIL},
     * at most half the pause before the next line; register E8).
     *
     * @param  list<array{start: float, end: float, text: string}>  $cues
     * @param  array{threshold: float, samples: list<array{time: float, rms: float}>}|null  $levels
     */
    private function withTailAfterItsLine(array $cues, float $time, ?array $levels): float
    {
        $lines = array_filter($cues, static fn (array $cue): bool => TranscriptCueEvidence::hasWords($cue));
        $ends = array_column(array_filter($lines, static fn (array $cue): bool => $cue['end'] <= $time + 0.001), 'end');
        if ($ends === []) {
            return $time;
        }
        $next = min([INF, ...array_column(array_filter($lines, static fn (array $cue): bool => $cue['end'] > $time + 0.001), 'start')]);

        $end = max($time, max($ends) + min(self::SPOKEN_END_TAIL, max(0.0, ($next - max($ends)) / 2)));

        // Sound up again at the end of the tail is the next voice (1214's second "Amen."): the end is the quietest point before it.
        if ($levels === null || $end <= $time || ($this->loudestNear($levels, $end) ?? -INF) < $levels['threshold']) {
            return $end;
        }

        return $this->quietestBetween($levels, $time, $end) ?? $end;
    }

    /**
     * A K16 end keeps none of the following line. Its decoded opening bounds the cut; a cue-only
     * start cannot shorten the kept word's tail (932's Amen and 1371's "fear" run past that start).
     *
     * @param  array<string, mixed>  $decision
     * @param  list<array{start: float, end: float, text: string}>  $cues
     * @param  array{end: float|null, ties_to_sermon: bool|null, line: string|null}  $introduction
     * @param  list<array{start: float, end: float, word: string, window_start: float}>  $words
     * @param  array{threshold: float, samples: list<array{time: float, rms: float}>}|null  $levels
     * @return array<string, mixed>
     */
    private function beforeNextLine(array $decision, array $cues, array $introduction, array $words = [], ?array $levels = null): array
    {
        foreach ($cues as $index => $cue) {
            if (abs($cue['end'] - $introduction['end']) > 0.001 || trim($cue['text']) !== $introduction['line']) {
                continue;
            }
            foreach (array_slice($cues, $index + 1) as $next) {
                if (! TranscriptCueEvidence::hasWords($next)) {
                    continue;
                }

                $bound = $next['start'];
                $heardNext = null;
                if ($words !== []) {
                    $lastWord = $decision['word_before'] ?? null;
                    $heard = $this->merged($words);
                    $keptWords = array_values(array_filter($heard, static fn (array $word): bool => $lastWord !== null
                        && $word['start'] <= $lastWord['start'] + 0.001 && TranscriptCueEvidence::tokens($word['word']) !== []));
                    $keptWord = $keptWords[array_key_last($keptWords)] ?? null;
                    $keptTokens = $keptWord === null ? [] : TranscriptCueEvidence::tokens($keptWord['word']);
                    $closingTokens = TranscriptCueEvidence::tokens($cue['text']);
                    // A pause already beyond the closing line must not protect an announcement or answering Amen. A
                    // kept word the next line does not say, decoded just after the next cue's start, is the closing
                    // line's: 1193's whole-second cues start the next line at 889.00, its "do that" decoded to 889.35.
                    // Later than that it is a word said again: 1273's answering "Amen." 1.34 s on.
                    $drifted = $keptWord !== null && $keptWord['start'] < $next['start'] + self::KEPT_WORD_CUE_DRIFT
                        && ! in_array(end($keptTokens), TranscriptCueEvidence::tokens($next['text']), true);
                    if ($keptWord !== null && ($keptWord['start'] < $next['start'] || $drifted) && end($keptTokens) === end($closingTokens)) {
                        $opening = $this->openingHeard($next, $heard, min($next['start'], $cue['end']));
                        $firstToken = TranscriptCueEvidence::tokens($next['text'])[0];
                        if ($opening !== null && (TranscriptCueEvidence::tokens($opening['word']['word'])[0] ?? null) === $firstToken
                            && $opening['word']['end'] - $opening['word']['start'] <= self::ANCHOR_REACH) {
                            $bound = $opening['word']['start'];
                            $heardNext = $opening['word']['start'];
                        } else {
                            $tail = $this->withSpokenEndTail([...$decision, 'time' => $lastWord['end'] ?? 0.0]);
                            $bound = max($bound, $tail['time']);
                        }
                    }
                }

                $bounded = $decision['time'] >= $bound
                    ? [...$decision, 'time' => $bound, 'next_line_starts_at' => $next['start'], 'next_line_bound' => $bound]
                    : $decision;

                return $words === [] ? $bounded : $this->placedBySound($bounded, $decision, $cue, $next, $this->merged($words), $heardNext, $levels);
            }

            break;
        }

        return $decision;
    }

    /**
     * J1 (audio-only plan §14.5b, C1): a spoken end beside a song is placed by sound, not by the next
     * cue's start. Cue starts are coarse (whole seconds in some transcripts), so bounding the end at one
     * cut into the kept word itself (3c21ce64 at 2279.00 before "word." 2279.64–2279.96; 249ce9a3 at
     * 2170.76 inside "Dave." to 2171.06). So the end is never before the kept word's decoded end, and
     * it keeps the tail short of the next line it was bounded for. A cut with the sound still up at it
     * goes on into the first quiet before the next word (128's Amen, cut at its loudest point because
     * the decode timed "Well," inside it, 1509.94, so the decoded start is no ceiling while sound runs
     * on into it). The tail branch no longer runs on past a cue the kept word ended before
     * (b801cb72, 0.26 s into "Let's"). Where a raised cut has sound up at it and nothing quiet before
     * the next word, nothing places it and the edge is the operator's (`continuous_sound`). Ruled
     * endings hold: a cut already in a quiet, or one the next cue's start placed outside the kept word,
     * is left as it was.
     *
     * @param  array<string, mixed>  $bounded  The decision as the next cue's start bounded it
     * @param  array<string, mixed>  $placed  The decision as its pause placed it, before any bound
     * @param  array{start: float, end: float, text: string}  $closing  The kept line's last cue
     * @param  array{start: float, end: float, text: string}  $next  The cue after it
     * @param  list<array{start: float, end: float, word: string}>  $heard
     * @param  array{threshold: float, samples: list<array{time: float, rms: float}>}|null  $levels
     * @return array<string, mixed>
     */
    private function placedBySound(array $bounded, array $placed, array $closing, array $next, array $heard, ?float $heardNext, ?array $levels): array
    {
        /** @var array{start: float, end: float, word: string}|null $word */
        $word = $placed['word_before'] ?? null;
        if (! is_array($word)) {
            return $bounded;
        }

        // The decode can hear the next line's own first word as the last word before the cut (a second Amen,
        // "Let's" timed over the kept word): the next cue's start stands, as it always has.
        $nextFirst = TranscriptCueEvidence::tokens($next['text'])[0] ?? null;
        if ($nextFirst !== null && (float) $word['start'] >= $next['start'] - 0.05 && (TranscriptCueEvidence::tokens($word['word'])[0] ?? null) === $nextFirst) {
            return $bounded;
        }

        // A word decoded well after the next cue's start can be said again (1273's Amen 1.3 s on): the kept
        // word is then the copy of the closing line's last word nearest its cue.
        if ((float) $word['start'] > $next['start'] + self::KEPT_WORD_CUE_DRIFT) {
            $word = $this->keptWordOfLine($closing, $heard, $word) ?? $word;
        }

        $floor = (float) $word['end'];
        $time = (float) $bounded['time'];
        $audit = ['floor' => $floor, 'placed_time' => (float) $placed['time'], 'raised_to_floor' => false, 'moved_into_quiet' => null, 'continuous_sound' => false];

        // Never inside the kept word: the next cue's start is coarse, the decode's end for the word is not.
        // A cut within a hair of the word's end stays where it was heard.
        $raised = $time < $floor - self::CLIPPED_WORD_MARGIN;
        if ($raised) {
            $audit['raised_to_floor'] = true;
            $time = max($floor, min((float) $placed['time'], $this->firstLaterThan($floor, [$heardNext, $this->decodedStartAfter($word, $heard, $levels, $floor)])));
        }

        // A tail that carries the cut on past the next cue's start into sound that is up has run into the next
        // line's first word (b801cb72: "you." ends 1763.36, "Let's" is up from 1763.4, the tail ended 1763.66).
        // Its cue's start, after the kept word, is the nearer bound.
        if ($levels !== null && ! $raised && $time > $next['start'] + 0.001 && $next['start'] >= $floor - 0.001 && $this->soundIsUp($levels, $time)) {
            $time = (float) $next['start'];
        }

        if ($levels !== null) {
            $onsetInSound = array_any($heard, fn (array $candidate): bool => $candidate['start'] > (float) $word['start'] + 0.001 && $candidate['start'] >= $floor - 0.001 - self::CLIPPED_WORD_MARGIN
                && $candidate['start'] <= $time + 0.01 && TranscriptCueEvidence::tokens($candidate['word']) !== [] && self::soundRunsOnInto($levels, $floor, (float) $candidate['start']));
            if ($raised || $onsetInSound) {
                $ceiling = $this->firstLaterThan($floor, [$heardNext, $this->decodedStartAfter($word, $heard, $levels, $floor), $this->nextWordSoundStart($levels, $floor, $floor + self::NEXT_WORD_REACH) ?? (float) $next['start']]);
                [$time, $moved, $continuous] = $this->intoTheQuiet($levels, $floor, $time, $ceiling);
                $audit['moved_into_quiet'] = $moved ? $time : null;
                $audit['continuous_sound'] = $continuous && $raised;
            }
        }

        if (abs($time - (float) $bounded['time']) < 0.001 && ! $audit['continuous_sound']) {
            return $bounded;
        }

        return [...$bounded, 'time' => $time, 'next_line_starts_at' => (float) $next['start'], 'next_line_bound' => $time, 'end_by_sound' => $audit];
    }

    /** @param  array{threshold: float, samples: list<array{time: float, rms: float}>}  $levels */
    private function levelAt(array $levels, float $time): ?float
    {
        $near = $this->samplesBetween($levels, $time - 0.1, $time + 0.1);
        usort($near, static fn (array $a, array $b): int => abs($a['time'] - $time) <=> abs($b['time'] - $time));

        return $near[0]['rms'] ?? null;
    }

    /** @param  array{threshold: float, samples: list<array{time: float, rms: float}>}  $levels */
    private function quietestBetween(array $levels, float $from, float $to): ?float
    {
        $quietest = null;
        foreach ($this->samplesBetween($levels, $from, $to) as $sample) {
            $quietest = $quietest === null || $sample['rms'] < $quietest['rms'] ? $sample : $quietest;
        }

        return $quietest['time'] ?? null;
    }

    /**
     * The loudest level within 0.05 s of a time: one level alone can fall between two sounds of the same word.
     *
     * @param  array{threshold: float, samples: list<array{time: float, rms: float}>}  $levels
     */
    private function loudestNear(array $levels, float $time): ?float
    {
        $near = array_column($this->samplesBetween($levels, $time - self::CUE_BOUNDARY_TOLERANCE, $time + self::CUE_BOUNDARY_TOLERANCE), 'rms');

        return $near === [] ? null : max($near);
    }

    /**
     * Whether the sound is up at a time: the nearest level, within 0.1 s, is clear of the speech threshold.
     *
     * @param  array{threshold: float, samples: list<array{time: float, rms: float}>}  $levels
     */
    private function soundIsUp(array $levels, float $time): bool
    {
        $nearest = $this->levelAt($levels, $time);

        return $nearest !== null && is_finite($nearest) && $nearest >= $levels['threshold'] + self::ONSET_HEARD_ABOVE;
    }

    /**
     * The earliest of the given times that is not before $floor, or INF when none is.
     *
     * @param  list<float|null>  $times
     */
    private function firstLaterThan(float $floor, array $times): float
    {
        $later = array_filter($times, static fn (?float $time): bool => $time !== null && $time >= $floor - 0.001);

        return $later === [] ? INF : min($later);
    }

    /**
     * The decoded start of the first word after the kept word, unless sound runs on into it from the kept
     * word with no quiet between: a decode that times the next word inside the kept word's own sound
     * (128's "Well," at 1509.94 inside the Amen to 1510.4) found no pause.
     *
     * @param  array{start: float, end: float, word: string}  $word
     * @param  list<array{start: float, end: float, word: string}>  $heard
     * @param  array{threshold: float, samples: list<array{time: float, rms: float}>}|null  $levels
     */
    private function decodedStartAfter(array $word, array $heard, ?array $levels, float $floor): ?float
    {
        foreach ($heard as $candidate) {
            if ($candidate['start'] > (float) $word['start'] + 0.001 && $candidate['start'] >= $floor - 0.001 && TranscriptCueEvidence::tokens($candidate['word']) !== []) {
                if ($levels !== null && self::soundRunsOnInto($levels, $floor, (float) $candidate['start'])) {
                    continue;
                }

                return (float) $candidate['start'];
            }
        }

        return null;
    }

    /**
     * A cut with the sound still up at it moves on into the first quiet before the next word: a level
     * at least {@see self::ONSET_DIP_DECIBELS} under the loudest just before the cut. None found is
     * continuous sound, which the caller reports.
     *
     * @param  array{threshold: float, samples: list<array{time: float, rms: float}>}  $levels
     * @return array{0: float, 1: bool, 2: bool} The cut, whether it moved, and whether the sound is continuous
     */
    private function intoTheQuiet(array $levels, float $floor, float $time, float $ceiling): array
    {
        $rms = static fn (array $sample): float => is_finite($sample['rms']) ? $sample['rms'] : -999.0;
        $nearest = array_reduce($this->samplesBetween($levels, $time - 0.1, $time + 0.1), static fn (?array $carry, array $sample): array => $carry === null || abs($sample['time'] - $time) < abs($carry['time'] - $time) ? $sample : $carry);
        if ($nearest === null || $rms($nearest) < $levels['threshold'] + self::ONSET_HEARD_ABOVE) {
            return [$time, false, false];
        }

        $recent = array_map($rms, $this->samplesBetween($levels, max($floor, $time - self::ONSET_DIP_REACH), $time));
        $loudest = $recent === [] ? $rms($nearest) : max($recent);
        $quiet = array_values(array_filter($this->samplesBetween($levels, $time, is_finite($ceiling) ? $ceiling : $time + self::NEXT_WORD_REACH), static fn (array $sample): bool => $rms($sample) <= $loudest - self::ONSET_DIP_DECIBELS));

        return $quiet === [] ? [$time, false, true] : [(float) $quiet[0]['time'], true, false];
    }

    /**
     * The kept line's last word as the decode heard it: the copy of the closing cue's last word that ends
     * nearest the cue's end, within {@see self::ANCHOR_REACH}, so an Amen said again by the
     * congregation is not the preacher's (1273); else the word the pause was placed after.
     *
     * @param  array{start: float, end: float, text: string}  $closing
     * @param  list<array{start: float, end: float, word: string}>  $heard
     * @param  array{start: float, end: float, word: string}|null  $fallback
     * @return array{start: float, end: float, word: string}|null
     */
    private function keptWordOfLine(array $closing, array $heard, ?array $fallback): ?array
    {
        $closingTokens = TranscriptCueEvidence::tokens($closing['text']);
        $last = $closingTokens === [] ? null : end($closingTokens);
        $nearest = null;
        foreach ($heard as $word) {
            $tokens = TranscriptCueEvidence::tokens($word['word']);
            if ($last === null || $tokens === [] || end($tokens) !== $last || abs($word['end'] - $closing['end']) > self::ANCHOR_REACH) {
                continue;
            }
            if ($nearest === null || abs($word['end'] - $closing['end']) < abs($nearest['end'] - $closing['end'])) {
                $nearest = $word;
            }
        }

        return $nearest ?? $fallback;
    }

    /**
     * Whether sound is up at a time and nothing between the kept word's end and it was quiet: speech
     * running on from one word into the next.
     *
     * @param  array{threshold: float, samples: list<array{time: float, rms: float}>}  $levels
     */
    private static function soundRunsOnInto(array $levels, float $floor, float $time): bool
    {
        $rms = static fn (array $sample): float => is_finite($sample['rms']) ? $sample['rms'] : -999.0;
        $at = array_reduce(array_filter($levels['samples'], static fn (array $sample): bool => abs($sample['time'] - $time) <= 0.1),
            static fn (?array $carry, array $sample): array => $carry === null || abs($sample['time'] - $time) < abs($carry['time'] - $time) ? $sample : $carry);
        if ($at === null || $rms($at) < $levels['threshold'] + self::ONSET_HEARD_ABOVE) {
            return false;
        }
        $beside = array_map($rms, array_values(array_filter($levels['samples'], static fn (array $sample): bool => $sample['time'] >= $floor - self::ONSET_DIP_REACH && $sample['time'] <= $time)));

        return $beside === [] || max($beside) - min($beside) < self::ONSET_DIP_DECIBELS;
    }

    /**
     * The first sample after $from whose sound is up at least {@see self::ONSET_DIP_DECIBELS} over the
     * quietest sample since, and clear of the speech threshold: the next word's sound rising out of
     * the pause. Null when no word rises in the stretch.
     *
     * @param  array{threshold: float, samples: list<array{time: float, rms: float}>}  $levels
     */
    private function nextWordSoundStart(array $levels, float $from, float $to): ?float
    {
        $quietest = INF;
        foreach ($this->samplesBetween($levels, $from, $to) as $sample) {
            $rms = is_finite($sample['rms']) ? $sample['rms'] : -999.0;
            if ($quietest !== INF && $rms >= $levels['threshold'] + self::ONSET_HEARD_ABOVE && $rms - $quietest >= self::ONSET_DIP_DECIBELS) {
                return (float) $sample['time'];
            }
            $quietest = min($quietest, $rms);
        }

        return null;
    }

    /**
     * A spoken end's tail stops where another decode of the recording heard the next word begin: the
     * pause one window's decode shows can be a dropout that lost the words. 1108's sermon ended
     * inside "Let" of "Let's stand to sing." (4119.76): its window's decode heard nothing after
     * "true." (4119.46), while the decodes either side heard "Let" at 4119.58 (operator listening,
     * 2026-10-18). Never before the last kept word's decoded end; smeared words time nothing. Another
     * decode's copy of the last kept word, with no quiet between them, is that word: its end carries the
     * tail on, and it is never the next word (1070, {@see self::SAME_WORD_GAP}, {@see self::SAME_WORD_QUIET}).
     *
     * @param  array<string, mixed>  $decision
     * @param  list<array{start: float, end: float, word: string}>  $heardWords
     * @param  array{threshold: float, samples: list<array{time: float, rms: float}>}|null  $levels
     * @return array<string, mixed>
     */
    private function beforeWordHeardElsewhere(array $decision, array $heardWords, ?array $levels): array
    {
        $word = $decision['word_before'] ?? null;
        if (! is_array($word)) {
            return $decision;
        }

        $text = static fn (array $heard): string => mb_strtolower((string) preg_replace('/[^\p{L}\p{N}]+/u', '', $heard['word']));
        $copies = $levels === null ? [] : array_filter($heardWords, fn (array $heard): bool => $heard['end'] - $heard['start'] <= self::ANCHOR_REACH
            && $heard['start'] > (float) $word['start'] + 0.001
            && $heard['start'] <= (float) $word['end'] + self::SAME_WORD_GAP && $text($heard) !== '' && $text($heard) === $text($word)
            && ! $this->quietBetween($levels, (float) $word['start'], (float) $heard['end']));
        if ($copies !== []) {
            $word = [...$word, 'end' => max((float) $word['end'], ...array_column($copies, 'end'))];
            $decision = [...$decision, 'word_before' => $word, 'last_word_heard_again_until' => $word['end']];
            if (is_array($decision['chosen_pause'] ?? null)) {
                $decision['chosen_pause']['start'] = max((float) $decision['chosen_pause']['start'], (float) $word['end']);
            }
            $decision = $this->withSpokenEndTail($decision);
        }
        if ($decision['time'] <= (float) $word['end'] + 0.001) {
            return $decision;
        }

        $starts = array_column(array_filter($heardWords, static fn (array $heard): bool => $heard['end'] - $heard['start'] <= self::ANCHOR_REACH
            && $heard['start'] > (float) $word['end'] + 0.001 && $heard['start'] < $decision['time'] - 0.001), 'start');

        return $starts === [] ? $decision : [...$decision, 'time' => min($starts), 'next_word_heard_at' => min($starts)];
    }

    /**
     * An end placed on the next word's decoded onset (another decode's next word, the next line's
     * heard first word, or the far side of its pause) ends in the quiet before that word's sound,
     * when the levels show one: the sound already up at the cut, and a point within
     * {@see self::ONSET_DIP_REACH} before it at least {@see self::ONSET_DIP_DECIBELS} under the
     * loudest there. 1288's sermon ended on the decoded start of "So let's sing…" (3755.31) with
     * "So" sounding from 3755.26; it ends in the quiet at 3755.19, after the congregation's Amen
     * (operator 10-29: "It's not the second Amen that's the problem"; heard with 928, 1340 and 1303,
     * "significantly better"). Never before the last kept word's decoded end.
     *
     * @param  array<string, mixed>  $decision
     * @param  array{threshold: float, samples: list<array{time: float, rms: float}>}|null  $levels
     * @return array<string, mixed>
     */
    private function beforeNextWordSound(array $decision, ?array $levels): array
    {
        $time = (float) $decision['time'];
        $onOnset = static fn (string $key): bool => isset($decision[$key]) && abs((float) $decision[$key] - $time) <= 0.001;
        $nextWord = $decision['word_after'] ?? null;
        $placedOnOnset = $onOnset('next_word_heard_at')
            || ($onOnset('next_line_bound') && ! $onOnset('next_line_starts_at'))
            || (is_array($nextWord) && abs((float) $nextWord['start'] - $time) <= 0.001);
        if ($levels === null || ! $placedOnOnset) {
            return $decision;
        }

        $lastWord = $decision['word_before'] ?? null;
        $from = max($time - self::ONSET_DIP_REACH, is_array($lastWord) ? (float) $lastWord['end'] : -INF);
        $beside = array_values(array_filter($levels['samples'], static fn (array $sample): bool => $sample['time'] >= $from - 0.001 && $sample['time'] <= $time + 0.001));
        $rms = static fn (array $sample): float => is_finite($sample['rms']) ? $sample['rms'] : -999.0;
        if ($beside === [] || $rms(end($beside)) < $levels['threshold'] + self::ONSET_HEARD_ABOVE) {
            return $decision;
        }

        $quietest = array_reduce($beside, static fn (array $carry, array $sample): array => $rms($sample) < $rms($carry) ? $sample : $carry, $beside[0]);
        if (max(array_map($rms, $beside)) - $rms($quietest) < self::ONSET_DIP_DECIBELS) {
            return $decision;
        }

        return [...$decision, 'time' => (float) $quietest['time'], 'before_next_word_sound' => ['placed_time' => $time, 'quiet_rms' => $rms($quietest)]];
    }

    /**
     * A spoken part starting as a song ends starts no earlier than the song's sound does, where the
     * song's own end rule found it stopping in silence, at speech, or fading out before speech it
     * knows follows: what plays before that is the song's outro. 1335's sermon opened on 12 s of
     * "Rock of Ages" and 1229's on "Creator God"'s outro, both joined straight from the reading
     * (operator listening, 2026-10-11). 1291's reading opened on its song's held last note, which the
     * decode heard as a pause between words; the song faded out at 1124.62, and the reading belongs
     * there (operator listening, 2026-10-29: "about 18:45"). Where a song fades out and the speech's
     * first words are smeared over its music, the speech starts where they were said
     * ({@see self::smearedOpening()}).
     *
     * @param  list<array{start: float, end: float, text: string}>  $cues
     * @param  list<array{start_time: float, end_time: float}>  $sectionSpans  The spans as detection gave them
     * @param  list<array{start_time: float, end_time: float}>  $spans  The spans as placed
     * @param  list<array<string, mixed>>  $audit
     * @return list<array{start_time: float, end_time: float}>
     */
    private function afterSongSound(MediaProcessingLog $log, array $cues, array $sectionSpans, array $spans, array &$audit): array
    {
        foreach ($sectionSpans as $index => $sectionSpan) {
            $original = (float) $sectionSpan['start_time'];
            $cut = $this->songCutBefore($log, $cues, $original);

            if ($cut === null) {
                continue;
            }

            ['song' => $song, 'decision' => $decision, 'smeared' => $smeared, 'time' => $time] = $cut;

            $span = $spans[$index] ?? null;

            if ($span === null || $time <= $span['start_time'] + self::CUE_BOUNDARY_TOLERANCE || $time >= $span['end_time']) {
                continue;
            }

            $placed = $span['start_time'];
            $spans[$index] = [...$span, 'start_time' => $time];
            $entry = array_key_first(array_filter($audit, static fn (array $entry): bool => $entry['span_index'] === $index && $entry['edge'] === 'start'));
            $window = app(OutputEdgeWordTimings::class)->timingWindow($cues, (float) $song->end_time, $log->duration);
            $moved = ['time' => $time, 'seconds_moved' => $time - $original, 'seconds_added' => abs($time - $original),
                'after_song_sound' => ['section_id' => $song->id, 'reason' => $decision['reason'], 'placed_time' => $placed,
                    ...($smeared !== null && $smeared['time'] > (float) $decision['time'] ? ['song_cut' => (float) $decision['time'], 'smeared_opening' => $smeared] : [])]];
            if ($entry === null) {
                $audit[] = ['span_index' => $index, 'edge' => 'start', 'original_time' => $original, 'window' => $window, 'cue' => null, 'cues' => [],
                    'chosen_pause' => null, 'word_before' => null, 'word_after' => null, 'reason' => 'after_song_sound', 'text_disagreement' => false, ...$moved];
            } else {
                $audit[$entry] = [...$audit[$entry], ...$moved];
            }
        }

        return $spans;
    }

    /**
     * A spoken start left on a song's last note, which then dies into a second or more of quiet with nobody speaking: the
     * start goes to that quiet, and the quiet-opening trim takes it from there. {@see self::afterSongSound()} knows only a
     * detected song ending just before the start; 1034 and 971 opened on one that ended sooner, and 1055's recording joins its
     * own song. The classifier tells it from speech and the speaker's pause, but hears in five-second windows, so a line the
     * transcript has whole before the quiet was spoken there and the start stays, unless it only tells people to sit
     * ({@see self::SEATING_LINE}, 1073's "Do please sit down.").
     *
     * @param  list<array{start: float, end: float, text: string}>  $cues
     * @param  list<array{start_time: float, end_time: float}>  $sectionSpans
     * @param  list<array{start_time: float, end_time: float}>  $spans
     * @param  list<array<string, mixed>>  $audit
     * @return list<array{start_time: float, end_time: float}>
     */
    private function pastTheSongsLastNote(MediaProcessingLog $log, array $cues, array $sectionSpans, array $spans, array &$audit): array
    {
        $levels = $this->levels($log);
        $timeline = $levels === null ? null : $this->timeline($log);
        if ($levels === null || $timeline === null) {
            return $spans;
        }
        foreach ($spans as $index => $span) {
            $time = (float) $span['start_time'];
            $upAtStart = array_any($this->samplesBetween($levels, $time - self::CUE_BOUNDARY_TOLERANCE, $time + self::LAST_WORD_REACH), static fn (array $sample): bool => $sample['rms'] >= $levels['threshold']);
            if (! $upAtStart || ($index > 0 && $time - $spans[$index - 1]['end_time'] < self::CUE_BOUNDARY_TOLERANCE)) {
                continue;
            }
            $quiet = $this->firstQuiet($levels, $time, $time + self::SONG_TAIL_REACH, self::AMEN_QUIET_SECONDS);
            if ($quiet === null || $quiet['start'] <= $time || $quiet['start'] >= $span['end_time'] || $timeline->musicShare($time, $quiet['start']) < self::SONG_TAIL_MUSIC) {
                continue;
            }
            if (array_any($cues, static fn (array $cue): bool => TranscriptCueEvidence::hasWords($cue) && preg_match(self::SEATING_LINE, trim($cue['text'])) !== 1 && $cue['start'] >= $time - self::FIRST_WORD_QUIET_REACH && $cue['end'] <= $quiet['start'] + self::FIRST_WORD_QUIET_REACH)) {
                continue;
            }
            $original = (float) ($sectionSpans[$index]['start_time'] ?? $time);
            $audit[] = ['span_index' => $index, 'edge' => 'start', 'original_time' => $original, 'time' => $quiet['start'],
                'seconds_added' => abs($quiet['start'] - $original), 'seconds_moved' => $quiet['start'] - $original, 'window' => null, 'cue' => null, 'cues' => [],
                'chosen_pause' => $quiet, 'word_before' => null, 'word_after' => null, 'reason' => self::SPOKEN_START_AFTER_LAST_NOTE, 'placed_before' => $time, 'text_disagreement' => false];
            $spans[$index] = [...$span, 'start_time' => $quiet['start']];
        }

        return $spans;
    }

    /**
     * Where the song just before a start lets the next item begin: the song's own end rule, the speech's
     * smeared opening, whichever is later. Null where no song ends within reach before the start, or its
     * end is no cut the next item may follow (the song keeps its last note up to the agreed speech, but
     * agreement can miss the speech's first word, 796's "Would you", so the next item still starts at the cut before it).
     *
     * @param  list<array{start: float, end: float, text: string}>  $cues
     * @return array{song: ServiceSection, decision: array<string, mixed>, smeared: array<string, mixed>|null, time: float}|null
     */
    private function songCutBefore(MediaProcessingLog $log, array $cues, float $original): ?array
    {
        $song = $log->serviceSections()->where('section_type', ServiceSectionType::Song->value)
            ->whereBetween('end_time', [$original - self::SONG_BEFORE_REACH, $original + self::CUE_BOUNDARY_TOLERANCE])
            ->where('start_time', '<', $original)->orderByDesc('end_time')->first();

        if ($song === null) {
            return null;
        }

        $songEnd = (float) $song->end_time;
        $window = app(OutputEdgeWordTimings::class)->timingWindow($cues, $songEnd, $log->duration);
        // The gap after a song cut may contain noise that belongs to neither output.
        $decision = $this->songEnd($log, $cues, $window, $songEnd, $this->levels($log), $this->timeline($log), requireSustainedReturn: false,
            start: (float) $song->start_time);
        if ($decision !== null) {
            $decision = self::cutBeforeTheMove($decision);
        }

        if (! in_array($decision['reason'] ?? null, ['song_end_silence', 'song_end_speech', self::SONG_END_FADE, self::SONG_END_SPEECH_OVER_MUSIC], true)) {
            return null;
        }

        // Only a fade leaves the speech's onset unestablished: silence or a heard onset already places it.
        $smeared = $decision['reason'] === self::SONG_END_FADE ? $this->smearedOpening($log, $decision['speech_cue'] ?? null) : null;

        return ['song' => $song, 'decision' => $decision, 'smeared' => $smeared, 'time' => max((float) $decision['time'], $smeared['time'] ?? 0.0)];
    }

    /**
     * Where a speech cue's first words were said when the decode smeared them over a song's fading
     * music: the first of its words heard at speaking pace, less {@see self::SMEARED_WORD_SECONDS}
     * for each smeared word before it. 1250 §3131's reading opened on 3.5 s of music because
     * "Marlene" ran 4.4 s up to "is" (operator listening, 2026-10-29); 1216, 1235 and 1342 heard
     * either way. Null when the cue's first word is heard at speaking pace, is not heard reaching
     * the cue, or no later word of the cue is.
     *
     * @param  array{start: float, end: float, text: string}|null  $speech
     * @return array{time: float, heard: string, smeared: int}|null
     */
    private function smearedOpening(MediaProcessingLog $log, ?array $speech): ?array
    {
        if ($speech === null) {
            return null;
        }

        $tokens = TranscriptCueEvidence::tokens($speech['text']);
        $words = $this->merged(array_map(static fn (array $word): array => [...$word, 'window_start' => $word['start']], array_values(array_filter(
            app(OutputEdgeWordTimings::class)->heardWords($log),
            static fn (array $word): bool => $word['end'] >= $speech['start'] - self::SONG_END_LEAD && $word['start'] <= $speech['end'],
        ))));
        $at = 0;
        $smeared = 0;

        foreach ($words as $word) {
            $heard = TranscriptCueEvidence::tokens($word['word']);

            if ($heard === [] || array_slice($tokens, $at, count($heard)) !== $heard) {
                continue;
            }

            $atSpeakingPace = $word['end'] - $word['start'] <= self::LONGEST_SPOKEN_WORD;

            if ($at === 0 && $atSpeakingPace) {
                return null;
            }

            $at += count($heard);

            if (! $atSpeakingPace) {
                $smeared++;

                continue;
            }

            return ['time' => round($word['start'] - self::SMEARED_WORD_SECONDS * $smeared, 3), 'heard' => $heard[0], 'smeared' => $smeared];
        }

        return null;
    }

    /**
     * A spoken edge that sits in a dead feed moves to the sound: a start to just before the first
     * thing heard, an end back to where the feed goes dead after the last. The words cannot place
     * these edges: a decode stretches the first or last cue over the silence (1023's "Well, I'm not
     * following…" ran 20 s, 16 s of it over a feed muted while the children went out; operator
     * listening, 2026-10-15). Only a dead feed counts, digital zero or a dropout at or below
     * {@see DeadFeedInsideSection::DROPOUT_LEVEL_DB}: a speaker's pause and a word's decay sit tens
     * of decibels above it, so no word's tail is cut (the 2026-10-12 clipped endings). Song starts
     * only remove verified digital zero and keep 0.3 s before the first finite sample (operator,
     * 2026-10-16). Song ends keep their existing rule; edges where two parts meet are not cuts.
     *
     * @param  list<array{start_time: float, end_time: float}>  $sectionSpans  The spans as detection gave them
     * @param  list<array{start_time: float, end_time: float}>  $spans  The spans as placed
     * @param  list<array<string, mixed>>  $audit
     * @param  array{samples: list<array{time: float, rms: float}>, threshold: float}|null  $levels
     * @param  list<array{start: float, end: float, text: string}>  $cues
     * @return list<array{start_time: float, end_time: float}>
     */
    private function outOfDeadFeed(MediaProcessingLog $log, array $sectionSpans, array $spans, array &$audit, bool $songStartsOnly = false, ?array $levels = null, array $cues = []): array
    {
        $levels ??= $this->levels($log);

        if ($levels === null) {
            return $spans;
        }

        foreach ($spans as $index => $span) {
            foreach ($songStartsOnly ? ['start' => 'start_time'] : ['start' => 'start_time', 'end' => 'end_time'] as $edge => $key) {
                $neighbour = $edge === 'end' ? ($sectionSpans[$index + 1]['start_time'] ?? null) : ($sectionSpans[$index - 1]['end_time'] ?? null);
                if ($neighbour !== null && abs($neighbour - $sectionSpans[$index][$key]) < 0.001) {
                    continue;
                }

                $placed = (float) $span[$key];
                $time = match (true) {
                    $songStartsOnly => $this->songStartAfterDigitalSilence($levels, $placed, (float) $span['end_time']),
                    $edge === 'start' => $this->firstSoundAfterDeadFeed($levels, $placed, (float) $span['end_time']),
                    default => $this->deadFeedAfterLastSound($levels, (float) $span['start_time'], $placed),
                };

                if ($time === null || ($edge === 'start' && ! $songStartsOnly && $this->transcribedSpeechSounds($levels, $cues, $placed, $time))) {
                    continue;
                }

                $spans[$index][$key] = $time;
                $entry = array_key_first(array_filter($audit, static fn (array $entry): bool => $entry['span_index'] === $index && $entry['edge'] === $edge));
                $original = $entry === null ? (float) $sectionSpans[$index][$key] : (float) $audit[$entry]['original_time'];
                $moved = ['time' => $time, 'seconds_moved' => $time - $original, 'seconds_added' => abs($time - $original),
                    'dead_feed' => ['placed_time' => $placed, 'time' => $time, ...($songStartsOnly ? ['digital_zero' => true] : [])]];
                if ($entry === null) {
                    $audit[] = ['span_index' => $index, 'edge' => $edge, 'original_time' => $original, 'window' => null, 'cue' => null, 'cues' => [],
                        'chosen_pause' => null, 'word_before' => null, 'word_after' => null,
                        'reason' => $songStartsOnly ? 'song_start_digital_silence' : 'dead_feed', 'text_disagreement' => false, ...$moved];
                } else {
                    $audit[$entry] = [...$audit[$entry], ...$moved];
                }
            }
        }

        return $spans;
    }

    /**
     * A song that runs straight into another, where the transcript breaks down across the change,
     * ends at the quietest second near it when that lies well before its cut. The transcript placed
     * the change, so it cannot be trusted to have placed it right (1267 §3349 ran 35 s into the next
     * song). Heard for ends only: the next song's start keeps its rules until its starts are heard.
     *
     * @param  list<array{start: float, end: float, text: string}>  $cues
     * @param  list<array{start_time: float, end_time: float}>  $sectionSpans
     * @param  list<array{start_time: float, end_time: float}>  $spans
     * @param  list<array<string, mixed>>  $audit
     * @param  array{samples: list<array{time: float, rms: float}>, threshold: float}|null  $levels
     * @return list<array{start_time: float, end_time: float}>
     */
    private function atSongChangeDip(MediaProcessingLog $log, array $cues, array $sectionSpans, array $spans, array &$audit, ?array $levels, bool $start = false): array
    {
        if ($levels === null || $spans === []) {
            return $spans;
        }
        $index = $start ? array_key_first($spans) : array_key_last($spans);
        $songStart = (float) $sectionSpans[array_key_first($spans)]['start_time'];
        $end = (float) $sectionSpans[$index]['end_time'];
        if ($start) {
            $before = $log->serviceSections()->where('start_time', '<', $songStart)
                ->where('end_time', '<=', $songStart + self::CUE_BOUNDARY_TOLERANCE)->orderByDesc('end_time')->orderByDesc('id')->first();
            if ($before?->section_type !== ServiceSectionType::Song || $songStart - (float) $before->end_time > self::SONG_END_REACH) {
                return $spans;
            }
            $afterEnd = $end;
            $end = (float) $before->end_time;
            $songStart = (float) $before->start_time;
        } else {
            $after = $log->serviceSections()->where('start_time', '>=', $end - self::CUE_BOUNDARY_TOLERANCE)->orderBy('start_time')->orderBy('id')->first();
            if ($after?->section_type !== ServiceSectionType::Song || (float) $after->start_time - $end > self::SONG_END_REACH) {
                return $spans;
            }
            $afterEnd = (float) $after->end_time;
        }
        if (! $this->transcriptBreaksDown($cues, $end)) {
            return $spans;
        }
        $span = $spans[$index];
        $edge = $start ? 'start' : 'end';
        $placed = (float) $span[$edge.'_time'];
        $dip = $this->quietestSecond($levels, max($end - self::SONG_CHANGE_SEARCH_BEFORE, $songStart + self::SONG_CHANGE_SONG_MINIMUM),
            min($end + self::SONG_CHANGE_SEARCH_AFTER, $afterEnd - self::SONG_CHANGE_SONG_MINIMUM));
        if ($dip === null || $dip['time'] >= $placed - self::SONG_CHANGE_MOVE || $dip['depth'] < self::SONG_CHANGE_DEPTH
            || $dip['time'] <= ($start ? $songStart : (float) $span['start_time']) || ($start && $dip['time'] >= (float) $span['end_time'])) {
            return $spans;
        }

        if ($start) {
            try {
                $previousPlan = $this->forSection($before);
            } catch (OutputEdgeTimingsMissing) {
                return $spans;
            }
            $previousEnd = $previousPlan['segments'] === [] ? null : end($previousPlan['segments'])['end_time'];
            // A song ended at the dip may end earlier where its sound died away before it; the dip still places the start.
            $endsAtDip = $previousEnd !== null && array_any($previousPlan['cue_edge_widening'], static fn (array $entry): bool => $entry['edge'] === 'end'
                && $entry['reason'] === 'song_change_dip' && abs((float) self::cutBeforeTheMove($entry)['time'] - $dip['time']) <= self::CUE_BOUNDARY_TOLERANCE);
            // A song ending at speech over its last music, before the dip, leaves the dip as where the
            // next song's introduction starts: 1272's "Bless you." (heard 10-30) and §3404 at 885.5 (10-21).
            // Speech the song ends at otherwise keeps the next song's own start (977 §1005).
            $endsAtSpeechBeforeDip = $previousEnd !== null && $previousEnd <= $dip['time'] + self::CUE_BOUNDARY_TOLERANCE
                && array_any($previousPlan['cue_edge_widening'], static fn (array $entry): bool => $entry['edge'] === 'end'
                    && $entry['reason'] === self::SONG_END_SPEECH_OVER_MUSIC);
            if (! $endsAtDip && ! $endsAtSpeechBeforeDip) {
                return $spans;
            }
        }

        $entry = array_key_first(array_filter($audit, static fn (array $entry): bool => $entry['span_index'] === $index && $entry['edge'] === $edge));
        $original = $entry === null ? (float) $sectionSpans[$index][$edge.'_time'] : (float) $audit[$entry]['original_time'];
        $moved = ['time' => $dip['time'], 'reason' => 'song_change_dip', 'fade_out' => null, 'song_change_dip' => ['placed_time' => $placed, ...$dip]];
        if (! $start) {
            $moved = $this->afterTheSoundDiesAway($log, $end, $moved, [$placed]);
        }
        $time = (float) $moved['time'];
        $moved = [...$moved, 'seconds_moved' => $time - $original, 'seconds_added' => abs($time - $original)];
        $spans[$index] = $start
            ? ['start_time' => $time, 'end_time' => $span['end_time']]
            : ['start_time' => $span['start_time'], 'end_time' => $time];
        if ($entry === null) {
            $audit[] = ['span_index' => $index, 'edge' => $edge, 'original_time' => $original, 'window' => null, 'cue' => null, 'cues' => [],
                'chosen_pause' => null, 'word_before' => null, 'word_after' => null, 'text_disagreement' => false, ...$moved];
        } else {
            $audit[$entry] = [...$audit[$entry], ...$moved];
        }

        return $spans;
    }

    /**
     * A song's start and end where its music starts and ends, when the cut the other rules placed
     * clearly misses it ({@see SongMusicEdges}). An end moved onto talking over its last notes stops
     * before the first word overlapping decodes agree on (E33); without them it stays at the last note.
     * A start after talking opens in the gap between the last word and the first note
     * ({@see SongStartGap}; E9 as amended 24 December).
     *
     * An ending the separated voice and instruments placed (E29), an edge already refused for review
     * and an opening moved past the item before it are left alone. `song_music_edge` keeps the cut it
     * replaced, so the evidence prepared there stays the same ({@see self::cutBeforeTheMove()}).
     *
     * @param  list<array{start: float, end: float, text: string}>  $cues
     * @param  list<array{start_time: float, end_time: float}>  $sectionSpans
     * @param  list<array{start_time: float, end_time: float}>  $spans
     * @param  list<array<string, mixed>>  $audit
     * @return list<array{start_time: float, end_time: float}>
     */
    private function atTheSongsMusic(MediaProcessingLog $log, array $cues, array $sectionSpans, array $spans, array &$audit, ?AudioTimeline $timeline): array
    {
        if ($timeline === null) {
            return $spans;
        }
        $rule = app(SongMusicEdges::class);
        $track = null;
        $notes = static function () use ($log, &$track): ?SustainedNotesTrack {
            return $track ??= app(SustainedNotes::class)->read($log);
        };
        $songs = array_map(static fn (ServiceSection $song): array => ['start' => (float) $song->start_time, 'end' => (float) $song->end_time],
            array_values($log->serviceSections()->where('section_type', ServiceSectionType::Song)->orderBy('start_time')->get()->all()));

        foreach ($spans as $index => $span) {
            $own = (float) $sectionSpans[$index]['start_time'];
            $others = array_values(array_filter($songs, static fn (array $song): bool => abs($song['start'] - $own) > 0.001));

            foreach (['start', 'end'] as $edge) {
                $entries = array_filter($audit, static fn (array $entry): bool => $entry['span_index'] === $index && $entry['edge'] === $edge);
                if (array_any($entries, static fn (array $entry): bool => isset($entry['voice_removal']) || ($entry['reason'] ?? null) === DependentSongOpening::AUDIT_REASON && $entry['seconds_moved'] > 0.0
                    || in_array($entry['reason'] ?? null, [self::AMBIGUOUS_CUE_ANCHOR, self::SONG_END_UNRESOLVED], true))) {
                    continue;
                }
                $placed = (float) $spans[$index][$edge.'_time'];
                if ($edge === 'start') {
                    $before = array_values(array_filter($others, static fn (array $song): bool => $song['start'] < $placed));
                    $music = $rule->start($timeline, $notes, $placed, $before, $cues);
                    $first = $music['time'] ?? $placed;
                    $opens = app(SongStartGap::class)->start($log, $timeline, $first, ($music['reason'] ?? null) === SongMusicEdges::START_AFTER_TALKING ? $placed : $first);
                    $music ??= $opens - $placed > self::CUE_BOUNDARY_TOLERANCE ? ['time' => $placed, 'reason' => SongMusicEdges::START_AFTER_LAST_WORD] : null;
                } else {
                    $after = array_filter(array_column($others, 'start'), static fn (float $start): bool => $start >= $placed - self::SONG_END_REACH);
                    $music = $rule->end($timeline, $notes, $placed, $after === [] ? null : min($after));
                }
                if ($music === null) {
                    continue;
                }
                $time = $edge === 'start' ? $opens : $this->beforeTalkingOverTheLastNotes($log, $timeline, $music['time']);
                if (($edge === 'start' ? $time >= $spans[$index]['end_time'] : $time <= $spans[$index]['start_time'])
                    || ($music['reason'] === SongMusicEdges::END_PLAYS_ON && $time <= $placed)) {
                    continue;
                }
                $spans[$index] = $edge === 'start'
                    ? ['start_time' => $time, 'end_time' => $spans[$index]['end_time']]
                    : ['start_time' => $spans[$index]['start_time'], 'end_time' => $time];
                $key = array_key_first($entries);
                $original = $key === null ? (float) $sectionSpans[$index][$edge.'_time'] : (float) $audit[$key]['original_time'];
                $moved = ['time' => $time, 'reason' => $music['reason'], 'seconds_moved' => $time - $original, 'seconds_added' => abs($time - $original),
                    'song_music_edge' => ['placed_time' => $placed, 'placed_reason' => $audit[$key]['reason'] ?? null,
                        'placed_fade_out' => $audit[$key]['fade_out'] ?? null, 'music_time' => $music['time']],
                    ...($edge === 'end' ? ['fade_out' => SongMusicEdges::TAIL] : [])];
                if ($key === null) {
                    $audit[] = ['span_index' => $index, 'edge' => $edge, 'original_time' => $original, 'window' => null, 'cue' => null, 'cues' => [],
                        'chosen_pause' => null, 'word_before' => null, 'word_after' => null, 'text_disagreement' => false, ...$moved];
                } else {
                    $audit[$key] = [...$audit[$key], ...$moved];
                }
            }
        }

        return $spans;
    }

    /** The end the music gives, moved ahead of talking its banked decodes agree on; the same end when they are not banked. */
    private function beforeTalkingOverTheLastNotes(MediaProcessingLog $log, AudioTimeline $timeline, float $end): float
    {
        $evidence = app(OutputEdgeWordTimings::class);
        $agreement = app(AgreedEdgeWords::class);
        $windows = app(SongEndSpeechOnset::class)->windows($end, $log->duration);
        $words = [];

        try {
            foreach ($windows as $name => $window) {
                $words[$name] = $agreement->aligned($evidence->read($log, $window)['tokens'], $window['start']);
            }
        } catch (OutputEdgeTimingsMissing) {
            return $end;
        }

        return app(SongMusicEdges::class)->beforeTalking($timeline, $end, $words, $windows);
    }

    /**
     * Whether the transcript fails to say what was sung across a change of song: a cue of
     * {@see self::SONG_CHANGE_STRETCHED_CUE} seconds or more, or the same words three cues running.
     *
     * @param  list<array{start: float, end: float, text: string}>  $cues
     */
    private function transcriptBreaksDown(array $cues, float $change): bool
    {
        $near = array_values(array_filter($cues, static fn (array $cue): bool => $cue['end'] > $change - self::SONG_CHANGE_TRANSCRIPT_REACH
            && $cue['start'] < $change + self::SONG_CHANGE_TRANSCRIPT_REACH));
        usort($near, static fn (array $a, array $b): int => $a['start'] <=> $b['start']);
        $words = static fn (array $cue): string => trim((string) preg_replace('/[^a-z ]+/', '', strtolower($cue['text'])));

        foreach ($near as $index => $cue) {
            if ($cue['end'] - $cue['start'] >= self::SONG_CHANGE_STRETCHED_CUE) {
                return true;
            }
            if ($index >= 2 && $words($cue) !== '' && $words($cue) === $words($near[$index - 1]) && $words($cue) === $words($near[$index - 2])) {
                return true;
            }
        }

        return false;
    }

    /**
     * The quietest whole second between two times, by the loudest frame in it, and how far it falls
     * below the median of the 30 s before it. Seconds with no finite frame are not candidates.
     *
     * @param  array{samples: list<array{time: float, rms: float}>, threshold: float}  $levels
     * @return array{time: float, level: float, depth: float}|null
     */
    private function quietestSecond(array $levels, float $from, float $until): ?array
    {
        $loudest = [];
        foreach ($levels['samples'] as $sample) {
            if (is_finite($sample['rms']) && $sample['time'] >= floor($from) - 30 && $sample['time'] < $until + 1) {
                $second = (int) floor($sample['time']);
                $loudest[$second] = max($loudest[$second] ?? -INF, $sample['rms']);
            }
        }
        $quietest = null;
        for ($second = (int) floor($from); $second <= (int) floor($until); $second++) {
            if (isset($loudest[$second]) && ($quietest === null || $loudest[$second] < $loudest[$quietest])) {
                $quietest = $second;
            }
        }
        if ($quietest === null) {
            return null;
        }
        $before = array_values(array_filter(array_map(static fn (int $second): ?float => $loudest[$second] ?? null, range($quietest - 30, $quietest - 1)), is_float(...)));
        if ($before === []) {
            return null;
        }
        sort($before);

        return ['time' => $quietest + 0.5, 'level' => $loudest[$quietest], 'depth' => $before[intdiv(count($before), 2)] - $loudest[$quietest]];
    }

    /**
     * A muted recording can open on a microphone check (957). Check the opening the dead-feed
     * rule actually exposes, after that rule, using the same banked identity as the edge step.
     *
     * @param  list<array{start: float, end: float, text: string}>  $cues
     * @param  list<array{start_time: float, end_time: float}>  $spans
     * @param  list<array<string, mixed>>  $audit
     * @return list<array{start_time: float, end_time: float}>
     */
    private function withDeadFeedOpeningCheck(MediaProcessingLog $log, array $cues, array $spans, array &$audit): array
    {
        foreach ($audit as &$entry) {
            if ($entry['edge'] !== 'start' || ! isset($entry['dead_feed']['time'])) {
                continue;
            }
            $index = (int) $entry['span_index'];
            $span = $spans[$index] ?? null;

            if ($span === null) {
                continue;
            }

            $original = (float) $span['start_time'];
            $placed = $this->wordPauseEdge($log, $cues, $original, 'start');
            if ($placed === null) {
                continue;
            }
            $decision = $this->placedEdge($log, $placed['words'], $placed['window'], $cues, $original, 'start', songEnds: false);
            [$decision, $check] = $this->sentenceChecked($log, $cues, $placed['words'], $placed['window'], $original, 'start', $decision, deadFeedOpening: true);
            // Only a move inward: the dead feed before this opening holds nothing to take back in.
            if (! ($check['moved'] ?? false) || $decision['time'] <= $original || $decision['time'] >= $span['end_time']) {
                continue;
            }
            $spans[$index] = [...$span, 'start_time' => (float) $decision['time']];
            $entry = [...$entry, ...$decision, 'reason' => 'sentence_check', 'sentence_check' => $check,
                'seconds_moved' => $decision['time'] - $entry['original_time'], 'seconds_added' => abs($decision['time'] - $entry['original_time'])];
        }
        unset($entry);

        return $spans;
    }

    /**
     * Never use a loudness threshold to discard a quiet note or a brief live sample. Only a
     * prefix of digital zero lasting at least two seconds may move a song's opening. An entirely
     * silent song has no opening to find; its existing content review remains responsible for it.
     *
     * @param  array{samples: list<array{time: float, rms: float}>, threshold: float}  $levels
     */
    private function songStartAfterDigitalSilence(array $levels, float $start, float $until): ?float
    {
        $samples = $this->samplesBetween($levels, $start, $until);
        $first = $samples[0]['time'] ?? null;
        $previous = $start;
        $rms = app(RmsAnalysisService::class);

        foreach ($samples as $sample) {
            if (self::SONG_SILENCE_MAXIMUM_SAMPLE_GAP + 0.0001 < $sample['time'] - $previous) {
                return null;
            }
            $previous = $sample['time'];

            if ($rms->isDigitalSilence($sample['rms'])) {
                continue;
            }

            return $first !== null && $sample['time'] - $first >= self::DEAD_FEED_SECONDS
                ? max($start, $sample['time'] - self::DEAD_FEED_LEAD)
                : null;
        }

        return null;
    }

    /**
     * Whether a transcript cue that begins inside a stretch about to be skipped as dead feed sounds:
     * at least {@see self::HEARD_CUE_LIVE_SHARE} of its frames are above the dropout floor. A reader
     * spoken into a feed on that floor never reaches the threshold (1308's reading, ruled late), yet
     * the words are there; cues over digital zero (1347, 1020) are words no feed carried.
     *
     * @param  array{samples: list<array{time: float, rms: float}>, threshold: float}  $levels
     * @param  list<array{start: float, end: float, text: string}>  $cues
     */
    private function transcribedSpeechSounds(array $levels, array $cues, float $from, float $to): bool
    {
        foreach ($cues as $cue) {
            if (! TranscriptCueEvidence::hasWords($cue) || $cue['start'] < $from || $cue['start'] >= $to || $cue['end'] <= $cue['start']) {
                continue;
            }
            $samples = $this->samplesBetween($levels, $cue['start'], min($cue['end'], $to));
            if ($samples === []) {
                continue;
            }
            $live = count(array_filter($samples, fn (array $sample): bool => ! $this->isDeadFeed($sample['rms'])));
            if ($live >= self::HEARD_CUE_LIVE_SHARE * count($samples)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Just before the first sound heard after a start, when at least {@see self::DEAD_FEED_SECONDS}
     * of the stretch before it is dead feed; otherwise null.
     *
     * @param  array{samples: list<array{time: float, rms: float}>, threshold: float}  $levels
     */
    private function firstSoundAfterDeadFeed(array $levels, float $start, float $until): ?float
    {
        $samples = $this->samplesBetween($levels, $start, $until);
        $heard = $this->heardRuns($samples, $levels['threshold']);

        if ($heard === []) {
            return null;
        }

        $sound = $heard[0]['start'];

        if ($this->deadSeconds($samples, $start, $sound) < self::DEAD_FEED_SECONDS) {
            return null;
        }

        $time = max($start, $sound - self::DEAD_FEED_LEAD);

        return $time > $start + 0.001 ? $time : null;
    }

    /**
     * Where the feed goes dead after the last sound heard before an end, when at least
     * {@see self::DEAD_FEED_SECONDS} of the stretch from there is dead feed; otherwise null.
     *
     * @param  array{samples: list<array{time: float, rms: float}>, threshold: float}  $levels
     */
    private function deadFeedAfterLastSound(array $levels, float $from, float $end): ?float
    {
        $samples = $this->samplesBetween($levels, $from, $end);
        $heard = $this->heardRuns($samples, $levels['threshold']);

        if ($heard === []) {
            return null;
        }

        $sound = $heard[count($heard) - 1]['end'];
        $dead = null;
        $count = count($samples);

        for ($i = 0; $i < $count; $i++) {
            if ($samples[$i]['time'] <= $sound || ! $this->isDeadFeed($samples[$i]['rms'])) {
                continue;
            }

            $j = $i;
            while ($j + 1 < $count && $this->isDeadFeed($samples[$j + 1]['rms'])) {
                $j++;
            }

            $runEnd = $samples[$j + 1]['time'] ?? $end;
            if ($runEnd - $samples[$i]['time'] >= self::DEAD_FEED_RUN_SECONDS - 0.0001) {
                $dead = $samples[$i]['time'];

                break;
            }

            $i = $j;
        }

        if ($dead === null || $this->deadSeconds($samples, $dead, $end) < self::DEAD_FEED_SECONDS) {
            return null;
        }

        return $dead < $end - 0.001 ? $dead : null;
    }

    /**
     * Whether every sound level in the stretch is under the speech threshold, and the stretch is covered.
     *
     * @param  array{samples: list<array{time: float, rms: float}>, threshold: float}  $levels
     */
    private function quietThroughout(array $levels, float $from, float $to): bool
    {
        $samples = $this->samplesBetween($levels, $from, $to);

        return $samples !== [] && ! array_any($samples, static fn (array $sample): bool => ! is_finite($sample['rms']) ? false : $sample['rms'] >= $levels['threshold']);
    }

    /**
     * Whether the levels fall below their threshold for {@see self::SAME_WORD_QUIET} or longer between two times.
     *
     * @param  array{samples: list<array{time: float, rms: float}>, threshold: float}  $levels
     */
    private function quietBetween(array $levels, float $from, float $to): bool
    {
        $quietFrom = null;
        foreach ($this->samplesBetween($levels, $from, $to) as $sample) {
            if (is_finite($sample['rms']) && $sample['rms'] >= $levels['threshold']) {
                $quietFrom = null;

                continue;
            }
            $quietFrom ??= $sample['time'];
            if ($sample['time'] - $quietFrom >= self::SAME_WORD_QUIET) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array{samples: list<array{time: float, rms: float}>, threshold: float}  $levels
     * @return list<array{time: float, rms: float}>
     */
    private function samplesBetween(array $levels, float $from, float $to): array
    {
        return array_values(array_filter($levels['samples'], static fn (array $sample): bool => $sample['time'] >= $from && $sample['time'] <= $to));
    }

    /**
     * The runs of consecutive live samples (above the dead feed) that last {@see self::HEARD_SECONDS}
     * and reach the threshold at least once.
     *
     * @param  list<array{time: float, rms: float}>  $samples
     * @return list<array{start: float, end: float}>
     */
    private function heardRuns(array $samples, float $threshold): array
    {
        $runs = [];
        $run = null;
        $heard = static fn (array $run): bool => $run['peak'] >= $threshold && self::HEARD_SECONDS - 0.0001 <= $run['end'] - $run['start'];

        foreach ($samples as $sample) {
            if (! $this->isDeadFeed($sample['rms'])) {
                $run = $run === null
                    ? ['start' => $sample['time'], 'end' => $sample['time'], 'peak' => $sample['rms']]
                    : [...$run, 'end' => $sample['time'], 'peak' => max($run['peak'], $sample['rms'])];

                continue;
            }

            if ($run !== null && $heard($run)) {
                $runs[] = ['start' => $run['start'], 'end' => $run['end']];
            }
            $run = null;
        }

        if ($run !== null && $heard($run)) {
            $runs[] = ['start' => $run['start'], 'end' => $run['end']];
        }

        return $runs;
    }

    /**
     * Seconds of dead feed between two times: each dead sample counts until the next sample.
     *
     * @param  list<array{time: float, rms: float}>  $samples
     */
    private function deadSeconds(array $samples, float $from, float $to): float
    {
        $seconds = 0.0;

        foreach ($samples as $index => $sample) {
            if ($sample['time'] < $from || $sample['time'] >= $to || ! $this->isDeadFeed($sample['rms'])) {
                continue;
            }

            $seconds += min($samples[$index + 1]['time'] ?? $to, $to) - $sample['time'];
        }

        return $seconds;
    }

    private function isDeadFeed(float $rms): bool
    {
        return $rms <= DeadFeedInsideSection::DROPOUT_LEVEL_DB;
    }

    /**
     * Where the words place an edge, with the guards on what they cannot show: one placement for
     * the plan and for the cut the sentence check is asked about, or a guarded edge's answer is
     * never found (Codex review, 2026-10-13).
     *
     * @param  list<array{start: float, end: float, word: string}>  $words
     * @param  array{start: float, end: float, cues: list<array{start: float, end: float, text: string}>, between?: true}  $window
     * @param  list<array{start: float, end: float, text: string}>  $cues
     * @return array{time: float, chosen_pause: array{start: float, end: float}, word_before: array{start: float, end: float, word: string}|null, word_after: array{start: float, end: float, word: string}|null, candidate_anchors?: list<array{start: float, end: float, word: string}>}
     */
    private function placedEdge(MediaProcessingLog $log, array $words, array $window, array $cues, float $original, string $edge, bool $songEnds, ?string $closingLine = null, bool $untied = false): array
    {
        $unclipped = $this->withoutClippedOpening($words, $window, $cues);
        $decision = $this->wordPause($words, $unclipped, $original, $edge, $closingLine, $untied);

        if ($edge === 'start') {
            // A song start drops the rest of a spoken sentence on purpose ({@see self::afterSongOpeningSentence()}).
            $decision = $songEnds ? $decision : $this->keptOpeningInvitation($words, $unclipped, $original, $decision);
            $decision = $songEnds ? $decision : $this->openedOnStraddledInvitation($log, $words, $unclipped, $original, $decision);
            $decision = $this->keptAtHeardStart($log, $words, $original, $decision);

            return $songEnds ? $this->keptMusicalOpening($log, $original, $decision) : $this->afterOpeningSentenceTail($words, $window, $cues, $original, $decision);
        }

        return $songEnds ? $decision : $this->atWideSentenceStop($log, $cues, $original, $this->keptOutOfMusic($log, $original, $decision));
    }

    /**
     * A spoken end still moved inward between two words of one sentence, after
     * {@see self::atWideSentenceStop()} found no stop to go on to, is left to the operator: 1626's
     * reading lost "the Lord" and 2796's kept "Well, it's good that" (7 of 885 spoken ends,
     * 11-27). A cut before every word of the window drops a whole line on purpose (1960's
     * "let's pray, shall we?", ruled right), so it needs a word before it.
     *
     * @param  array<string, mixed>  $decision  The end as placed, after its sound guards
     */
    private function stopsInsideASentence(array $decision, float $original): bool
    {
        $before = $decision['word_before']['word'] ?? null;
        $after = $decision['word_after']['word'] ?? null;

        return is_string($before) && is_string($after)
            && $decision['time'] < $original - self::CUE_BOUNDARY_TOLERANCE
            && ! $this->endsSentence($before) && preg_match('/^\p{Ll}/u', trim($after)) === 1;
    }

    /**
     * A spoken end moved inward to before a lower-case word is inside a sentence: it goes on to the
     * first stop the edge's wide decode heard, no later than detection put the end. The longest pause
     * cut 2458's reading before "the angel left her", where the timing decode had no stops for
     * {@see self::atSentenceEnd()} to go back to (11-27). Preparation banks the wide decode for every
     * span edge; where it is not banked, or heard no stop, the cut stands.
     *
     * @param  list<array{start: float, end: float, text: string}>  $cues
     * @param  array{time: float, chosen_pause: array{start: float, end: float}, word_before: array{start: float, end: float, word: string}|null, word_after: array{start: float, end: float, word: string}|null, candidate_anchors?: list<array{start: float, end: float, word: string}>}  $decision
     * @return array{time: float, chosen_pause: array{start: float, end: float}, word_before: array{start: float, end: float, word: string}|null, word_after: array{start: float, end: float, word: string}|null, candidate_anchors?: list<array{start: float, end: float, word: string}>}
     */
    private function atWideSentenceStop(MediaProcessingLog $log, array $cues, float $original, array $decision): array
    {
        $after = $decision['word_after'];

        if (isset($decision['candidate_anchors']) || $decision['time'] >= $original - self::CUE_BOUNDARY_TOLERANCE
            || $after === null || preg_match('/^\p{Ll}/u', trim($after['word'])) !== 1) {
            return $decision;
        }

        $evidence = app(OutputEdgeWordTimings::class);
        $window = $evidence->window($cues, $original, $log->duration, $log);

        if ($window === null || ! isset($window['window_rule'])) {
            return $decision;
        }

        try {
            $words = $evidence->read($log, $window)['words'];
        } catch (OutputEdgeTimingsMissing) {
            return $decision;
        }

        foreach ($words as $index => $word) {
            if ($word['end'] > $decision['time'] && $word['end'] <= $original + self::CUE_BOUNDARY_TOLERANCE && $this->endsSentence($word['word'])) {
                $next = $words[$index + 1] ?? null;

                return ['time' => $word['end'], 'chosen_pause' => ['start' => $word['end'], 'end' => max($word['end'], $next['start'] ?? $word['end'])],
                    'word_before' => $word, 'word_after' => $next];
            }
        }

        return $decision;
    }

    /**
     * A window opens a second before its cues. Where another line is still being said there, the
     * margin before the decode's first word is clipped speech, not a pause: 1216's margin inside
     * "just been" started a song on the sermon's "talking about" (operator listening, 2026-10-26).
     * Heard again on 10-26, the cuts it moves in 961, 1221 and 1055 are as good or better. The
     * closing margin stays: the decode hears to the window's end, and a gap there after the last
     * word is heard (1200's song start after "to you.", ruled right).
     *
     * @param  list<array{start: float, end: float, word: string}>  $words
     * @param  array{start: float, end: float, cues: list<array{start: float, end: float, text: string}>, between?: true}  $window
     * @param  list<array{start: float, end: float, text: string}>  $cues
     * @return array{start: float, end: float, cues: list<array{start: float, end: float, text: string}>, between?: true}
     */
    private function withoutClippedOpening(array $words, array $window, array $cues): array
    {
        $clipped = $words !== [] && array_any($cues, static fn (array $cue): bool => ! in_array($cue, $window['cues'], true)
            && $cue['start'] < $window['start'] - self::CUE_BOUNDARY_TOLERANCE && $cue['end'] > $window['start'] + self::CUE_BOUNDARY_TOLERANCE);

        return $clipped ? [...$window, 'start' => max($window['start'], min(array_column($words, 'start')))] : $window;
    }

    /**
     * Wide decoding supplies sentence stops, while matching words retain their original times.
     * A unique three-word match binds text across contexts; uncertain or changed words authorise
     * no stop. Only a sentence ending beyond the old decode may introduce a new timing anchor.
     *
     * @param  list<array{start: float, end: float, word: string}>  $timing
     * @param  list<array{start: float, end: float, word: string}>  $wide
     * @param  array{start: float, end: float, cues: list<array{start: float, end: float, text: string}>, right_boundary?: string}  $window
     * @param  list<array{start: float, end: float, text: string}>  $cues
     * @return list<array{start: float, end: float, word: string}>
     */
    private function sentenceEvidenceAtTiming(array $timing, array $wide, array $window, array $cues): array
    {
        $result = [];
        $lastMatch = null;
        $match = null;
        foreach ($timing as $index => $word) {
            $from = max(0, min($index - 1, count($timing) - 3));
            $phrase = array_map(fn (array $token): string => $this->normalize($token['word']), array_slice($timing, $from, 3));
            $matches = [];
            if (count($phrase) === 3 && ! in_array('', $phrase, true)) {
                for ($i = 0; $i <= count($wide) - 3; $i++) {
                    if (array_map(fn (array $token): string => $this->normalize($token['word']), array_slice($wide, $i, 3)) === $phrase) {
                        $matches[] = $i + $index - $from;
                    }
                }
            }
            $match = count($matches) === 1 ? $matches[0] : null;
            $text = (string) preg_replace('/[.!?]+[\'"’”)]*$/u', '', trim($word['word']));
            if ($match !== null) {
                $lastMatch = $match;
                if ($this->wideSentenceStop($wide, $match, $window, $cues)) {
                    $text .= '.';
                }
            }
            $result[] = [...$word, 'word' => $text];
        }
        $last = $timing[array_key_last($timing)] ?? null;
        if ($last !== null && $lastMatch !== null && $match !== null) {
            foreach (array_slice($wide, $lastMatch + 1, null, true) as $index => $word) {
                if ($word['start'] < $last['end']) {
                    continue;
                }
                $text = (string) preg_replace('/[.!?]+[\'"’”)]*$/u', '', trim($word['word']));
                $result[] = [...$word, 'word' => $text.($this->wideSentenceStop($wide, $index, $window, $cues) ? '.' : '')];
            }
        }

        return $result;
    }

    /**
     * @param  list<array{start: float, end: float, word: string}>  $words
     * @param  array{start: float, end: float, right_boundary?: string}  $window
     * @param  list<array{start: float, end: float, text: string}>  $cues
     */
    private function wideSentenceStop(array $words, int $index, array $window, array $cues): bool
    {
        $word = $words[$index];
        $next = $words[$index + 1] ?? null;
        if (($window['right_boundary'] ?? null) === 'cap' && $word['end'] > $window['end'] - 1.0) {
            return false;
        }
        if ($next === null && array_any($cues, static fn (array $cue): bool => $cue['start'] < $word['end'] - self::CUE_BOUNDARY_TOLERANCE
            && $cue['start'] < $window['end'] - self::CUE_BOUNDARY_TOLERANCE && $cue['end'] > $window['end'] + self::CUE_BOUNDARY_TOLERANCE)) {
            return false;
        }

        return $this->endsSentence($word['word']) || ($next !== null && $next['start'] - $word['end'] >= self::SONG_START_SENTENCE_PAUSE);
    }

    /**
     * A song opening in a sentence drops the remainder of that sentence (operator, 2026-10-26).
     * Use only this edge's decode: overlapping windows can put the same word on both sides.
     * The classifier cannot distinguish an announcement over the band from singing (4735).
     * A full stop or a second without words ends the sentence; a window margin alone does not.
     * Smeared words cannot establish a sentence's timing, so they never authorise a trim.
     * A capped window cannot establish a stop in its last second. The 10-26 continuation
     * guard also remains: a full stop at the decode's end can be its guess at a cut-off word
     * ("the song that we play." for "played through before the service began", 948 §711).
     * A transcript cue continuing past it still makes that stop uncertain.
     *
     * @param  list<array{start: float, end: float, word: string}>  $words
     * @param  array{start: float, end: float, cues: list<array{start: float, end: float, text: string}>, right_boundary?: string}  $window
     * @param  list<array{start: float, end: float, text: string}>  $cues
     * @param  array{time: float, chosen_pause: array{start: float, end: float}, word_before: array{start: float, end: float, word: string}|null, word_after: array{start: float, end: float, word: string}|null, candidate_anchors?: list<array{start: float, end: float, word: string}>}  $decision
     * @return array{time: float, chosen_pause: array{start: float, end: float}, word_before: array{start: float, end: float, word: string}|null, word_after: array{start: float, end: float, word: string}|null, candidate_anchors?: list<array{start: float, end: float, word: string}>}
     */
    private function afterSongOpeningSentence(array $words, array $window, array $cues, array $decision, bool $textEvidence = false): array
    {
        if (isset($decision['candidate_anchors'])) {
            return $decision;
        }

        $words = array_values(array_filter($words, static fn (array $word): bool => $word['end'] > $word['start']));
        $cut = $decision['time'];
        $before = null;
        $after = null;
        $inside = null;

        foreach ($words as $word) {
            if ($word['start'] < $cut && $word['end'] > $cut) {
                $inside = $word;
            }
            if ($word['end'] <= $cut) {
                $before = $word;
            }
            if ($after === null && $word['start'] >= $cut) {
                $after = $word;
            }
        }

        if ($inside === null && ($before === null || $after === null || $this->endsSentence($before['word'])
            || $after['start'] - $before['end'] >= self::SONG_START_SENTENCE_PAUSE)) {
            return $decision;
        }

        foreach ($this->pauses($words, $window) as $pause) {
            if ($pause['start'] < $cut || $pause['word_before'] === null) {
                continue;
            }
            if (array_any($words, static fn (array $word): bool => $word['end'] > $cut && $word['start'] <= $pause['start']
                && $word['end'] - $word['start'] > self::ANCHOR_REACH)) {
                return $decision;
            }
            if (! $this->endsSentence($pause['word_before']['word'])
                && ($textEvidence || $pause['word_after'] === null || $pause['length'] < self::SONG_START_SENTENCE_PAUSE)) {
                continue;
            }
            if (($window['right_boundary'] ?? null) === 'cap' && $pause['word_before']['end'] > $window['end'] - 1.0) {
                continue;
            }
            if ($pause['word_after'] === null && array_any($cues, static fn (array $cue): bool => $cue['start'] < $pause['start'] - self::CUE_BOUNDARY_TOLERANCE
                && $cue['start'] < $window['end'] - self::CUE_BOUNDARY_TOLERANCE && $cue['end'] > $window['end'] + self::CUE_BOUNDARY_TOLERANCE)) {
                return $decision;
            }

            return ['time' => $pause['start'], 'chosen_pause' => ['start' => $pause['start'], 'end' => $pause['end']],
                'word_before' => $pause['word_before'], 'word_after' => $pause['word_after']];
        }

        return $decision;
    }

    /**
     * The Amen that closes the item before is never where the next one opens, whoever says it: the pause rule opened
     * 982's reading on a 5 s smear of the prayer's "amen" and 1321's reading in the pause before the prayer's "Amen."
     * (defect-fix plan F4, 10-30). A spoken start whose first kept word is a lone Amen opens where that Amen stops. A song
     * start is left alone: its introduction can play in under the congregation's Amen (1282 §3533, heard right at 1902.16
     * with "Amen." from 1902.55).
     *
     * @param  array<string, mixed>  $decision
     * @param  list<array{start: float, end: float, word: string}>  $words
     * @return array<string, mixed>
     */
    private function afterClosingAmen(array $decision, array $words): array
    {
        $cut = (float) $decision['time'];
        $kept = array_values(array_filter($words, static fn (array $word): bool => $word['end'] > $cut + self::CUE_BOUNDARY_TOLERANCE));
        usort($kept, static fn (array $a, array $b): int => $a['start'] <=> $b['start']);

        // Where the next word starts before the Amen stops, there is no gap after it to open in.
        if ($kept === [] || $this->normalize($kept[0]['word']) !== 'amen'
            || (isset($kept[1]) && $kept[1]['start'] < $kept[0]['end'] - self::CUE_BOUNDARY_TOLERANCE)) {
            return $decision;
        }

        return ['time' => $kept[0]['end'], 'chosen_pause' => ['start' => $kept[0]['end'], 'end' => $kept[1]['start'] ?? $kept[0]['end']],
            'word_before' => $kept[0], 'word_after' => $kept[1] ?? null];
    }

    /**
     * A spoken end the pause rule carries outward into music stays where detection put it: a
     * 30 s "Thank you." whisper heard over 1275's next song widened the edge's window, and the
     * largest pause after a sung "Amen." took the sermon 19 s into the song (operator listening,
     * 2026-10-12). Moves within {@see self::MUSIC_MOVE_SECONDS}, such as the tail after the last
     * word, stand: the classifier's windows are coarser than that.
     *
     * @param  array{time: float, chosen_pause: array{start: float, end: float}, word_before: array{start: float, end: float, word: string}|null, word_after: array{start: float, end: float, word: string}|null, candidate_anchors?: list<array{start: float, end: float, word: string}>}  $decision
     * @return array{time: float, chosen_pause: array{start: float, end: float}, word_before: array{start: float, end: float, word: string}|null, word_after: array{start: float, end: float, word: string}|null, candidate_anchors?: list<array{start: float, end: float, word: string}>}
     */
    private function keptOutOfMusic(MediaProcessingLog $log, float $original, array $decision): array
    {
        if ($decision['time'] <= $original + self::MUSIC_MOVE_SECONDS) {
            return $decision;
        }

        $timeline = $this->timeline($log);

        if ($timeline === null || $timeline->musicShare($original, $decision['time']) < 0.5) {
            return $decision;
        }

        return ['time' => $original, 'chosen_pause' => ['start' => $original, 'end' => $original], 'word_before' => null, 'word_after' => null];
    }

    /**
     * A start moved inward off a decode smeared across it stays where detection put it when the
     * classifier hears speech there: the smear gives no word timing, so the pause after it may
     * drop the output's first sentence (932's 20 s "We", 1237's 6 s "busy"; operator listening,
     * 2026-10-11). Where the classifier hears music, the move may be dropping a song's outro, and
     * it stands.
     *
     * @param  list<array{start: float, end: float, word: string}>  $words
     * @param  array{time: float, chosen_pause: array{start: float, end: float}, word_before: array{start: float, end: float, word: string}|null, word_after: array{start: float, end: float, word: string}|null, candidate_anchors?: list<array{start: float, end: float, word: string}>}  $decision
     * @return array{time: float, chosen_pause: array{start: float, end: float}, word_before: array{start: float, end: float, word: string}|null, word_after: array{start: float, end: float, word: string}|null, candidate_anchors?: list<array{start: float, end: float, word: string}>}
     */
    private function keptAtHeardStart(MediaProcessingLog $log, array $words, float $original, array $decision): array
    {
        if ($decision['time'] <= $original + self::CUE_BOUNDARY_TOLERANCE
            || ! array_any($words, static fn (array $word): bool => $word['end'] - $word['start'] > self::ANCHOR_REACH && $word['start'] < $original - 0.001 && $word['end'] > $original + 0.001)) {
            return $decision;
        }

        $timeline = $this->timeline($log);
        $window = $timeline?->windowAt($original);

        // Speech above music, not confidently speech alone: 932's sermon opened in a window the
        // classifier heard as mixed.
        if ($timeline === null || $window === null || $timeline->windows[$window]['speech'] <= $timeline->windows[$window]['music']) {
            return $decision;
        }

        return ['time' => $original, 'chosen_pause' => ['start' => $original, 'end' => $original], 'word_before' => null, 'word_after' => null];
    }

    /**
     * A song's start detection put in music, which the pause rule moves later across music, stays
     * where detection put it: a detected musical opening is always in (D6). The pause after a decode stretched over the
     * opening dropped it: 1267's "Your" ran 10.7 s and took 10 s of introduction, 1275's `music*`
     * marker took 4 s, and 1267's "you." 1 s of a start the operator had heard as right
     * (corpus measurement, 2026-10-25). A move across speech, a spoken introduction, stands, as
     * does one across a window heard as both: at 63 song starts a band playing in under "Let's stand
     * and sing." made the window mixed, and keeping the start would cut into the spoken "sing.". 1200's start, detected in the
     * spoken "I will give thanks to you." and heard right after it, moves too.
     *
     * @param  array{time: float, chosen_pause: array{start: float, end: float}, word_before: array{start: float, end: float, word: string}|null, word_after: array{start: float, end: float, word: string}|null, candidate_anchors?: list<array{start: float, end: float, word: string}>}  $decision
     * @return array{time: float, chosen_pause: array{start: float, end: float}, word_before: array{start: float, end: float, word: string}|null, word_after: array{start: float, end: float, word: string}|null, candidate_anchors?: list<array{start: float, end: float, word: string}>}
     */
    private function keptMusicalOpening(MediaProcessingLog $log, float $original, array $decision): array
    {
        if ($decision['time'] <= $original + self::CUE_BOUNDARY_TOLERANCE) {
            return $decision;
        }

        $timeline = $this->timeline($log);
        $window = $timeline?->windowAt($original);

        // Where detection's start is still in speech, the opening is later and the move goes toward it.
        if ($timeline === null || $window === null || $timeline->classOf($window) !== SoundClass::Music
            || $timeline->classShare(SoundClass::Music, $original, $decision['time']) < 0.5) {
            return $decision;
        }

        return ['time' => $original, 'chosen_pause' => ['start' => $original, 'end' => $original], 'word_before' => null, 'word_after' => null];
    }

    /**
     * For an edge between two lines, the pause it sits in, or the one nearest it: the window's
     * margins are not where either line stops.
     *
     * @param  list<array{start: float, end: float, word: string}>  $words
     * @param  array{start: float, end: float, cues: list<array{start: float, end: float, text: string}>}  $window
     * @return array{time: float, chosen_pause: array{start: float, end: float}, word_before: array{start: float, end: float, word: string}|null, word_after: array{start: float, end: float, word: string}|null}
     */
    private function nearestPause(array $words, array $window, float $original, string $edge): array
    {
        $inside = array_values(array_filter($this->pauses($words, $window), static fn (array $pause): bool => $pause['word_before'] !== null && $pause['word_after'] !== null));

        if ($inside === []) {
            return $this->pause($words, $window, $original, $edge);
        }

        usort($inside, static fn (array $a, array $b): int => abs(max($a['start'], min($original, $a['end'])) - $original) <=> abs(max($b['start'], min($original, $b['end'])) - $original));
        $pause = $inside[0];

        return ['time' => max($pause['start'], min($original, $pause['end'])),
            'chosen_pause' => ['start' => $pause['start'], 'end' => $pause['end']],
            'word_before' => $pause['word_before'], 'word_after' => $pause['word_after']];
    }

    /**
     * The identity an answer to a refused edge is given on: the edge, why it was refused, where the
     * evidence put it, the output it is an edge of, and the evidence around it. An answer applies
     * only where all five match (Codex review, 2026-10-07): new evidence that lands on the same
     * times is not what the operator heard, and an answer about one output's edge says nothing
     * about the same edge in another.
     *
     * @param  array<string, mixed>  $entry  A `cue_edge_widening` entry
     */
    public static function edgeAnswerKey(array $entry): string
    {
        return sprintf('%s|%s|%.2f|%.2f|%s|%s', $entry['edge'] ?? '', $entry['unresolved_reason'] ?? $entry['reason'] ?? '',
            (float) ($entry['proposed_time'] ?? $entry['time'] ?? 0.0), (float) ($entry['original_time'] ?? 0.0),
            $entry['output'] ?? '', $entry['evidence'] ?? '');
    }

    /**
     * Each refused edge's output and evidence identity ({@see self::edgeAnswerKey()}). The output
     * is the spans it is planned from and how: a song's clip, a sermon's composed parts. The
     * evidence is everything an edge rule reads near the edge: the transcript's lines, the words
     * decoded at the edge and at the speech after a song, the classifier's windows and the sound
     * levels, within a song end's reach either side.
     *
     * @param  list<array{start_time: float, end_time: float}>  $sectionSpans
     * @param  list<array{start: float, end: float, text: string}>  $cues
     * @param  array{samples: list<array{time: float, rms: float}>, threshold: float}|null  $levels
     * @param  list<array<string, mixed>>  $audit
     * @return list<array<string, mixed>>
     */
    private function withAnswerIdentity(MediaProcessingLog $log, array $sectionSpans, bool $songEnds, bool $sermonEnd, array $cues, ?array $levels, ?AudioTimeline $timeline, array $audit): array
    {
        $refused = static fn (array $entry): bool => in_array($entry['reason'] ?? null, [self::AMBIGUOUS_CUE_ANCHOR, self::SONG_END_UNRESOLVED, self::SPOKEN_END_UNRESOLVED, self::SPOKEN_START_UNRESOLVED], true);

        if (! array_any($audit, $refused)) {
            return $audit;
        }

        $output = self::fingerprint(['spans' => array_map(static fn (array $span): array => [round($span['start_time'], 3), round($span['end_time'], 3)], $sectionSpans),
            'song_ends' => $songEnds, 'sermon_end' => $sermonEnd]);
        $levels ??= $this->levels($log);
        $timeline ??= $this->timeline($log);
        $evidence = app(OutputEdgeWordTimings::class);

        foreach ($audit as &$entry) {
            if (! $refused($entry)) {
                continue;
            }

            $times = [(float) $entry['original_time'], (float) $entry['time'], ...array_map(floatval(...), array_filter([$entry['moved_beside_song_from'] ?? null, $entry['onset_bound'] ?? null], is_numeric(...)))];
            [$from, $to] = [min($times) - self::SONG_END_REACH, max($times) + self::SONG_END_REACH];
            $words = [];

            foreach (array_filter([$entry['window'] ?? null, isset($entry['speech_cue']['start']) ? $evidence->timingWindow($cues, (float) $entry['speech_cue']['start'], $log->duration) : null]) as $window) {
                try {
                    $words[] = array_map(static fn (array $word): array => [round($word['start'], 3), round($word['end'], 3), $word['word']], $evidence->read($log, $window)['words']);
                } catch (OutputEdgeTimingsMissing) {
                    $words[] = null;
                }
            }

            $entry['output'] = $output;
            $entry['evidence'] = self::fingerprint([
                'cues' => array_values(array_map(static fn (array $cue): array => [round($cue['start'], 3), round($cue['end'], 3), $cue['text']],
                    array_filter($cues, static fn (array $cue): bool => $cue['end'] > $from && $cue['start'] < $to))),
                'words' => $words,
                'timeline' => $timeline === null ? null : array_values(array_map(static fn (array $window): array => [round($window['start'], 3), round($window['music'], 3), round($window['speech'], 3)],
                    array_filter($timeline->windows, static fn (array $window): bool => $window['end'] > $from && $window['start'] < $to))),
                'levels' => $levels === null ? null : [round($levels['threshold'], 2), ...array_values(array_map(static fn (array $sample): array => [round($sample['time'], 2), round($sample['rms'], 2)],
                    array_filter($levels['samples'], static fn (array $sample): bool => $sample['time'] >= $from && $sample['time'] <= $to)))],
            ]);
        }
        unset($entry);

        return $audit;
    }

    /** @param array<string, mixed> $value */
    private static function fingerprint(array $value): string
    {
        return substr(hash('sha256', json_encode($value, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION)), 0, 16);
    }

    /**
     * Refused edges an operator has answered, heard from the excerpts of the recording around
     * them: "right" keeps the cut, "cut_at" moves it to the time given. Only an answer given on
     * this evidence applies ({@see self::edgeAnswerKey()}); the audit keeps the refusal's reason.
     *
     * @param  list<array{start_time: float, end_time: float}>  $spans
     * @param  list<array<string, mixed>>  $audit
     * @return list<array{start_time: float, end_time: float}>
     */
    private function withAnsweredEdges(MediaProcessingLog $log, array $spans, array &$audit): array
    {
        $answers = $log->processing_metadata?->raw[self::EDGE_ANSWERS_KEY] ?? [];

        if (! is_array($answers) || $answers === []) {
            return $spans;
        }

        foreach ($audit as &$entry) {
            if (! in_array($entry['reason'] ?? null, [self::AMBIGUOUS_CUE_ANCHOR, self::SONG_END_UNRESOLVED, self::SPOKEN_END_UNRESOLVED, self::SPOKEN_START_UNRESOLVED], true)) {
                continue;
            }

            $key = self::edgeAnswerKey($entry);
            $answer = array_values(array_filter($answers, static fn (mixed $answer): bool => is_array($answer) && ($answer['key'] ?? null) === $key))[0] ?? null;

            if ($answer === null) {
                continue;
            }

            $time = ($answer['decision'] ?? null) === 'cut_at' && is_numeric($answer['time'] ?? null) ? (float) $answer['time'] : (float) $entry['time'];
            $span = $spans[(int) $entry['span_index']];
            $spans[(int) $entry['span_index']] = $entry['edge'] === 'start'
                ? ['start_time' => $time, 'end_time' => $span['end_time']]
                : ['start_time' => $span['start_time'], 'end_time' => $time];
            $entry = [...$entry, 'unresolved_reason' => $entry['reason'], 'reason' => self::OPERATOR_ANSWERED_EDGE, 'proposed_time' => $entry['time'], 'time' => $time, 'answer' => $answer];
        }
        unset($entry);

        return $spans;
    }

    /**
     * Speech recovery tried and could not decode, recorded as an F11 interval on the section after
     * it and as a failed attempt on the run, goes whole into every output whose spans border it: the cut is widened after its edges are
     * placed, so no edge rule takes it back, and before the plan is validated, so held content
     * still blocks it. Within one output the widened spans merge, and the interval is cut once.
     * A song's output is not widened (operator, 2026-12-04, 1277 §3475: 19 s of untranscribable
     * talking ended "Our God is a great big God"): the item beside it still takes the interval.
     *
     * @param  list<array{start_time: float, end_time: float}>  $sectionSpans  The spans as the sections bound them
     * @param  list<array{start_time: float, end_time: float}>  $spans  The spans with their edges placed
     * @param  list<array<string, mixed>>  $audit
     * @return list<array{start_time: float, end_time: float}>
     */
    private function withUnresolvedIntervals(MediaProcessingLog $log, array $sectionSpans, array $spans, array &$audit): array
    {
        $intervals = $this->unresolvedIntervals($log);

        if ($intervals === []) {
            return $spans;
        }

        $attempts = $log->processing_metadata?->raw[UntranscribedSpeechRecovery::METADATA_KEY] ?? [];

        foreach ($sectionSpans as $index => $bounds) {
            foreach ($intervals as $interval) {
                [$from, $to] = $interval['interval'];
                $borders = ($bounds['start_time'] < $to && $bounds['end_time'] > $from)
                    || abs($bounds['start_time'] - $interval['after_start']) <= self::INTERVAL_REACH
                    || ($interval['before_end'] !== null && abs($bounds['end_time'] - $interval['before_end']) <= self::INTERVAL_REACH);

                // Only speech recovery tried and failed on: a marker no failed attempt stands
                // behind is stale, and must not undo a repair (1025 §1373).
                $failed = array_any(is_array($attempts) ? $attempts : [], static fn (mixed $attempt): bool => is_array($attempt)
                    && (int) ($attempt['cues'] ?? 0) === 0 && (float) ($attempt['start'] ?? INF) < $to && (float) ($attempt['end'] ?? -INF) > $from);

                if (! $borders || ! $failed) {
                    continue;
                }

                $recovery = array_values(array_map(
                    static fn (array $attempt): array => ['start' => (float) $attempt['start'], 'end' => (float) $attempt['end'], 'words' => (int) ($attempt['words'] ?? 0)],
                    array_filter(is_array($attempts) ? $attempts : [], static fn (mixed $attempt): bool => is_array($attempt)
                        && (float) ($attempt['start'] ?? INF) < $to && (float) ($attempt['end'] ?? -INF) > $from),
                ));
                $widened = ['start_time' => min($spans[$index]['start_time'], $from), 'end_time' => max($spans[$index]['end_time'], $to)];

                foreach (['start' => [$spans[$index]['start_time'], $widened['start_time']], 'end' => [$spans[$index]['end_time'], $widened['end_time']]] as $edge => [$was, $time]) {
                    if (abs($time - $was) >= 0.001) {
                        $audit[] = ['span_index' => $index, 'edge' => $edge, 'original_time' => $was, 'time' => $time,
                            'seconds_added' => abs($time - $was), 'seconds_moved' => $time - $was,
                            'reason' => self::UNRESOLVED_INTERVAL, 'interval' => [$from, $to], 'section_id' => $interval['section_id'],
                            'recovery' => $recovery, 'text_disagreement' => false];
                    }
                }

                $spans[$index] = $widened;
            }
        }

        usort($spans, static fn (array $a, array $b): int => $a['start_time'] <=> $b['start_time']);

        return $spans;
    }

    /**
     * The operator's start and end for this output ({@see OutputEdgeAnswers}), set by ear: applied
     * last, after the edge rules, the dead-feed rule (E18's order) and the unresolved intervals, so
     * no word-timing move takes them back. The planner's own edge is kept beside the answer.
     *
     * An answer is refused, and the planner's edge stands, where it would leave a part out, fall
     * outside the recording, or, moved outward past the planner's edge, cut into a section this
     * output does not include. Content the planner already reaches is not new: 1224's end, carried
     * into the hymn, may be set anywhere inside that stretch. A song's start may reach back into a
     * spoken section before it: "An intro to the song can also be the end of the sermon" (10-24,
     * 1149 §2219), as the musical-introduction rule crosses into a talk's tail
     * ({@see SongMusicalIntroduction::STOPS_AT}); another song or music before the service is not. The validator refuses a plan with a
     * refused answer ({@see self::refusedOperatorEdges()}), so it is changed, never silently dropped.
     *
     * @param  list<array{start_time: float, end_time: float}>  $sectionSpans
     * @param  list<array{start_time: float, end_time: float}>  $spans
     * @param  list<array<string, mixed>>  $audit
     * @return list<array{start_time: float, end_time: float}>
     */
    private function withOperatorEdges(MediaProcessingLog $log, array $sectionSpans, array $spans, array &$audit, ?OutputEdgeAnswers $answers): array
    {
        if ($answers === null || $answers->isEmpty() || $spans === []) {
            return $spans;
        }

        $others = $log->serviceSections()->whereNotIn('id', $answers->outputSectionIds)->orderBy('start_time')->orderBy('id')->get();
        $ownerIsSong = $log->serviceSections()->whereKey($answers->ownerSectionId)->value('section_type') === ServiceSectionType::Song;

        foreach ($answers->answers as $edge => $answer) {
            $index = $edge === 'start' ? array_key_first($spans) : array_key_last($spans);
            $key = $edge === 'start' ? 'start_time' : 'end_time';
            $planned = $edge === 'start' ? $spans[$index]['start_time'] : $spans[$index]['end_time'];
            $time = (float) $answer['time'];
            $record = ['section_id' => $answers->ownerSectionId, ...$answer];
            $refusal = $this->operatorEdgeRefusal($log, $spans[$index], $edge, $planned, $time, $ownerIsSong && $edge === 'start'
                ? $others->filter(static fn (ServiceSection $section): bool => in_array($section->section_type, SongMusicalIntroduction::STOPS_AT, true))
                : $others);
            $entryKey = array_key_first(array_filter($audit, static fn (array $entry): bool => $entry['span_index'] === $index
                && $entry['edge'] === $edge && ($entry['reason'] ?? null) !== self::UNRESOLVED_INTERVAL));
            if ($refusal === null && $ownerIsSong && $edge === 'end' && $entryKey !== null) {
                $refusal = $this->operatorSongEndRefusal($log, $time, $audit[$entryKey]);
            }
            $original = $entryKey === null ? (float) ($sectionSpans[$index][$key] ?? $planned) : (float) $audit[$entryKey]['original_time'];

            if ($refusal !== null) {
                $audit[] = ['span_index' => $index, 'edge' => $edge, 'original_time' => $original, 'time' => $planned,
                    'seconds_added' => 0.0, 'seconds_moved' => 0.0, 'window' => null, 'cue' => null, 'cues' => [],
                    'chosen_pause' => null, 'word_before' => null, 'word_after' => null, 'reason' => self::OPERATOR_EDGE_REFUSED,
                    'refusal' => $refusal, 'operator_edge' => $record, 'text_disagreement' => false];

                continue;
            }

            $spans[$index] = $edge === 'start' ? ['start_time' => $time, 'end_time' => $spans[$index]['end_time']]
                : ['start_time' => $spans[$index]['start_time'], 'end_time' => $time];
            $moved = ['time' => $time, 'seconds_moved' => $time - $original, 'seconds_added' => abs($time - $original),
                'planned_time' => $planned, 'reason' => self::OPERATOR_SET_EDGE, 'operator_edge' => $record];

            if ($entryKey === null) {
                $audit[] = ['span_index' => $index, 'edge' => $edge, 'original_time' => $original, 'window' => null, 'cue' => null, 'cues' => [],
                    'chosen_pause' => null, 'word_before' => null, 'word_after' => null, 'planned_reason' => null, 'text_disagreement' => false, ...$moved];
            } else {
                $audit[$entryKey] = [...$audit[$entryKey], 'planned_reason' => $audit[$entryKey]['reason'] ?? null, ...$moved];
            }
        }

        return $spans;
    }

    /** @param array<string, mixed> $entry */
    private function operatorSongEndRefusal(MediaProcessingLog $log, float $time, array $entry): ?string
    {
        $removal = $entry['voice_removal'] ?? null;
        if (! is_array($removal)) {
            return null;
        }
        $instruments = $removal['instruments'] ?? null;
        $window = is_array($instruments) && is_string($instruments['disk'] ?? null) && is_string($instruments['path'] ?? null)
            ? app(SongEndStems::class)->instrumentsWindow($log, ['disk' => $instruments['disk'], 'path' => $instruments['path']])
            : null;
        if ($window === null) {
            return 'The song end cannot be checked because the separated-audio window is missing. Restore its evidence before setting the end.';
        }
        if ($time < $window['start'] || $time > $window['end']) {
            return sprintf('The song end at %s is outside the separated-audio window (%s–%s). Choose an end inside that window so voice removal cannot leave a silent tail.',
                ServiceTimestamp::format($time), ServiceTimestamp::format($window['start']), ServiceTimestamp::format($window['end']));
        }

        return null;
    }

    /**
     * Why an operator's edge cannot be applied to its part, or null when it can.
     *
     * @param  array{start_time: float, end_time: float}  $span  The output's first part for a start, its last for an end
     * @param  Collection<int, ServiceSection>  $others  The run's sections this output does not cut
     */
    private function operatorEdgeRefusal(MediaProcessingLog $log, array $span, string $edge, float $planned, float $time, Collection $others): ?string
    {
        $at = ServiceTimestamp::format($time);

        if ($time < 0.0 || ($log->duration !== null && $time > (float) $log->duration + 0.001)) {
            return sprintf('The %s at %s is outside the recording.', $edge, $at);
        }

        if ($edge === 'start' ? $time >= $span['end_time'] - 0.001 : $time <= $span['start_time'] + 0.001) {
            return sprintf('The %s at %s would leave out the whole %s part (%s–%s).', $edge, $at, $edge === 'start' ? 'first' : 'last',
                ServiceTimestamp::format($span['start_time']), ServiceTimestamp::format($span['end_time']));
        }

        $outward = $edge === 'start' ? $time < $planned - 0.001 : $time > $planned + 0.001;

        if (! $outward) {
            return null;
        }

        [$from, $to] = [min($planned, $time), max($planned, $time)];

        foreach ($others as $section) {
            $overlap = min($to, (float) $section->end_time) - max($from, (float) $section->start_time);

            if ($overlap > self::CUE_BOUNDARY_TOLERANCE) {
                return sprintf('The %s at %s would cut %.1f s into “%s” (%s, §%d), which this output does not include. Move that section\'s bound first, or choose a time outside it.',
                    $edge, $at, $overlap, (string) $section->title, strtolower($section->section_type->label()), $section->id);
            }
        }

        return null;
    }

    /**
     * The operator's edges a plan could not apply, with the reason the planner gave
     * ({@see self::withOperatorEdges()}): the plan is not cut until each is changed or cleared.
     *
     * @param  list<array<string, mixed>>  $audit  a plan's `cue_edge_widening`
     * @return list<array{span_index: int, edge: string, refusal: string, section_id: int|null}>
     */
    public static function refusedOperatorEdges(array $audit): array
    {
        return array_values(array_map(
            static fn (array $entry): array => ['span_index' => (int) $entry['span_index'], 'edge' => (string) $entry['edge'],
                'refusal' => (string) ($entry['refusal'] ?? ''), 'section_id' => is_int($entry['operator_edge']['section_id'] ?? null) ? $entry['operator_edge']['section_id'] : null],
            array_filter($audit, static fn (array $entry): bool => ($entry['reason'] ?? null) === self::OPERATOR_EDGE_REFUSED),
        ));
    }

    /**
     * The F11 intervals the run's sections still record, with the bounds of the two sections
     * either side: the song before and the section that records it.
     *
     * @return list<array{interval: array{0: float, 1: float}, section_id: int, after_start: float, before_end: float|null}>
     */
    private function unresolvedIntervals(MediaProcessingLog $log): array
    {
        $intervals = [];
        $previous = null;

        foreach ($log->serviceSections()->orderBy('start_time')->orderBy('id')->get() as $section) {
            $before = $previous;
            $previous = $section;

            if (! in_array(ServiceStructureValidator::FLAG_UNTRANSCRIBED_SPEECH_BEFORE_SECTION, $section->metadata->reviewFlags ?? [], true)) {
                continue;
            }

            $notes = $section->metadata->raw['ai_notes'] ?? [];

            foreach (is_array($notes) ? $notes : [] as $note) {
                $interval = is_string($note) ? UntranscribedSpeechBeforeSection::interval($note) : null;

                if ($interval !== null) {
                    $intervals[] = ['interval' => $interval, 'section_id' => $section->id, 'after_start' => (float) $section->start_time,
                        'before_end' => $before !== null ? (float) $before->end_time : null];
                }
            }
        }

        return $intervals;
    }

    /**
     * Where the word pause puts an edge, before any sentence check: the cut
     * {@see SpokenEdgeSentenceCheck::prepare()} asks about. Null when the edge has no decoded
     * words or its cue anchor is ambiguous, which the check leaves alone.
     *
     * @param  list<array{start: float, end: float, text: string}>  $cues
     * @return array{time: float, window: array{start: float, end: float, cues: list<array{start: float, end: float, text: string}>}, words: list<array{start: float, end: float, word: string}>}|null
     */
    public function wordPauseEdge(MediaProcessingLog $log, array $cues, float $original, string $edge): ?array
    {
        $evidence = app(OutputEdgeWordTimings::class);
        $window = $evidence->timingWindow($cues, $original, $log->duration);

        if ($window === null) {
            return null;
        }

        try {
            $words = $evidence->read($log, $window)['words'];
        } catch (OutputEdgeTimingsMissing) {
            return null;
        }

        if ($words === []) {
            return null;
        }

        // A spoken edge: the sentence check is asked about the cut the plan makes.
        $decision = $this->placedEdge($log, $words, $window, $cues, $original, $edge, songEnds: false);

        return isset($decision['candidate_anchors']) ? null : ['time' => $decision['time'], 'window' => $window, 'words' => $words];
    }

    /**
     * The transcript between two times as timed tokens: the decoded words inside the window, and
     * outside it each cue's words spread evenly over the cue. A cue running into the window keeps
     * only the words the window's decode does not already hold.
     *
     * @param  list<array{start: float, end: float, text: string}>  $cues
     * @param  list<array{start: float, end: float, word: string}>  $words
     * @param  array{start: float, end: float}  $window
     * @return list<array{start: float, end: float, word: string}>
     */
    public static function tokens(array $cues, array $words, array $window, float $from, float $to): array
    {
        $inWindow = array_values(array_filter($words, static fn (array $word): bool => ($word['start'] + $word['end']) / 2 >= $window['start']
            && ($word['start'] + $word['end']) / 2 <= $window['end']));
        $tokens = array_map(static fn (array $word): array => ['start' => $word['start'], 'end' => $word['end'], 'word' => trim($word['word'])], $inWindow);

        foreach ($cues as $cue) {
            if ($cue['end'] <= $from || $cue['start'] >= $to || ($cue['start'] >= $window['start'] && $cue['end'] <= $window['end'])) {
                continue;
            }

            $parts = preg_split('/\s+/', trim($cue['text'])) ?: [];
            $count = count($parts);

            if ($count === 0) {
                continue;
            }

            $decoded = count(array_filter($inWindow, static fn (array $word): bool => $word['start'] < $cue['end'] && $word['end'] > $cue['start']));
            $step = ($cue['end'] - $cue['start']) / $count;
            // A cue running into the window from before keeps its opening words; one running out
            // of it keeps its closing words. A cue spanning the whole window keeps both.
            $keep = $cue['start'] < $window['start'] && $cue['end'] > $window['end']
                ? range(0, $count - 1)
                : ($cue['start'] < $window['start'] ? range(0, max(-1, $count - $decoded - 1)) : range(min($count, $decoded), $count - 1));

            foreach ($keep as $position) {
                if ($position < 0 || $position >= $count) {
                    continue;
                }

                $start = $cue['start'] + $position * $step;
                $end = $start + $step;

                if ($cue['start'] < $window['start'] && $cue['end'] > $window['end'] && $start < $window['end'] && $end > $window['start']) {
                    continue;
                }

                $tokens[] = ['start' => $start, 'end' => $end, 'word' => $parts[$position]];
            }
        }

        usort($tokens, static fn (array $a, array $b): int => $a['start'] <=> $b['start']);

        return array_values(array_filter($tokens, static fn (array $token): bool => $token['end'] > $from && $token['start'] < $to));
    }

    /**
     * The word-pause cut, moved where both banked answers agree it splits a thought between two
     * spoken items ({@see SpokenEdgeSentenceCheck}). The move takes the named words across the cut
     * whole, to the gap beside the last of them; words that are not the ones beside the cut, or a
     * gap a word is still sounding in, move nothing.
     *
     * @param  list<array{start: float, end: float, text: string}>  $cues
     * @param  list<array{start: float, end: float, word: string}>  $words
     * @param  array{start: float, end: float, cues: list<array{start: float, end: float, text: string}>}  $window
     * @param  array<string, mixed>  $decision
     * @return array{0: array<string, mixed>, 1: array<string, mixed>|null}
     */
    private function sentenceChecked(MediaProcessingLog $log, array $cues, array $words, array $window, float $original, string $edge, array $decision, bool $deadFeedOpening = false): array
    {
        $check = app(SpokenEdgeSentenceCheck::class);

        if (! $check->canCheck($log, $original, $edge, $deadFeedOpening)) {
            return [$decision, null];
        }

        $evidence = app(OutputEdgeWordTimings::class);
        $sentenceWindow = $evidence->window($cues, $original, $log->duration, $log);
        $answer = null;
        $source = 'timing';
        if ($sentenceWindow !== null && isset($sentenceWindow['window_rule'])) {
            try {
                $sentenceWords = $evidence->read($log, $sentenceWindow)['words'];
                $answer = $check->read($log, $check->identityFor($log, $cues, $sentenceWords, $sentenceWindow, $original, $edge, $decision['time'], $deadFeedOpening));
                $source = 'wide';
            } catch (OutputEdgeTimingsMissing) {
                // An exact legacy question can still be answered from its original evidence.
            }
        }
        if ($answer === null) {
            // This is the original question and cut, not an answer rebound to the wider text.
            $answer = $check->read($log, $check->identityFor($log, $cues, $words, $window, $original, $edge, $decision['time'], $deadFeedOpening));
            $source = 'timing';
        }

        if ($answer === null) {
            return [$decision, ['asked' => false]];
        }

        $audit = ['asked' => true, ...$answer, 'moved' => false, 'evidence_source' => $source];

        if (! $answer['agreed'] || ! in_array($answer['decision'], ['extend', 'shrink'], true)) {
            return [$decision, $audit];
        }

        $normalize = static fn (string $text): string => trim((string) preg_replace('/[^a-z0-9]+/', ' ', strtolower($text)));
        $moving = $normalize((string) $answer['words_to_move']);
        $cut = $decision['time'];
        $tokens = self::tokens($cues, $words, $window, $cut - 40.0, $cut + 40.0);
        $before = array_values(array_filter($tokens, static fn (array $token): bool => ($token['start'] + $token['end']) / 2 < $cut));
        $after = array_values(array_filter($tokens, static fn (array $token): bool => ($token['start'] + $token['end']) / 2 >= $cut));
        // Which side the words cross from: the output's own side when it drops them, the other
        // when it takes them in.
        $fromBefore = ($edge === 'start') === ($answer['decision'] === 'extend');
        $side = $fromBefore ? $before : $after;
        $count = 0;

        // The run beside the cut whose words, read in order, are the words named: grown one word
        // at a time, since a transcript word and an answer word need not split alike ("let's").
        for ($length = 1; $moving !== '' && $length <= count($side); $length++) {
            $run = $fromBefore ? array_slice($side, -$length) : array_slice($side, 0, $length);
            $text = $normalize(implode(' ', array_column($run, 'word')));

            if ($text === $moving) {
                $count = $length;

                break;
            }

            if (strlen($text) > strlen($moving)) {
                break;
            }
        }

        if ($count === 0) {
            return [$decision, $audit];
        }

        $run = $fromBefore ? array_slice($side, -$count) : array_slice($side, 0, $count);

        $previous = $fromBefore ? ($before[count($before) - $count - 1] ?? null) : $run[$count - 1];
        $next = $fromBefore ? $run[0] : ($after[$count] ?? null);

        if ($previous === null || $next === null || $previous['end'] > $next['start'] + 0.001) {
            return [$decision, $audit];
        }

        $time = ($previous['end'] + $next['start']) / 2;

        return [['time' => $time, 'chosen_pause' => ['start' => $previous['end'], 'end' => $next['start']],
            'word_before' => $previous, 'word_after' => $next], [...$audit, 'moved' => true, 'word_pause_time' => $cut]];
    }

    /**
     * A recording that joins its first sentence partway through keeps it (operator, 10-22: 1269's words lost). Detection
     * starts such an item with the recording, and the pause rule can move it into the sentence: 932's decode closed one at
     * "Lord." where the transcript has "the Lord, and Satan also came with them". With no quiet at the new start, and no
     * stop in the transcript after the word before it, the start goes back to the recording's opening.
     *
     * @param  list<array{start: float, end: float, text: string}>  $cues
     * @param  list<array{start_time: float, end_time: float}>  $sectionSpans
     * @param  list<array{start_time: float, end_time: float}>  $spans
     * @param  list<array<string, mixed>>  $audit
     * @return list<array{start_time: float, end_time: float}>
     */
    private function keepingTheSentenceTheRecordingJoins(MediaProcessingLog $log, array $cues, array $sectionSpans, array $spans, array &$audit): array
    {
        if (! isset($spans[0], $sectionSpans[0])) {
            return $spans;
        }
        $original = (float) $sectionSpans[0]['start_time'];
        $time = (float) $spans[0]['start_time'];
        $entry = array_find(array_reverse($audit), static fn (array $entry): bool => $entry['edge'] === 'start' && $entry['span_index'] === 0);
        $before = $entry['word_before'] ?? null;
        if ($original > self::RECORDING_OPENING || $time <= $original || $entry === null || $entry['reason'] !== 'word_pause' || $before === null) {
            return $spans;
        }
        $text = implode(' ', array_column(array_filter($cues, static fn (array $cue): bool => $cue['start'] < $time + 1.0 && $cue['end'] > $time - 1.0), 'text'));
        $word = $this->normalize((string) $before['word']);
        // A word the transcript does not have there tells nothing about its sentence (1206).
        if ($word === '' || preg_match('/\b'.preg_quote($word, '/').'\b(?![\'"’”)]*[.!?…])/iu', $text) !== 1 || preg_match('/\b'.preg_quote($word, '/').'[\'"’”)]*[.!?…]/iu', $text) === 1) {
            return $spans;
        }
        $levels = $this->levels($log);
        if ($levels === null || $this->firstQuiet($levels, $time - self::DROPPED_WORD_QUIET, $time + self::LAST_WORD_REACH, self::DROPPED_WORD_QUIET) !== null) {
            return $spans;
        }
        $audit[] = [...$entry, 'time' => $original, 'seconds_added' => 0.0, 'seconds_moved' => 0.0, 'chosen_pause' => null, 'word_before' => null, 'word_after' => null,
            'reason' => self::RECORDING_JOINS_SENTENCE, 'placed_before' => $time];
        $spans[0] = ['start_time' => $original, 'end_time' => $spans[0]['end_time']];

        return $spans;
    }

    /**
     * J2 (audio-only plan §14.5b, causes C2 and C3): a spoken start begins at the first word of a
     * sentence, found from the words. The start the word-pause rule placed can sit mid-sentence
     * (a cue that opens mid-sentence, a late section boundary), or in a transcript gap that nothing
     * placed. Each is judged against the lead-in decode
     * ({@see OutputEdgeWordTimings::leadInWindow()}) and moved back into the removed section's tail to
     * the sentence it opens in, never before the previous part's end and never over music. With no
     * sentence to move to, it asks. A lead-in nobody decoded changes nothing: the edge step decodes
     * it before the plan is read.
     *
     * @param  list<array{start: float, end: float, text: string}>  $cues
     * @param  list<array{start_time: float, end_time: float}>  $sectionSpans
     * @param  list<array{start_time: float, end_time: float}>  $spans
     * @param  list<array<string, mixed>>  $audit
     * @return list<array{start_time: float, end_time: float}>
     */
    private function withSentenceStarts(MediaProcessingLog $log, array $cues, array $sectionSpans, array $spans, array &$audit): array
    {
        $evidence = app(OutputEdgeWordTimings::class);
        $timeline = null;
        $timelineRead = false;

        foreach (array_keys($spans) as $index) {
            $original = (float) $sectionSpans[$index]['start_time'];
            $neighbour = $sectionSpans[$index - 1]['end_time'] ?? null;
            if ($neighbour !== null && abs($neighbour - $original) < 0.001) {
                continue;
            }
            $window = $evidence->leadInWindow($cues, $original, $log->duration);
            $time = (float) $spans[$index]['start_time'];
            try {
                $payload = $evidence->read($log, $window);
            } catch (OutputEdgeTimingsMissing) {
                continue;
            }
            $words = self::withoutSmear($payload['words'], $payload['tokens'] ?? $payload['words']);
            $offWindowStart = $this->offWindowStart($log, $audit, $index, $words, $time, $original);
            if ($offWindowStart !== null && $offWindowStart['time'] < $spans[$index]['end_time']) {
                $audit[] = $offWindowStart;
                $time = $offWindowStart['time'];
                $spans[$index]['start_time'] = $time;
            }
            $floor = max($window['start'], (float) ($spans[$index - 1]['end_time'] ?? 0.0));
            // A start is not carried back into the sound of the song before it.
            $floor = max($floor, $this->songCutBefore($log, $cues, $original)['time'] ?? 0.0);
            $result = self::sentenceStartFor($words, $time, $floor, self::transcriptSentenceEndsAt($cues, $time));
            // Detection put the start between two sentences, and the pause rule pulled it back inside the first (1137's
            // "…as soon as | possible. Well, do have your Bibles open"): it goes back where detection put it. A sentence that opens
            // after a long pause is the item's own (1259's "It's great going on holiday, isn't it?").
            if ($result['kind'] !== 'kept' && $time < $original - self::SENTENCE_START_SLACK && self::transcriptSentenceGapAt($cues, $original)
                && ! ($result['kind'] === 'moved' && self::opensAfterALongPause($cues, $result['time']))) {
                $between = self::sentenceStartFor($words, $original, $floor, self::transcriptSentenceEndsAt($cues, $original));
                $result = $between['kind'] === 'kept' ? self::sentenceStartResult('moved', $original, $between['word_before'], $between['word_after'], 'detected_gap') : $result;
            }
            // A decode that heard no speech never carries a start back or asks about it (1164, 12-10).
            if ($result['kind'] !== 'kept' && ! self::leadInHeardSpeech($payload['words'])) {
                continue;
            }
            // A decode without punctuation shows no sentence start; the transcript's punctuation then says whether the
            // start already sits between sentences (1268, 1229, 1060; 12-01).
            if ($result['kind'] !== 'kept' && ! array_any($words, static fn (array $word): bool => self::closesSentence($word['word']))
                && self::transcriptSentenceGapAt($cues, $time)) {
                // Kept where it is, but still waiting out the quiet after a closing Amen (F4, 18424 §335949).
                $before = array_find(array_reverse($words), static fn (array $word): bool => $word['end'] <= $time + self::SENTENCE_START_SLACK);
                $after = array_find($words, static fn (array $word): bool => $word['start'] >= $time - self::SENTENCE_START_SLACK);
                // The quiet is measured from the Amen, not from a start already inside it.
                $waited = $this->afterTheAmenQuiet($log, self::sentenceStartResult('moved', min($time, $before['start'] ?? $time), $before, $after, 'transcript_gap'), $original);
                if ($waited['time'] <= $time + 0.001) {
                    continue;
                }
                $result = $waited;
            }
            // A start already past a prayer's bare "amen" still waits out the quiet after it, as one moved there does.
            if ($result['kind'] === 'kept' && $result['word_before'] !== null && ! self::closesSentence($result['word_before']['word']) && self::closesSentenceOrPrayer($result['word_before']['word'])) {
                $waited = $this->afterTheAmenQuiet($log, [...$result, 'time' => min($time, $result['word_before']['start'])], $original);
                $result = $waited['time'] > $time + 0.001 ? [...$waited, 'kind' => 'moved'] : $result;
            }
            if ($result['kind'] === 'kept') {
                if ($result['word_after'] === null || ! self::stackedAfter($words, (float) $result['word_after']['start'])) {
                    $result = $this->onFirstHeardWord($log, $result, $time);
                }
                if ($result['kind'] === 'kept') {
                    continue;
                }
            }
            if ($result['kind'] === 'moved') {
                if (! $timelineRead) {
                    [$timeline, $timelineRead] = [$this->timeline($log), true];
                }
                if ($timeline !== null && $timeline->musicShare($result['time'], $time) >= self::SENTENCE_START_MUSIC) {
                    $result = ['kind' => 'unresolved', 'time' => $time, 'word_before' => $result['word_before'], 'word_after' => $result['word_after'], 'into_music' => true];
                }
            }
            if ($result['kind'] === 'moved') {
                $result = $this->afterTheAmenQuiet($log, $this->offTheWordBefore($log, $result), $original);
            }
            $moved = in_array($result['kind'], ['moved', 'first_word'], true);
            $placed = $moved ? $result['time'] : $time;
            if ($placed >= $spans[$index]['end_time']) {
                continue;
            }
            $audit[] = ['span_index' => $index, 'edge' => 'start', 'original_time' => $original, 'time' => $placed,
                'seconds_added' => abs($placed - $original), 'seconds_moved' => $placed - $original,
                'reason' => match ($result['kind']) {
                    'first_word' => self::SPOKEN_START_FIRST_WORD,
                    'moved' => self::SPOKEN_START_SENTENCE,
                    default => self::SPOKEN_START_UNRESOLVED,
                },
                'placed_before' => $time, 'window' => $window, 'cue' => null, 'cues' => [],
                'chosen_pause' => $result['word_before'] === null ? null : ['start' => $result['word_before']['end'], 'end' => $result['word_after']['start'] ?? $placed],
                'word_before' => $result['word_before'], 'word_after' => $result['word_after'],
                'sentence_start' => $result['rule'] ?? null, 'into_music' => $result['into_music'] ?? false, 'text_disagreement' => false];
            if ($moved) {
                $spans[$index]['start_time'] = $placed;
            }
        }

        return $spans;
    }

    /**
     * A start placed on the first word its window's decode heard, a second before the detected start. The decoder times
     * that word at the window's start wherever it was said, so the start opened on the end of a song (951, 1322), or on
     * "-men" (1346). Where sound is up there and the lead-in, which hears past it, has no word before the detected start,
     * the start goes to the quiet nearest the detected start. Over a quiet second nothing is heard and it stays.
     *
     * @param  list<array<string, mixed>>  $audit
     * @param  list<array{start: float, end: float, word: string}>  $words  The lead-in's words
     * @return array<string, mixed>|null
     */
    private function offWindowStart(MediaProcessingLog $log, array $audit, int $index, array $words, float $time, float $original): ?array
    {
        $entry = array_find(array_reverse($audit), static fn (array $entry): bool => $entry['edge'] === 'start' && $entry['span_index'] === $index);
        if ($entry === null || $entry['reason'] !== 'word_pause' || $entry['word_before'] !== null || $entry['word_after'] === null
            || abs((float) $entry['word_after']['start'] - $time) > 0.001 || $time >= $original - self::FIRST_WORD_QUIET_REACH
            || (float) $entry['word_after']['start'] - (float) $entry['window']['start'] > self::WINDOW_FIRST_WORD
            || array_any($words, static fn (array $word): bool => $word['start'] >= $time - self::SENTENCE_START_SLACK && $word['start'] < $original - self::FIRST_WORD_QUIET_REACH)) {
            return null;
        }
        $levels = $this->levels($log);
        if ($levels === null || $this->quietThroughout($levels, $time, $original - self::FIRST_WORD_QUIET_REACH)) {
            return null;
        }
        $first = array_find($words, static fn (array $word): bool => $word['start'] >= $original - self::FIRST_WORD_QUIET_REACH);
        $until = min($original + self::FIRST_WORD_QUIET_REACH, max($original, $first['start'] ?? $original));
        $placed = $this->quietestBetween($levels, $original - self::FIRST_WORD_QUIET_REACH, $until) ?? $original;

        return [...$entry, 'time' => $placed, 'seconds_added' => abs($placed - $original), 'seconds_moved' => $placed - $original,
            'reason' => self::SPOKEN_START_OFF_WINDOW_START, 'placed_before' => $time];
    }

    /**
     * A start moved to a sentence is never left inside the word before it while that word sounds: a word drawn out past
     * {@see self::LONGEST_SPOKEN_WORD} is judged by its start, and 1379's talk opened on the end of "Jesus." and 1336's
     * reading inside "Amen.". It waits for the word's first quiet, or else for the quietest
     * point between the two words.
     *
     * @param  array{kind: 'kept'|'moved'|'unresolved', time: float, word_before: array<string, mixed>|null, word_after: array<string, mixed>|null, rule?: string}  $result
     * @return array{kind: 'kept'|'moved'|'unresolved', time: float, word_before: array<string, mixed>|null, word_after: array<string, mixed>|null, rule?: string}
     */
    private function offTheWordBefore(MediaProcessingLog $log, array $result): array
    {
        [$before, $after] = [$result['word_before'], $result['word_after']];
        if ($before === null || $after === null || $result['time'] <= $before['start'] || $result['time'] >= $before['end']) {
            return $result;
        }
        $levels = $this->levels($log);
        // The start can fall between two of the word's syllables (1379's "Jesus.", 1336's "Amen."), so sound anywhere before its end counts.
        $sounding = $levels === null ? null : array_find($this->samplesBetween($levels, $result['time'] - self::CUE_BOUNDARY_TOLERANCE, $before['end']),
            static fn (array $sample): bool => $sample['rms'] >= $levels['threshold']);
        if ($levels === null || $sounding === null) {
            return $result;
        }
        // A drawn-out next word was said at its end, so the pause runs on into it.
        $until = $after['end'] - $after['start'] > self::LONGEST_SPOKEN_WORD ? $after['end'] - self::SMEARED_WORD_SECONDS : $after['start'];
        $quiet = $this->firstQuiet($levels, $sounding['time'], min($until, $before['end'] + self::DROPPED_WORD_REACH), self::DROPPED_WORD_QUIET);
        if ($quiet !== null) {
            return [...$result, 'time' => max($result['time'], $quiet['start'])];
        }
        // Between the words, short of the next one's onset; with none between them, anywhere in the word still sounding.
        $latest = $until - self::CUE_BOUNDARY_TOLERANCE;
        $between = $this->quietestBetween($levels, $before['end'] < $latest ? $before['end'] : $result['time'], $latest);

        return [...$result, 'time' => $between ?? min($before['end'], $after['start'])];
    }

    /**
     * Recover a whole cue next to the detected start, a reference spoken after dead feed, or the
     * opening clause of an invitation whose comma the lead-in decode turned into a sentence stop.
     * These need the cue, the timing decode and sound to agree on what was dropped.
     *
     * @param  list<array{start: float, end: float, text: string}>  $cues
     * @param  list<array{start_time: float, end_time: float}>  $spans
     * @param  list<array<string, mixed>>  $audit
     * @return list<array{start_time: float, end_time: float}>
     */
    private function withAudibleCueOpenings(MediaProcessingLog $log, OutputEdgeWordTimings $evidence, array $cues, array $spans, array &$audit): array
    {
        $lastStart = [];
        foreach ($audit as $entry) {
            if ($entry['edge'] === 'start') {
                $lastStart[$entry['span_index']] = $entry;
            }
        }
        foreach ($audit as $entry) {
            if ($entry['edge'] !== 'start' || $entry['reason'] !== 'word_pause' || count($entry['cues']) !== 1) {
                continue;
            }
            $index = (int) $entry['span_index'];
            $span = $spans[$index];
            $cue = $entry['cues'][0];
            $original = (float) $entry['original_time'];
            // A start that waited for a dropped word to stop sounding skipped no more of the cue by waiting (1005's "Please be seated.").
            $cut = min((float) $span['start_time'], (float) ($entry['waited_from'] ?? INF));
            if ($cue['start'] > $original || $cue['end'] < $original || $cut <= $cue['start'] + self::FIRST_WORD_LEAD) {
                continue;
            }
            if ($original > 0.0 && $cut < $cue['end'] - self::CUE_BOUNDARY_TOLERANCE
                && ($lastStart[$index]['sentence_start'] ?? null) !== 'sentence_stop') {
                continue;
            }
            $window = $evidence->timingWindow($cues, $original, $log->duration);
            if ($window === null) {
                continue;
            }
            $floor = max((float) $cue['start'], (float) ($spans[$index - 1]['end_time'] ?? 0.0), $this->songCutBefore($log, $cues, $original)['time'] ?? 0.0);
            $words = $evidence->read($log, $window)['spoken_words'];
            $start = $this->audibleCueOpening($log, $cue, $words, $original, $cut, $floor, $lastStart[$index]);
            if ($start === null || $start >= $cut - self::CUE_BOUNDARY_TOLERANCE) {
                continue;
            }
            $spans[$index] = [...$span, 'start_time' => $start];
            $audit[] = [...$entry, 'placed_before' => $cut, 'time' => $start, 'seconds_added' => abs($start - $original),
                'seconds_moved' => $start - $original, 'reason' => 'spoken_start_audible_cue'];
        }

        return $spans;
    }

    /**
     * @param  array{start: float, end: float, text: string}  $cue
     * @param  list<array{start: float, end: float, word: string}>  $words
     * @param  array<string, mixed>  $lastStart
     */
    private function audibleCueOpening(MediaProcessingLog $log, array $cue, array $words, float $original, float $cut, float $floor, array $lastStart): ?float
    {
        $text = $this->normalize($cue['text']);
        $tokens = explode(' ', $text);
        if ($floor === 0.0 && $original === 0.0 && preg_match(self::BARE_REFERENCE, $text) === 1
            && $this->sayingOf($words, array_slice($tokens, 0, 2), 1, last: false) !== null) {
            $levels = $this->levels($log);

            return $levels === null ? null : $this->firstSoundAfterDeadFeed($levels, $floor, $cut);
        }
        if ($this->opensTheRecordingMidSpeech($log, $cue, $original)) {
            return null;
        }
        $wholeCue = count($tokens) >= self::ANCHOR_RUN && $cut >= $cue['end'] - self::CUE_BOUNDARY_TOLERANCE
            && $original - $cue['start'] <= self::FIRST_WORD_LEAD;
        $before = trim((string) ($lastStart['word_before']['word'] ?? ''));
        $after = $this->normalize((string) ($lastStart['word_after']['word'] ?? ''));
        $falseStop = ($lastStart['sentence_start'] ?? null) === 'sentence_stop' && $this->endsSentence($before)
            && $after !== '' && preg_match(self::OPENING_INVITATION, $cue['text']) === 1
            && preg_match('/\b'.preg_quote($this->normalize($before), '/').',\s+'.preg_quote($after, '/').'\b/iu', $cue['text']) === 1;
        if (! $wholeCue && ! $falseStop) {
            return null;
        }
        $opening = $this->sayingOf($words, $wholeCue ? $tokens : array_slice($tokens, 0, self::ANCHOR_RUN), 1, last: false);
        if ($opening === null || abs($opening['start'] - $cue['start']) > self::ANCHOR_REACH || $floor >= $cut) {
            return null;
        }
        $ceiling = min($cut, $cue['end']);
        $levels = $this->levels($log);
        if ($floor >= $ceiling || $levels === null || $this->samplesBetween($levels, $floor, $ceiling) === []) {
            return null;
        }

        $start = $this->boundSmearedStartBySound($log, $levels, $floor, $ceiling);

        return $start < $ceiling ? $start : null;
    }

    /**
     * A recording that opens on sound opens part-way through whatever was being said, so its first
     * cue is a fragment ("to Hosea and chapter 3.", "on page 567."), not an opening a cut skipped:
     * six readings were heard better at their first whole sentence (operator, 2026-12-04). Silence
     * shorter than dead feed before it does not change that (1094 opens on 0.96 s of it). One that
     * opens on dead feed is left to the reference rule above (1206, ruled at 3.22 s).
     *
     * @param  array{start: float, end: float, text: string}  $cue
     */
    private function opensTheRecordingMidSpeech(MediaProcessingLog $log, array $cue, float $original): bool
    {
        if ($original > 0.0 || $cue['start'] > 0.0) {
            return false;
        }
        $levels = $this->levels($log);
        if ($levels === null) {
            return false;
        }
        $heard = $this->heardRuns($this->samplesBetween($levels, 0.0, (float) $cue['end']), $levels['threshold']);

        return $heard !== [] && $heard[0]['start'] < self::DEAD_FEED_SECONDS;
    }

    /**
     * F4 by sound: a start moved back beside an Amen waits for the sound to resume where a long quiet
     * follows it. The decoder can time the next item's first words in that quiet, hard against the Amen,
     * so a start placed by words opened on the prayer's end (1362, 1366 and 18424, heard 11-26). Only an
     * Amen earns this: after any other sentence the quiet may be a pause within the speaker's opening.
     *
     * @param  array{kind: 'kept'|'moved'|'unresolved', time: float, word_before: array<string, mixed>|null, word_after: array<string, mixed>|null, rule?: string}  $result
     * @return array{kind: 'kept'|'moved'|'unresolved', time: float, word_before: array<string, mixed>|null, word_after: array<string, mixed>|null, rule?: string}
     */
    private function afterTheAmenQuiet(MediaProcessingLog $log, array $result, float $detectedStart): array
    {
        $amen = array_find([$result['word_before'], $result['word_after']],
            static fn (?array $word): bool => $word !== null && TranscriptCueEvidence::tokens($word['word']) === ['amen']);
        $levels = $amen === null ? null : $this->levels($log);
        if ($levels === null) {
            return $result;
        }

        $quietFrom = null;
        foreach ($this->samplesBetween($levels, $result['time'], $detectedStart + self::SENTENCE_START_LONG_PAUSE) as $sample) {
            if (! is_finite($sample['rms']) || $sample['rms'] < $levels['threshold']) {
                $quietFrom ??= $sample['time'];

                continue;
            }
            $follows = $quietFrom !== null && $quietFrom <= $amen['end'] + self::AMEN_QUIET_REACH && $quietFrom < $detectedStart;
            if ($follows && $sample['time'] > $amen['end'] && $sample['time'] - $quietFrom >= self::AMEN_QUIET_SECONDS) {
                $placed = $sample['time'] - self::FIRST_WORD_LEAD;

                return $placed > $result['time'] ? [...$result, 'time' => $placed, 'rule' => 'after_amen_quiet'] : $result;
            }
            $quietFrom = null;
        }

        return $result;
    }

    /**
     * The words with the decoder's smear taken out (J3). The decoder spreads a word back over the silence
     * before it: 4a35cf41's "Maybe" over 5 s, the 17 s "do" of 68c88f92's "Do you have your Bibles". Such a word
     * opens a run of speech (the first word, one after a pause of {@see self::OBSERVED_PAUSE}, or one after another
     * smeared word) and is decoded over more than {@see self::LONGEST_SPOKEN_WORD}, or is decoded over more than
     * {@see self::SMEARED_ANYWHERE} wherever it falls. It was said at the end of that stretch, as
     * {@see self::smearedOpening()} reads it after a song: it is put {@see self::SMEARED_WORD_SECONDS} before the
     * word after it said at speaking pace, and a run of them one such step each. A slow word inside a run
     * ("recently," at 1.1 s) is left alone, and so is a smeared word with no word at speaking pace after it.
     * A word's own length is its letters' (a stop's token stretches the word before it over the silence after).
     *
     * @param  list<array{start: float, end: float, word: string}>  $words  Lexical, in time order
     * @param  list<array{start: float, end: float, word: string}>  $tokens  The decoder's own tokens
     * @return list<array{start: float, end: float, word: string, smeared: bool}>
     */
    public static function withoutSmear(array $words, array $tokens): array
    {
        $lettered = array_values(array_filter($tokens, static fn (array $token): bool => preg_match('/[\p{L}\p{N}]/u', $token['word']) === 1));
        $smeared = [];
        $opening = true;

        foreach ($words as $index => $word) {
            $lettersEnd = $word['start'];
            foreach ($lettered as $token) {
                if ($token['start'] >= $word['start'] - 0.001 && $token['end'] <= $word['end'] + 0.001) {
                    $lettersEnd = max($lettersEnd, $token['end']);
                }
            }
            $length = $lettersEnd - $word['start'];
            $opening = $opening || ($index > 0 && ! ($smeared[$index - 1] ?? false) && $word['start'] - $words[$index - 1]['end'] >= self::OBSERVED_PAUSE);
            $smeared[$index] = ($opening && $length > self::LONGEST_SPOKEN_WORD) || $length > self::SMEARED_ANYWHERE;
            $opening = $smeared[$index];
        }

        $retimed = [];
        $anchor = null;
        $distance = 0;

        for ($index = count($words) - 1; $index >= 0; $index--) {
            $word = $words[$index];
            $retimed[$index] = ['start' => $word['start'], 'end' => $word['end'], 'word' => $word['word'], 'smeared' => false];
            if (! $smeared[$index]) {
                [$anchor, $distance] = [$word['start'], 0];

                continue;
            }
            if ($anchor === null) {
                continue;
            }
            $distance++;
            $start = max($word['start'], $anchor - self::SMEARED_WORD_SECONDS * $distance);
            $retimed[$index] = ['start' => $start, 'end' => $start + self::SMEARED_WORD_SECONDS, 'word' => $word['word'], 'smeared' => true];
        }
        ksort($retimed);

        return array_values($retimed);
    }

    /**
     * J3 moves a spoken start towards the first word when the levels show a quiet lead-in.
     * A smeared decode can time several opening words over silence (960), so a strong frame in
     * a speech window limits how far the start moves. The classifier distinguishes speech
     * from a song's outro or background noise (948 and 1091).
     *
     * @param  array{kind: 'kept'|'moved'|'unresolved', time: float, word_before: array<string, mixed>|null, word_after: array<string, mixed>|null, rule?: string}  $result
     * @return array{kind: 'kept'|'moved'|'unresolved'|'first_word', time: float, word_before: array<string, mixed>|null, word_after: array<string, mixed>|null, rule?: string}
     */
    private function onFirstHeardWord(MediaProcessingLog $log, array $result, float $time): array
    {
        $after = $result['word_after'];
        if ($after === null || $after['start'] - $time <= self::FIRST_WORD_LEAD) {
            return $result;
        }
        $smeared = ($after['smeared'] ?? false) === true;
        $lead = $smeared ? self::SMEARED_WORD_SECONDS : self::FIRST_WORD_LEAD;
        $placed = $after['start'] - $lead;
        if ($placed <= $time) {
            return $result;
        }
        $levels = $this->levels($log);
        if ($levels === null || (! $smeared && ! $this->quietThroughout($levels, $time, $placed))) {
            return $result;
        }

        $bounded = $smeared ? $this->boundSmearedStartBySound($log, $levels, $time, $placed) : $placed;
        if ($bounded <= $time) {
            return $result;
        }

        $rule = $smeared ? 'smeared_word' : 'quiet_lead_in';

        return [...$result, 'kind' => 'first_word', 'time' => $bounded, 'rule' => $bounded < $placed ? 'smeared_word_sound' : $rule];
    }

    /** @param array{samples: list<array{time: float, rms: float}>, threshold: float} $levels */
    private function boundSmearedStartBySound(MediaProcessingLog $log, array $levels, float $from, float $to): float
    {
        $samples = $this->samplesBetween($levels, $from, $to);
        if ($samples === []) {
            return $from;
        }

        $timeline = $this->timeline($log);
        foreach ($samples as $sample) {
            if ($sample['rms'] < $levels['threshold'] + self::ONSET_HEARD_ABOVE) {
                continue;
            }
            if ($timeline === null || ($window = $timeline->windowAt($sample['time'])) === null
                || $timeline->windows[$window]['speech'] >= AudioTimeline::SPEECH_CUTOFF) {
                return max($from, $sample['time'] - self::SMEARED_START_SOUND_LEAD);
            }
        }

        return $to;
    }

    /**
     * Whether a lead-in decode heard speech: at least one word at speaking pace ({@see self::LONGEST_SPOKEN_WORD}). 1164's
     * lead-in over "…shows that it is just… Justice consists" decoded only "Thank" (5.4 s) and "you" (7.4 s), the
     * decoder's usual invention over quiet. Read as words, the silence before "Thank" carried the start back inside the
     * sentence the sound resumed in after a dropout (operator 12-10, against the 1101 ruling). Such a decode is no
     * evidence of where a sentence begins, so it neither carries the start back nor asks about it; moving a kept start on to its first heard word still uses it.
     * The decode is not checked against the transcript's words: a line can be the one that is wrong (1308's "God is
     * prayer to the Lord." for "Colossians chapter 4").
     *
     * @param  list<array{start: float, end: float, word: string}>  $words
     */
    public static function leadInHeardSpeech(array $words): bool
    {
        return array_any($words, static fn (array $word): bool => preg_match('/[\p{L}\p{N}]/u', $word['word']) === 1
            && $word['end'] - $word['start'] <= self::LONGEST_SPOKEN_WORD);
    }

    /**
     * Whether a start is at a sentence's first word, and where the sentence it is in begins when not.
     * The start is kept where the word before it closes a sentence and no word straddles it. Otherwise
     * the nearest earlier word after sentence-final punctuation is taken, within reach and not before
     * the floor; failing that, the nearest after a pause of about half a second. A pause alone is not
     * enough for a start the rule is judging ("was | right."), so only a stop keeps one. A start inside a sentence's
     * last word moves on to the next sentence's first word, where `sentenceEndsHere` says the transcript agrees
     * ({@see self::transcriptSentenceEndsAt()}).
     *
     * @param  list<array{start: float, end: float, word: string}>  $words  Lexical words, punctuation joined
     * @return array{kind: 'kept'|'moved'|'unresolved', time: float, word_before: array{start: float, end: float, word: string}|null, word_after: array{start: float, end: float, word: string, smeared?: bool}|null, rule?: string}
     */
    public static function sentenceStartFor(array $words, float $time, float $floor, bool $sentenceEndsHere = true): array
    {
        usort($words, static fn (array $a, array $b): int => $a['start'] <=> $b['start']);
        $count = count($words);
        $next = $count;
        foreach ($words as $position => $word) {
            if ($word['end'] > $time + self::SENTENCE_START_SLACK) {
                $next = $position;

                break;
            }
        }
        $inside = $next < $count && $words[$next]['start'] < $time - self::SENTENCE_START_SLACK;
        // Inside a sentence's last word, whose stop the decode stretches over the silence after it: the start
        // belongs to the sentence after it (939's "…look forward to. | We're going to turn", 12-01).
        if ($sentenceEndsHere && $inside && self::closesSentenceOrPrayer($words[$next]['word']) && isset($words[$next + 1])) {
            $placed = self::inThePauseBefore($words[$next], $words[$next + 1], $floor);
            if ($placed > $time) {
                return self::sentenceStartResult('moved', $placed, $words[$next], $words[$next + 1], 'after_stop');
            }
        }
        $previous = $words[$next - 1] ?? null;
        if (! $inside && ($previous === null || self::closesSentenceOrPrayer($previous['word'])
            || ($words[$next]['start'] ?? $time) - $previous['end'] >= self::SENTENCE_START_LONG_PAUSE)) {
            return self::sentenceStartResult('kept', $time, $previous, $words[$next] ?? null);
        }

        $pause = null;
        for ($position = $inside ? $next : $next - 1; $position >= 0 && $words[$position]['start'] >= $floor - 0.001; $position--) {
            $before = $words[$position - 1] ?? null;
            if ($before === null) {
                // Nothing decoded between the floor and the first word: that silence is the pause.
                if ($pause === null && $words[$position]['start'] - $floor >= self::SENTENCE_START_PAUSE) {
                    return self::sentenceStartResult('moved', self::inThePauseBefore(null, $words[$position], $floor), null, $words[$position], 'pause');
                }

                break;
            }
            if (self::closesSentenceOrPrayer($before['word'])) {
                return self::sentenceStartResult('moved', self::inThePauseBefore($before, $words[$position], $floor), $before, $words[$position], 'sentence_stop');
            }
            if ($pause === null && $words[$position]['start'] - $before['end'] >= self::SENTENCE_START_PAUSE) {
                $pause = $position;
            }
        }
        if ($pause !== null) {
            return self::sentenceStartResult('moved', self::inThePauseBefore($words[$pause - 1], $words[$pause], $floor), $words[$pause - 1], $words[$pause], 'pause');
        }

        return self::sentenceStartResult('unresolved', $time, $previous, $words[$next] ?? null);
    }

    /**
     * @param  'kept'|'moved'|'unresolved'  $kind
     * @param  array{start: float, end: float, word: string}|null  $before
     * @param  array{start: float, end: float, word: string, smeared?: bool}|null  $after
     * @return array{kind: 'kept'|'moved'|'unresolved', time: float, word_before: array{start: float, end: float, word: string}|null, word_after: array{start: float, end: float, word: string, smeared?: bool}|null, rule?: string}
     */
    private static function sentenceStartResult(string $kind, float $time, ?array $before, ?array $after, ?string $rule = null): array
    {
        $result = ['kind' => $kind, 'time' => $time,
            'word_before' => $before === null ? null : ['start' => $before['start'], 'end' => $before['end'], 'word' => $before['word']],
            'word_after' => match (true) {
                $after === null => null,
                ($after['smeared'] ?? false) === true => ['start' => $after['start'], 'end' => $after['end'], 'word' => $after['word'], 'smeared' => true],
                default => ['start' => $after['start'], 'end' => $after['end'], 'word' => $after['word']],
            }];

        return $rule === null ? $result : [...$result, 'rule' => $rule];
    }

    /**
     * Whether a start sits between two of the transcript's lines where the first closes a sentence and the second opens
     * one: in the gap between them, or at either edge of it. A start inside a line, or after a line that closes no
     * sentence, is not (1036's "we're going to have Mark's reading now").
     *
     * @param  list<array{start: float, end: float, text: string}>  $cues
     */
    public static function transcriptSentenceGapAt(array $cues, float $time): bool
    {
        $before = null;
        $after = null;
        foreach ($cues as $cue) {
            if ($cue['start'] < $time - self::SENTENCE_START_SLACK && $cue['end'] > $time + self::SENTENCE_START_SLACK) {
                return false;
            }
            if ($cue['end'] <= $time + self::SENTENCE_START_SLACK && ($before === null || $cue['end'] >= $before['end'])) {
                $before = $cue;
            }
            if ($cue['start'] >= $time - self::SENTENCE_START_SLACK && ($after === null || $cue['start'] < $after['start'])) {
                $after = $cue;
            }
        }

        return $before !== null && $after !== null && self::closesSentence($before['text']) && preg_match('/^\s*["\'\x{201C}\x{2018}]?\p{Lu}/u', $after['text']) === 1;
    }

    /**
     * Whether the transcript's first line from a time on follows a pause of {@see self::SENTENCE_START_LONG_PAUSE}.
     *
     * @param  list<array{start: float, end: float, text: string}>  $cues
     */
    private static function opensAfterALongPause(array $cues, float $time): bool
    {
        $starts = array_column(array_filter($cues, static fn (array $cue): bool => $cue['start'] >= $time - self::SENTENCE_START_SLACK), 'start');
        $ends = $starts === [] ? [] : array_column(array_filter($cues, static fn (array $cue): bool => $cue['start'] < min($starts)), 'end');

        return $ends !== [] && min($starts) - max($ends) >= self::SENTENCE_START_LONG_PAUSE;
    }

    /**
     * Whether the transcript line a start falls in closes a sentence within {@see self::SENTENCE_START_PAUSE} after it:
     * 939's "…look forward to." ending 0.21 s on, not 1198's "Good evening everyone." with 1.2 s to run (12-01).
     *
     * @param  list<array{start: float, end: float, text: string}>  $cues
     */
    public static function transcriptSentenceEndsAt(array $cues, float $time): bool
    {
        $line = array_find($cues, static fn (array $cue): bool => $cue['start'] <= $time && $cue['end'] >= $time);

        return $line !== null && $line['end'] - $time <= self::SENTENCE_START_PAUSE && self::closesSentenceOrPrayer($line['text']);
    }

    /**
     * Whether a decode stacked the words after a smeared first word at one instant: three of the six that follow
     * starting within {@see self::STACKED_WORDS_SECONDS} of each other. Such a decode has no timing to place a start by
     * (1233's "Our~ | preacher for this morning is" all at 1425.53; 1328; 967; 12-01).
     *
     * @param  list<array{start: float, end: float, word: string}>  $words
     * @param  float  $firstStart  When the smeared first word starts
     */
    public static function stackedAfter(array $words, float $firstStart): bool
    {
        usort($words, static fn (array $a, array $b): int => $a['start'] <=> $b['start']);
        $following = array_slice(array_values(array_filter($words, static fn (array $word): bool => $word['start'] > $firstStart + 0.001)), 0, 6);
        foreach ($following as $word) {
            $together = array_filter($following, static fn (array $other): bool => abs($other['start'] - $word['start']) <= self::STACKED_WORDS_SECONDS);
            if (count($together) >= 3) {
                return true;
            }
        }

        return false;
    }

    /**
     * Where the cut goes in the pause before a sentence's first word: the middle, but never more than
     * half a second before the word, so a long pause (room noise, an outro) is not carried in, and
     * never less than a tenth of a second before it where the pause allows, so the word's onset is whole.
     *
     * @param  array{start: float, end: float, word: string}|null  $before  Null where nothing was decoded back to the floor
     * @param  array{start: float, end: float, word: string}  $word
     */
    private static function inThePauseBefore(?array $before, array $word, float $floor): float
    {
        // The word before is judged by its start: a stop's token stretches its end over the silence after it. A word
        // decoded at speaking length is not stretched, so the start never goes inside it (964's "…rayer", 12-06).
        $gapStart = match (true) {
            $before === null => $floor,
            $before['end'] - $before['start'] <= self::LONGEST_SPOKEN_WORD => max($floor, $before['end']),
            default => max($floor, $before['start']),
        };
        $middle = ($gapStart + $word['start']) / 2;

        return max($gapStart, min(max($middle, $word['start'] - 0.5), $word['start'] - 0.1));
    }

    /** A prayer's closing "amen" ends its item, whether or not the decode gave it a full stop (1376, 1036, 1212 and 1297). */
    private static function closesSentenceOrPrayer(string $text): bool
    {
        $tokens = TranscriptCueEvidence::tokens($text);

        return self::closesSentence($text) || end($tokens) === 'amen';
    }

    private static function closesSentence(string $text): bool
    {
        return preg_match('/[.!?…][\'"’”)]*$/u', trim($text)) === 1;
    }

    /**
     * The edges a plan could not place: an ambiguous cue anchor, whose cut keeps every occurrence
     * the cue might start or end with, so nothing of the cue is dropped, and a song end whose
     * speech onset is not established ({@see self::SONG_END_UNRESOLVED}). Whether the cut is right
     * is a question; a consumer must not execute the plan unasked.
     *
     * @param  list<array<string, mixed>>  $audit  a plan's `cue_edge_widening`
     * @return list<array{span_index: int, edge: string, original_time: float}>
     */
    public static function unresolvedEdges(array $audit): array
    {
        return array_values(array_map(
            static fn (array $entry): array => ['span_index' => (int) $entry['span_index'], 'edge' => (string) $entry['edge'], 'original_time' => (float) $entry['original_time']],
            array_filter($audit, static fn (array $entry): bool => in_array($entry['reason'] ?? null, [self::AMBIGUOUS_CUE_ANCHOR, self::SONG_END_UNRESOLVED, self::SPOKEN_END_UNRESOLVED, self::SPOKEN_START_UNRESOLVED], true)),
        ));
    }

    /**
     * Held sections a final cut reaches into, other than the sections it is cutting. Holds are
     * checked against section bounds before edges widen into words and cues; a widened edge can
     * then carry held content into the output through a cue it shares with the held section.
     *
     * A hold is on content ({@see HoldSectionForContentReview}): what it was found on and what the
     * held section's own output cuts. Within the section's bounds, a stretch outside both is not held
     * content: 1337's song section had grown past its music over the next item's first words (E24
     * gives speech after a song to the next item), and the sermon's start, widened to that first
     * word, was refused for reaching it (11-07). A held section whose own cut cannot be planned, or
     * that is not a section output (a sermon), is judged by its whole span, as before.
     *
     * @param  list<array{start_time: float, end_time: float}>  $segments
     * @param  list<int>  $cutSectionIds
     * @return list<int>
     */
    public function heldSectionsCrossed(MediaProcessingLog $log, array $segments, array $cutSectionIds): array
    {
        return array_values($log->serviceSections()->orderBy('start_time')->orderBy('id')->get()
            ->filter(fn (ServiceSection $section): bool => ! in_array($section->id, $cutSectionIds, true)
                && HoldSectionForContentReview::isHeld($section->metadata->reviewFlags ?? [])
                && array_any($this->heldContent($section), static fn (array $held): bool => array_any($segments,
                    static fn (array $segment): bool => $segment['start_time'] < $held[1] - 0.001 && $segment['end_time'] > $held[0] + 0.001)))
            ->map(static fn (ServiceSection $section): int => $section->id)->all());
    }

    /**
     * The stretches of a held section its hold protects: its own output's cut and its holds' recorded
     * spans, inside the section's bounds; or the whole span when its own cut cannot be planned.
     *
     * @return list<array{0: float, 1: float}>
     */
    private function heldContent(ServiceSection $section): array
    {
        $bounds = [(float) $section->start_time, (float) $section->end_time];
        if (! in_array($section->section_type, [ServiceSectionType::Song, ServiceSectionType::ShortTalk, ServiceSectionType::BibleReading], true)) {
            return [$bounds];
        }
        try {
            $stretches = array_map(static fn (array $segment): array => [(float) $segment['start_time'], (float) $segment['end_time']], $this->forSection($section)['segments']);
        } catch (Throwable) {
            // Unplannable (missing evidence or an invalid plan): the whole span stays protected.
            return [$bounds];
        }
        foreach ($section->metadata->raw[HoldSectionForContentReview::METADATA_KEY] ?? [] as $hold) {
            if (is_array($hold) && is_numeric($hold['start_time'] ?? null) && is_numeric($hold['end_time'] ?? null)) {
                $stretches[] = [(float) $hold['start_time'], (float) $hold['end_time']];
            }
        }

        return array_values(array_filter(
            array_map(static fn (array $stretch): array => [max($stretch[0], $bounds[0]), min($stretch[1], $bounds[1])], $stretches),
            static fn (array $stretch): bool => $stretch[1] > $stretch[0],
        ));
    }

    /**
     * Speech after a song belongs to the next item (operator, 2026-10-30, register E24): where the
     * first transcript line from the song's end opens in a window the classifier hears speech in,
     * even under the music, the song ends at that line, and the music still playing fades out under
     * the cut (E7). Under music a decoded first word smears over seconds, and the silence the end
     * rule finds comes after the speech: 1243 §3024 ran on through "Let's join together in prayer.
     * Let's pray." to the quiet after it. A line opening in music alone has not shown speech there
     * (1216 §2655's opens 6.5 s before it is said), so the end rule below stands; nor has a line
     * with no music near it (992 §163678's "together." ends a spoken sentence).
     *
     * The tail's agreed speech moves an end later only while no window between hears speech alone
     * ({@see SongTailSpeechOnset::crossesSpeech()}): one that does means the next item began before
     * the words agreed on, so the end before it stands as it was decided, not passed on to the rules
     * after the cut (1007 §1261, 1314 §3989; WP16 P1, 11-13).
     *
     * A tail cut never splits the next spoken line ({@see SongTailSpeechOnset::beforeSplitLine()}), and
     * the last-lyric guard runs on the cut that rule leaves, so a sung word it would cross is still
     * kept (1239 §165498).
     *
     * @param  list<array{start: float, end: float, text: string}>  $cues
     * @param  array{start: float, end: float, cues: list<array{start: float, end: float, text: string}>}|null  $window  The window around the song's end
     * @param  array{samples: list<array{time: float, rms: float}>, threshold: float}|null  $levels
     * @return array<string, mixed>|null
     */
    private function songEnd(MediaProcessingLog $log, array $cues, ?array $window, float $end, ?array $levels, ?AudioTimeline $timeline, bool $requireSustainedReturn = true, float $start = 0.0, ?string $lyrics = null): ?array
    {
        $stems = null;
        $decision = $this->songEndBeforeFadeSpeech($log, $cues, $window, $end, $levels, $timeline, $requireSustainedReturn, $start, $lyrics, $stems);
        $decision = $this->withVoiceLeftAtEnd($log, $end, $start, $lyrics, $timeline, $decision, $stems);
        $outro = app(SongEndOutro::class);
        $direction = $decision !== null && $lyrics !== null && $outro->hasDirection($cues, $decision['time']);
        $longPause = ($decision['reason'] ?? null) === self::SONG_END_FADE && isset($decision['chosen_pause']['start'])
            && $decision['time'] - $decision['chosen_pause']['start'] >= SongEndOutro::WORDLESS_PAUSE;
        if (($direction || $longPause) && $stems === null && in_array($decision['reason'], [self::SONG_END_FADE, 'song_end_speech'], true)) {
            $stems = app(SongEndStems::class)->read($log, $decision['time']);
        }
        if ($decision === null || $stems === null || (! $direction && (($decision['fade_out'] ?? 0.0) <= 0.1 + 1e-6 || isset($decision['voice_removal'])))
            || ! in_array($decision['reason'], [self::SONG_END_FADE, 'song_end_speech', self::SONG_END_SPEECH_OVER_MUSIC,
                SongEndSpeechOnset::REASON, self::SONG_END_VOICE_TRACK_TALKING, SongTailSpeechOnset::REASON], true)) {
            return $decision === null ? null : $this->afterTheSoundDiesAway($log, $end, $decision);
        }

        $earlier = $outro->beforeFadeSpeech($stems, $decision,
            app(OutputEdgeWordTimings::class)->bankedWindows($log, includeWide: true), $lyrics, $cues);
        if (isset($earlier['fade_speech']['basis'])) {
            // A removal already in the plan can precede the new fade by several seconds.
            $from = $earlier['time'] - $earlier['fade_out'];
            if ($from <= $start || $outro->singingPastTheCut($stems, $earlier['time']) >= SongEndOutro::SINGING_PAST_THE_CUT
                || ($earlier['fade_speech']['basis'] === 'isolated_return'
                    && app(SongTailLastLyric::class)->singsBetween($log, $end, $from, $decision['time'], $lyrics))) {
                $earlier = null;
            }
        }

        return $this->afterTheSoundDiesAway($log, $end, $earlier ?? $decision);
    }

    /**
     * Whichever rule placed a song's end, the song ends once its sound has died away before it
     * ({@see SongEndOutro::whereTheSoundDiesAway()}, journey 4, heard 12-13 and 12-14). The stems are those banked
     * for the cut the evidence was prepared at ({@see self::cutBeforeTheMove()}), with or without the tail's window,
     * and the next item still starts at that cut. No lyric guard: nothing in the part cut holds at −65 dB in either
     * track, and the decoder's lyric words there were heard as not sung (1648, 2994, heard better cut, 12-14).
     *
     * @param  array<string, mixed>  $decision
     * @param  list<float>  $preparedAt  Other cuts the evidence may have been prepared at
     * @return array<string, mixed>
     */
    private function afterTheSoundDiesAway(MediaProcessingLog $log, float $end, array $decision, array $preparedAt = []): array
    {
        $cut = (float) $decision['time'];
        $reader = app(SongEndStems::class);
        $stems = null;
        foreach (array_unique([$cut, (float) self::cutBeforeTheMove($decision)['time'], ...$preparedAt]) as $preparedCut) {
            $stems ??= $reader->read($log, $preparedCut, $end) ?? $reader->read($log, $preparedCut);
        }
        $removal = $decision['voice_removal'] ?? null;
        $ending = $stems === null ? null : app(SongEndOutro::class)->whereTheSoundDiesAway($stems, $cut, $removal['from'] ?? null);
        if ($ending === null) {
            return $decision;
        }
        $moved = [...array_diff_key($decision, ['voice_removal' => true]), 'time' => $ending['time'], 'fade_out' => $ending['fade_out'],
            'sound_died_away' => ['audible_until' => $ending['audible_until'], 'replaced_time' => $cut, 'replaced_fade_out' => $decision['fade_out'] ?? null]];

        return $removal !== null && (float) $removal['from'] < $ending['time'] - 1e-6 ? [...$moved, 'voice_removal' => $removal] : $moved;
    }

    /**
     * @param  list<array{start: float, end: float, text: string}>  $cues
     * @param  array{start: float, end: float, cues: list<array{start: float, end: float, text: string}>}|null  $window
     * @param  array{samples: list<array{time: float, rms: float}>, threshold: float}|null  $levels
     * @param  array{start: float, frame_seconds: float, voice_db: list<float>, instruments_db: list<float>, instruments: array{disk: string, path: string}}|null  $stems  Only the stems the existing evidence path selects
     * @return array<string, mixed>|null
     */
    private function songEndBeforeFadeSpeech(MediaProcessingLog $log, array $cues, ?array $window, float $end, ?array $levels, ?AudioTimeline $timeline, bool $requireSustainedReturn, float $start, ?string $lyrics, ?array &$stems = null): ?array
    {
        $decision = $this->songEndByCues($log, $cues, $window, $end, $levels, $timeline, $requireSustainedReturn);
        $onset = app(SongTailSpeechOnset::class);
        $located = $onset->locate($log, $end, $decision['time'] ?? $end, $timeline, $start, $lyrics);

        if ($located === null) {
            return $this->beforeSplitLine($log, $end, $start, $cues, $lyrics, $timeline,
                $this->beforeAgreedSpeech($log, $decision, $timeline, $lyrics, $cues, $stems));
        }
        $tail = $located['time'];
        // Speech alone before the agreed words: the next item has begun, so the end before it stands
        // (WP16 P1) — unless that end would cut a held last sung word its lyrics place (E28).
        if ($decision !== null && $timeline !== null && $onset->crossesSpeech($timeline, (float) $decision['time'], $tail)
            && app(SongTailLastLyric::class)->protect($log, $end, (float) $decision['time'], 0.0, $lyrics,
                $decision['speech_cue']['text'] ?? null, $timeline, $start) === null) {
            return $decision;
        }
        // E29 also reads a tail's outro, at the stable cut that evidence preparation uses (WP19 R3).
        $stemsCut = (float) ($decision['time'] ?? $end);
        $stems = app(SongEndStems::class)->read($log, $stemsCut, $end);
        $ending = $stems === null ? null : app(SongEndOutro::class)->ending($stems, $located['speech_onset'], $stemsCut,
            app(SongEndSpokenWords::class)->evidence($log, $lyrics, $cues, $decision['speech_cue']['text'] ?? null, $timeline));
        $proposed = $ending['time'] ?? $tail;
        // No ending, including an E29 ending, may split the next spoken line (WP19 R4).
        $split = $onset->beforeSplitLine($log, $end, $proposed, $cues, $lyrics, $start);
        if ($split !== null) {
            $ending = null;
        }
        $cut = $split['time'] ?? $proposed;
        $fade = $ending['fade_out'] ?? self::SONG_END_FADE_MIN;
        // E28 protects the word from both the fade and removal of the voice, after the line rule.
        $protectedFade = max($fade, $cut - ($ending['voice_removal']['from'] ?? $cut));
        $lyric = app(SongTailLastLyric::class)->protect($log, $end, $cut, $protectedFade, $lyrics,
            $decision['speech_cue']['text'] ?? null, $timeline, $start);

        if ($lyric !== null) {
            $lyric['fade_out'] = min($lyric['fade_out'], $lyric['time'] - ($cut - $fade));
            if (isset($ending['voice_removal'])) {
                $ending['voice_removal']['from'] = max($ending['voice_removal']['from'], $lyric['last_lyric']['end']);
            }
        }

        return [...($ending ?? []), 'time' => $lyric['time'] ?? $cut, 'chosen_pause' => null, 'word_before' => null, 'word_after' => null,
            'reason' => SongTailSpeechOnset::REASON, 'speech_cue' => $decision['speech_cue'] ?? null,
            'replaced' => $decision === null ? null : ['time' => $decision['time'], 'reason' => $decision['reason']],
            'fade_out' => $lyric['fade_out'] ?? $fade, 'speech_onset' => $located['speech_onset'],
            ...($split === null ? [] : ['split_line' => $split]),
            ...($lyric === null ? [] : ['last_lyric' => $lyric['last_lyric'], 'tail_cut' => $cut])];
    }

    /**
     * An end the tail onset did not place keeps the line rule a tail end keeps (WP19 R4, E32): no
     * speech under a song's end. 1304 §3875 (12-01): the leader's "Do you please sit down?" is the
     * section's own last line, said over the final chord; the end was placed from the speech after
     * it, and the outro's silence cut inside "please". Moved before the line, the song drops that
     * outro reading, fades over {@see self::SONG_END_FADE_MIN} as a moved tail end does, and still
     * keeps a last sung word the move would cross ({@see SongTailLastLyric}).
     *
     * @param  list<array{start: float, end: float, text: string}>  $cues
     * @param  array<string, mixed>|null  $decision
     * @return array<string, mixed>|null
     */
    private function beforeSplitLine(MediaProcessingLog $log, float $end, float $start, array $cues, ?string $lyrics, ?AudioTimeline $timeline, ?array $decision): ?array
    {
        $split = $decision === null ? null : app(SongTailSpeechOnset::class)->beforeSplitLine($log, $end, (float) $decision['time'], $cues, $lyrics, $start);
        if ($split === null) {
            return $decision;
        }
        $lyric = app(SongTailLastLyric::class)->protect($log, $end, $split['time'], self::SONG_END_FADE_MIN, $lyrics,
            $decision['speech_cue']['text'] ?? null, $timeline, $start);
        $outro = ['song_end_outro', 'speech', 'last_sung', 'outro_end', 'noise', 'voice_removal'];

        return [...array_diff_key($decision, array_flip($outro)), 'time' => $lyric['time'] ?? $split['time'],
            'fade_out' => $lyric['fade_out'] ?? self::SONG_END_FADE_MIN, 'split_line' => $split,
            ...($lyric === null ? [] : ['last_lyric' => $lyric['last_lyric'], 'tail_cut' => $split['time']])];
    }

    /**
     * A song that ends at a silence keeps its cut, but voice left before it is taken out (journey 4, heard
     * 12-12: 3430 and 1725 kept "please sit down" under the dying outro). The stems are those banked for the
     * cut with the tail's window ({@see PrepareOutputEdgeEvidence}), so a later tail reading of the same end
     * reads the same separation. A last sung word its lyrics place is never taken out (E28).
     *
     * For cuts placed before a spoken line, use the separation already read for the tail.
     *
     * @param  array{start: float, frame_seconds: float, voice_db: list<float>, instruments_db: list<float>, instruments: array{disk: string, path: string}}|null  $tailStems
     * @param  array<string, mixed>|null  $decision
     * @return array<string, mixed>|null
     */
    private function withVoiceLeftAtEnd(MediaProcessingLog $log, float $end, float $start, ?string $lyrics, ?AudioTimeline $timeline, ?array $decision, ?array $tailStems): ?array
    {
        $reason = $decision['reason'] ?? null;
        $splitTail = $reason === SongTailSpeechOnset::REASON && isset($decision['split_line']);
        $silence = $reason === 'song_end_silence' && ! isset($decision['split_line']);
        if (! isset($decision['time']) || (! $silence && ! $splitTail) || isset($decision['voice_removal'])) {
            return $decision;
        }

        $cut = (float) $decision['time'];
        $stems = $splitTail ? $tailStems : app(SongEndStems::class)->read($log, $cut, $end);
        if ($stems === null) {
            return $decision;
        }

        $outro = app(SongEndOutro::class);
        if ($splitTail) {
            if ($lyrics === null || trim($lyrics) === '') {
                return $decision;
            }
            $removal = $outro->voiceBeforeSpokenLine($stems, $cut, $decision['speech_onset'] ?? null,
                app(OutputEdgeWordTimings::class)->bankedWindows($log, includeWide: true), $lyrics);
        } else {
            $removal = $outro->voiceLeftBeforeTheCut($stems, $cut);
        }
        if ($removal === null || app(SongTailLastLyric::class)->singsBetween($log, $end, $removal['from'], $cut, $lyrics)) {
            return $decision;
        }
        $lyric = app(SongTailLastLyric::class)->protect($log, $end, $cut, $cut - $removal['from'], $lyrics,
            $decision['speech_cue']['text'] ?? null, $timeline, $start);
        if ($lyric !== null) {
            $removal['from'] = max($removal['from'], $lyric['last_lyric']['end']);
        }

        return $removal['from'] < $cut - 1e-6 ? [...$decision, 'voice_removal' => $removal] : $decision;
    }

    /** The lyrics of the song a section is bound to, if any. */
    private function lyricsOf(ServiceSection $section): ?string
    {
        $songId = $section->resolvedSongId();

        return $songId === null ? null : Song::query()->whereKey($songId)->value('lyrics_plain');
    }

    /**
     * A song end as the cut it replaced, where a rule moved it past that cut: the next item still
     * starts at the cut (E27), and the cut's evidence is prepared there, so its decodes and stems stay
     * the same ({@see PrepareOutputEdgeEvidence}).
     *
     * @param  array<string, mixed>  $entry
     * @return array<string, mixed>
     */
    public static function cutBeforeTheMove(array $entry): array
    {
        if (isset($entry['song_music_edge'])) {
            $entry = [...$entry, 'time' => $entry['song_music_edge']['placed_time'], 'reason' => $entry['song_music_edge']['placed_reason'],
                'fade_out' => $entry['song_music_edge']['placed_fade_out']];
        }
        if (isset($entry['sound_died_away'])) {
            $entry = [...$entry, 'time' => $entry['sound_died_away']['replaced_time'], 'fade_out' => $entry['sound_died_away']['replaced_fade_out']];
        }
        if (isset($entry['fade_speech'])) {
            $entry['time'] = $entry['fade_speech']['time'];
        }

        return in_array($entry['reason'] ?? null, self::SONG_END_PAST_THE_CUT, true) ? [...$entry, ...$entry['replaced']] : $entry;
    }

    /**
     * A song faded into speech keeps everything up to the speech's first word (operator, 11-07):
     * the edge decode stretches that word back over the outro's last note, so the cut before it
     * fades the note out. Overlapping aligned decodes on the cut place the speech ({@see SongEndSpeechOnset}).
     *
     * With the cut's separated voice and instruments banked, the song ends as its outro does
     * ({@see SongEndOutro}, E29): at a silence before the talking, or, with talking over the outro,
     * when the outro has died away, the talking taken out and the sound faded from the last sung word.
     * Where they find no such ending, the cut stands: agreement can start on a later part of the next
     * item, and agreed words alone do not show that its first ones were not said (1138 §2124, 11-13:
     * the move kept "Phil is going to come and bring our Bible reading"; E24).
     * Without them, the song ends just before the speech, fading from the last sung sound (E7).
     *
     * With no speech agreed, the song may still carry on past the cut (1780, heard 11-09): while the
     * music plays just after the cut, the voice track finds the talking, and an outro that dies
     * before it ends the song there ({@see SongEndOutro::endingFromTheVoiceTrack()}).
     *
     * @param  array<string, mixed>|null  $decision
     * @param  list<array{start: float, end: float, text: string}>  $cues
     * @param  array{start: float, frame_seconds: float, voice_db: list<float>, instruments_db: list<float>, instruments: array{disk: string, path: string}}|null  $stems
     * @return array<string, mixed>|null
     */
    private function beforeAgreedSpeech(MediaProcessingLog $log, ?array $decision, ?AudioTimeline $timeline, ?string $lyrics, array $cues, ?array &$stems = null): ?array
    {
        if (! in_array($decision['reason'] ?? null, ['song_end_speech', self::SONG_END_FADE], true) || ! isset($decision['last_sound'])) {
            return $decision;
        }

        $onset = app(SongEndSpeechOnset::class)->onset($log, $decision['time'], $timeline);

        if ($onset === null) {
            return $this->beforeVoiceTrackTalking($log, $decision, $timeline, $lyrics, $cues, $stems);
        }
        $replaced = ['reason' => SongEndSpeechOnset::REASON, 'replaced' => ['time' => $decision['time'], 'reason' => $decision['reason']], 'speech_onset' => $onset];
        $stems = app(SongEndStems::class)->read($log, $decision['time']);
        $ending = $stems === null ? null : app(SongEndOutro::class)->ending($stems, $onset, $decision['time'],
            app(SongEndSpokenWords::class)->evidence($log, $lyrics, $cues, $decision['speech_cue']['text'] ?? null, $timeline));
        if ($ending !== null) {
            return [...$decision, ...$ending, ...$replaced];
        }
        if ($stems !== null) {
            return $decision;
        }
        $later = $onset - SongEndSpeechOnset::LEAD;

        return [...$decision, 'time' => $later, ...$replaced, 'fade_out' => $this->fadeOut($later, $decision['last_sound'])];
    }

    /**
     * @param  array<string, mixed>  $decision
     * @param  list<array{start: float, end: float, text: string}>  $cues
     * @param  array{start: float, frame_seconds: float, voice_db: list<float>, instruments_db: list<float>, instruments: array{disk: string, path: string}}|null  $stems
     * @return array<string, mixed>
     */
    private function beforeVoiceTrackTalking(MediaProcessingLog $log, array $decision, ?AudioTimeline $timeline, ?string $lyrics, array $cues, ?array &$stems = null): array
    {
        if ($timeline === null || ! app(SongEndSpeechOnset::class)->musicPlaysAfter($decision['time'], $timeline)) {
            return $decision;
        }
        $stems = app(SongEndStems::class)->read($log, $decision['time']);
        $ending = $stems === null ? null : app(SongEndOutro::class)->endingFromTheVoiceTrack($stems, $decision['time'],
            app(SongEndSpokenWords::class)->evidence($log, $lyrics, $cues, $decision['speech_cue']['text'] ?? null, $timeline));

        return $ending === null ? $decision : [...$decision, ...$ending, 'reason' => self::SONG_END_VOICE_TRACK_TALKING,
            'replaced' => ['time' => $decision['time'], 'reason' => $decision['reason']]];
    }

    /**
     * The song's end from its transcript lines, levels and classifier, before the tail's
     * overlapping decodes are asked where speech starts ({@see SongTailSpeechOnset}).
     *
     * @param  list<array{start: float, end: float, text: string}>  $cues
     * @param  array{start: float, end: float, cues: list<array{start: float, end: float, text: string}>}|null  $window
     * @param  array{samples: list<array{time: float, rms: float}>, threshold: float}|null  $levels
     * @return array<string, mixed>|null
     */
    private function songEndByCues(MediaProcessingLog $log, array $cues, ?array $window, float $end, ?array $levels, ?AudioTimeline $timeline, bool $requireSustainedReturn): ?array
    {
        $decision = $this->songEndBySoundOrSpeech($log, $cues, $window, $end, $levels, $timeline, $requireSustainedReturn);
        $line = $decision !== null ? $this->speechOverMusic($cues, $end, $timeline) : null;

        if ($line === null || $decision['time'] <= $line['start'] + self::CUE_BOUNDARY_TOLERANCE) {
            return $decision;
        }

        $lastSound = $end;
        $words = $window !== null ? $this->withWindow(app(OutputEdgeWordTimings::class)->read($log, $window)['words'], $window) : [];

        foreach ($words as $word) {
            if ($word['end'] <= $line['start'] && $this->isSung($word, $timeline)) {
                $lastSound = max($lastSound, $word['end']);
            }
        }

        return ['time' => $line['start'], 'chosen_pause' => null, 'word_before' => null, 'word_after' => null,
            'reason' => self::SONG_END_SPEECH_OVER_MUSIC, 'speech_cue' => $line, 'fade_out' => $this->fadeOut($line['start'], $lastSound)];
    }

    /**
     * The first transcript line from a song's end, where the window it opens in holds speech and
     * music is still playing there or in the window before.
     *
     * @param  list<array{start: float, end: float, text: string}>  $cues
     * @return array{start: float, end: float, text: string}|null
     */
    private function speechOverMusic(array $cues, float $end, ?AudioTimeline $timeline): ?array
    {
        if ($timeline === null) {
            return null;
        }

        $after = array_values(array_filter($cues, static fn (array $cue): bool => $cue['start'] >= $end - self::SONG_END_LEAD
            && $cue['start'] <= $end + self::SONG_END_REACH && TranscriptCueEvidence::hasWords($cue)));
        usort($after, static fn (array $a, array $b): int => $a['start'] <=> $b['start']);
        $window = $after !== [] ? $timeline->windowAt($after[0]['start']) : null;
        if ($window === null || $timeline->windows[$window]['speech'] < self::SPEECH_OVER_MUSIC) {
            return null;
        }
        $music = max($timeline->windows[$window]['music'], $window > 0 ? $timeline->windows[$window - 1]['music'] : 0.0);

        return $music >= self::MUSIC_UNDER_SPEECH ? $after[0] : null;
    }

    /**
     * A song ends when someone starts talking or at silence, whichever comes first (operator,
     * 2026-10-06), not at its last word: a sung last word is held, and the outro has no words at
     * all. Silence is the run's level below its threshold for a second after the song's last
     * sound; the speech is the first word the evidence says was spoken, and the cut goes in the
     * gap just before it.
     *
     * Canary 12's ten song ends that ran on (B1–B3): the speech can start inside the section
     * (benedictions, "Thank you, Aled", a prayer line), under a cue stretched over the singing,
     * and decoded words can be smeared over seconds of outro. So the classifier's timeline says
     * where the singing stops for good ({@see self::singingStops()}), smeared words are not sound,
     * and the onset is a heard word: the opening words of the speech's cue, or the first plausible
     * word the classifier hears as speech. An onset is established when the gap before it is
     * observed. Otherwise the edge is unresolved ({@see self::SONG_END_UNRESOLVED}), never moved
     * to a larger pause inside the speech: the largest pause near the old edge sat after "…to you"
     * ten seconds into 1311 §4875's speech, and before 1250 §3131's last sung line. Speech with no
     * words decoded at all keeps the whole-cue rule.
     *
     * @param  list<array{start: float, end: float, text: string}>  $cues
     * @param  array{start: float, end: float, cues: list<array{start: float, end: float, text: string}>}|null  $window  The window around the song's end
     * @param  array{samples: list<array{time: float, rms: float}>, threshold: float}|null  $levels
     * @return array<string, mixed>|null
     */
    private function songEndBySoundOrSpeech(MediaProcessingLog $log, array $cues, ?array $window, float $end, ?array $levels, ?AudioTimeline $timeline, bool $requireSustainedReturn): ?array
    {
        $evidence = app(OutputEdgeWordTimings::class);
        $singing = $this->singingStops($timeline, $end);
        $from = $singing !== null && $singing['inside'] ? min($singing['from'], $end) : $end;
        $heard = $window !== null ? $this->withWindow($evidence->read($log, $window)['words'], $window) : [];
        $speech = $this->speechAfterSong($cues, $end, $levels, $timeline, $singing, $this->songAfter($this->songStarts($log), $end) !== null);
        $speechWords = [];

        if ($speech !== null) {
            $speechWindow = $evidence->timingWindow($cues, $speech['start'], $log->duration);
            $speechWords = $speechWindow !== null ? $this->withWindow($evidence->read($log, $speechWindow)['words'], $speechWindow) : [];
        }

        $words = $this->merged([...$heard, ...$speechWords]);
        $floor = $from < $end ? $from : min($end, $speech['start'] ?? $end) - self::SONG_END_PAUSE_REACH;
        $onsets = array_values(array_filter([
            // The cue's own decode says where its opening is: an overlapping window can hear the
            // same words half a second apart (964 §878), which is not a second occurrence.
            $speech !== null && $speechWords !== [] ? $this->openingHeard($speech, $this->merged($speechWords), $floor) : null,
            $singing !== null ? $this->firstSpokenWord($words, $timeline, $from) : null,
        ]));
        // A word smeared beyond the anchor's reach does not start where it was said (1311 §4931's
        // "Well," over 2.4 s of singing); a drawn-out first word can (1304 §4884's "and", 1.6 s).
        $onsets = array_values(array_filter($onsets, static fn (array $onset): bool => $onset['word']['end'] - $onset['word']['start'] <= self::ANCHOR_REACH));
        $bounds = [$end + self::SONG_END_REACH, ...array_map(static fn (array $onset): float => $onset['word']['start'], $onsets)];

        // A cue opening where the classifier hears no speech is not where speech starts: 1117
        // §1959's announcement cue opens in music alone at 713.62, twelve seconds before it is
        // heard, and the cut there faded out the last sung word (canary 13).
        $speechHeardBy = $speech !== null && TranscriptCueEvidence::isEvidence($speech, $timeline) ? $this->speechHeardBy($timeline, $speech['start']) : null;
        if ($speechHeardBy !== null) {
            $bounds[] = $speech['start'];
        }

        if ($singing !== null) {
            $bounds[] = $singing['speech_by'];
        }

        // A song followed by another song with no speech between them ends by the next one's
        // start: with the next song's singing no longer taken for speech, 1250 §3127 ran on into
        // "O come, O come, Emmanuel" (canary 13).
        $nextSong = $this->songAfter($this->songStarts($log), $end);

        if ($nextSong !== null) {
            $bounds[] = max($end, $nextSong);
        }

        $until = min($bounds);
        $lastSound = $from;

        foreach ($words as $word) {
            if ($word['end'] <= $until && $this->isSung($word, $timeline)) {
                $lastSound = max($lastSound, $word['end']);
            }
        }

        // The first silence ends the song unless music sustains a return. A cue start the
        // classifier hears speech after, not at, has not shown speech there: a second of silence
        // before that speech window ends is still the song's end. 954 §901's "Our gracious…" opened
        // in the music 6.5 s before it was said, after 3.9 s of silence (heard 10-20); 1216 §2655's
        // "Well, let's pray" opened 6 s before, and its cut there took the outro (heard 10-26). The
        // second of silence must pass before the cue has finished: 1366 §4567's "Prayer and commit
        // our service to the Lord. Let's pray." is spliced straight onto the recorded song, and its
        // only silence began as "pray" ended (heard 10-28).
        $silenceUntil = $speechHeardBy !== null && abs($until - $speech['start']) < 0.001
            ? max($until, min($speechHeardBy, $speech['end'] - self::SONG_END_SILENCE_SECONDS)) : $until;
        $silence = $levels !== null ? $this->beforeMusicResumes(
            fn (float $from): ?float => $this->silenceOnset($levels, $from, $silenceUntil),
            $levels, $timeline, $lastSound, $silenceUntil, $requireSustainedReturn,
        ) : null;

        if ($silence !== null) {
            return ['time' => $silence, 'chosen_pause' => null, 'word_before' => null, 'word_after' => null,
                'reason' => 'song_end_silence', 'speech_cue' => $speech];
        }

        foreach ($onsets as $onset) {
            if ($onset['established'] && abs($onset['word']['start'] - $until) < 0.001) {
                $pause = $onset['pause'];

                $time = $this->cutInGap($pause, $lastSound, $until);

                return ['time' => $time, 'chosen_pause' => $pause,
                    'word_before' => $onset['word_before'], 'word_after' => $this->plain($onset['word']),
                    'reason' => 'song_end_speech', 'speech_cue' => $speech, 'fade_out' => $this->fadeOut($time, $lastSound), 'last_sound' => $lastSound];
            }
        }

        $classifierOnset = $singing !== null && $until < ($speech['start'] ?? INF) - 0.001;

        if (($speech === null || $speechWords === []) && ! $classifierOnset) {
            return null;
        }

        // Where only the sound says speech has begun, the song ends at the first quiet after its
        // singing; where a cue's words do, in the gap just before them, since a quiet earlier on
        // can be a breath between sung lines.
        $textBound = $speech !== null && (abs($until - $speech['start']) < 0.001 || array_any($onsets,
            static fn (array $onset): bool => abs($onset['word']['start'] - $until) < 0.001 && ($onset['source'] ?? null) === 'opening'));
        // Where only the classifier bounds the speech, and its first window of speech holds speech
        // alone after the section, the speaking was under way at that window's start: 1221 §2730's
        // benediction was kept to 4205, the end of a window of speech alone from 4200 (canary 13).
        // Silence and a heard onset above still use the window's end: speech alone can open on a
        // pause. A window starting inside the section is the song's own run-on (1311 §4971).
        if (! $textBound && $singing !== null && ! $singing['inside'] && $singing['speech_alone_from'] !== null && abs($until - $singing['speech_by']) < 0.001) {
            $until = max($lastSound, $singing['speech_alone_from']);
        }
        $quiet = $levels !== null && ! $textBound ? $this->beforeMusicResumes(fn (float $from): ?array => $this->firstQuiet($levels, $from, $until), $levels, $timeline, $lastSound, $until) : null;
        $gap = $quiet ?? $this->lastGap($words, min($lastSound, $floor), $until);
        // A long decoded word can stand over the final sung phrase (1212's “Lord”). Its preceding
        // word gap cannot end the song when sound resumes in classified music after that gap.
        if ($nextSong === null && $quiet === null && $gap !== null && $levels !== null && $timeline !== null
            && array_any($words, static fn (array $word): bool => $word['end'] - $word['start'] > self::ANCHOR_REACH
                && $word['start'] >= $gap['end'] - 0.001 && $word['start'] < $until
                && $timeline->musicShare($word['start'], min($word['end'], $until)) > 0.0)) {
            $afterMusic = $this->beforeMusicResumes(fn (float $from): ?array => $this->lastGap($words, $from, $until), $levels, $timeline, min($lastSound, $floor), $until);
            $extendedCut = $this->cutInGap($afterMusic, $lastSound, $until);
            // Do not carry a song into a distinct spoken phrase (1211, 1250). Ending just
            // before it is still safe. Repeated cues are unreliable (1023), and short
            // smeared cues such as 1212's “Oh Lord” do not establish a phrase's onset.
            $insidePhrase = array_any($cues, static fn (array $cue): bool => $cue['start'] < $extendedCut && $cue['end'] > $extendedCut
                && count(TranscriptCueEvidence::tokens($cue['text'])) >= 3
                && array_any($words, static fn (array $word): bool => $word['end'] - $word['start'] > self::ANCHOR_REACH
                    && $word['start'] >= $gap['end'] - 0.001 && $word['start'] < $until
                    && array_intersect(TranscriptCueEvidence::tokens($word['word']), TranscriptCueEvidence::tokens($cue['text'])) !== [])
                && ! array_any($cues, static fn (array $other): bool => $other['start'] !== $cue['start']
                    && abs($other['start'] - $cue['start']) <= self::HELD_WORD_REPEATED_CUE
                    && TranscriptCueEvidence::tokens($other['text']) === TranscriptCueEvidence::tokens($cue['text'])));
            if (! $insidePhrase && ($afterMusic === null || abs($afterMusic['end'] - $gap['end']) > self::CUE_BOUNDARY_TOLERANCE)) {
                $gap = $afterMusic;
            }
        }

        $time = $gap !== null && $quiet !== null ? $gap['start'] + min(self::SONG_END_SILENCE_TAIL, ($gap['end'] - $gap['start']) / 2)
            : $this->cutInGap($gap, $lastSound, $until);
        // Only the reach bounds the search: nothing says where the speech starts.
        $unidentified = abs($until - ($end + self::SONG_END_REACH)) < 0.001;

        return ['time' => $time, 'chosen_pause' => $gap, 'word_before' => null, 'word_after' => null,
            'reason' => $unidentified ? self::SONG_END_UNRESOLVED : self::SONG_END_FADE, 'speech_cue' => $speech, 'onset_bound' => $until,
            ...($unidentified ? [] : ['fade_out' => $this->fadeOut($time, $lastSound), 'last_sound' => $lastSound])];
    }

    /**
     * The cut in a word gap: just before the next word, or at most half the gap back from it;
     * with no gap, just before the bound, and never before the last sung sound.
     *
     * @param  array{start: float, end: float}|null  $gap
     */
    private function cutInGap(?array $gap, float $lastSound, float $until): float
    {
        return $gap !== null ? $gap['end'] - min(0.1, ($gap['end'] - $gap['start']) / 2) : max(min($lastSound, $until), $until - 0.1);
    }

    /** The fade of a song's sound ending at its cut: the gap from the last sung sound, bounded. */
    private function fadeOut(float $cut, float $lastSound): float
    {
        return round(min(self::SONG_END_FADE_MAX, max(self::SONG_END_FADE_MIN, $cut - $lastSound)), 3);
    }

    /**
     * Where the classifier hears a song's singing stop for good before speech: the start of the
     * last window holding music before the first window of speech alone, when no window of music
     * alone follows that speech up to the song's end. Null without a timeline, or when no speech
     * follows the singing within reach. `speech_by` is the end of the first window holding speech
     * after the singing: no onset can lie later. `speech_alone_from` is that window's start when it
     * holds speech alone. `inside` says that window starts before the
     * song's end: only then may silence inside the section end the song, since a second of quiet
     * before a final chord is not its end (1112 §3739, ruled right at 1984.26).
     *
     * @return array{from: float, speech_by: float, speech_alone_from: float|null, inside: bool}|null
     */
    private function singingStops(?AudioTimeline $timeline, float $end): ?array
    {
        if ($timeline === null) {
            return null;
        }

        $last = $timeline->windowCount() - 1;
        $low = $timeline->windowAt(max(0.0, $end - self::SONG_END_INSIDE_REACH));
        $high = $timeline->windowAt($end + self::SONG_END_REACH) ?? $last;
        $atEnd = $timeline->windowAt($end) ?? $last;

        if ($low === null || $last < 0) {
            return null;
        }

        for ($speech = $low; $speech <= $high; $speech++) {
            if ($timeline->classOf($speech) !== SoundClass::Speech) {
                continue;
            }

            $resumes = false;

            for ($later = $speech + 1; $later <= $atEnd; $later++) {
                $resumes = $resumes || $timeline->classOf($later) === SoundClass::Music;
            }

            if ($resumes) {
                continue;
            }

            $music = null;

            for ($earlier = $speech - 1; $earlier >= $low && $music === null; $earlier--) {
                $music = $timeline->windows[$earlier]['music'] >= AudioTimeline::MUSIC_CUTOFF ? $earlier : null;
            }

            if ($music === null) {
                return null;
            }

            $first = $music;

            while ($timeline->windows[$first]['speech'] < AudioTimeline::SPEECH_CUTOFF) {
                $first++;
            }

            return ['from' => $timeline->windows[$music]['start'], 'speech_by' => $timeline->windows[$first]['end'],
                'speech_alone_from' => $timeline->classOf($first) === SoundClass::Speech ? $timeline->windows[$first]['start'] : null,
                'inside' => $timeline->windows[$first]['start'] < $end];
        }

        return null;
    }

    /**
     * The first cue after a song that can be its speech: one with words, not whisper hearing words
     * in silence, starting at or just before the song's end, or, where the classifier hears the
     * singing stop inside the section, after that, starting in a window that holds speech (B3). A cue too
     * long for its words ({@see TranscriptCueEvidence::isTimingSuspect()}) can be the speech, but
     * only its heard words say where it starts.
     *
     * @param  list<array{start: float, end: float, text: string}>  $cues
     * @param  array{samples: list<array{time: float, rms: float}>, threshold: float}|null  $levels
     * @param  array{from: float, speech_by: float, speech_alone_from: float|null, inside: bool}|null  $singing
     * @param  bool  $songFollows  The next section is a song, whose opening lyric bounds this one
     * @return array{start: float, end: float, text: string}|null
     */
    private function speechAfterSong(array $cues, float $end, ?array $levels, ?AudioTimeline $timeline = null, ?array $singing = null, bool $songFollows = false): ?array
    {
        $from = $singing !== null && $singing['inside'] ? min($singing['from'], $end - self::SONG_END_LEAD) : $end - self::SONG_END_LEAD;
        $after = array_values(array_filter($cues, static fn (array $cue): bool => $cue['start'] >= $from
            && $cue['start'] <= $end + self::SONG_END_REACH && TranscriptCueEvidence::hasWords($cue)));
        usort($after, static fn (array $a, array $b): int => $a['start'] <=> $b['start']);

        foreach ($after as $cue) {
            if (! $songFollows && $cue['start'] >= $end - self::SONG_END_LEAD && $this->cueIsOnlyMusic($cue, $timeline)) {
                continue;
            }
            // Inside the section a cue is speech only where it starts in speech: 1311 §4931's last
            // sung line ran on into a window the classifier half-hears as speech.
            if ($cue['start'] < $end - self::SONG_END_LEAD) {
                $window = $timeline?->windowAt($cue['start']);

                if ($window === null || $timeline->windows[$window]['speech'] < AudioTimeline::SPEECH_CUTOFF) {
                    continue;
                }
            }

            if ($levels === null) {
                return $cue;
            }

            $inside = array_filter($levels['samples'], static fn (array $sample): bool => $sample['time'] >= $cue['start'] && $sample['time'] < $cue['end']);
            $silent = array_filter($inside, static fn (array $sample): bool => $sample['rms'] < $levels['threshold']);

            if ($inside === [] || count($silent) / count($inside) < self::SILENT_CUE_SHARE) {
                return $cue;
            }
        }

        return null;
    }

    /**
     * A lyric beyond a song's recorded edge is still singing (1291's "Your goodness…").
     * Require complete classifier coverage, music, and no speech anywhere in the cue; an early
     * speech cue spanning the transition must still be decoded at its own onset. Not asked when
     * a song follows: there the next song's first lyric bounds this one, and skipping it moved
     * 13 song ends, heard 10-20 as better twice and worse three times.
     *
     * @param  array{start: float, end: float, text: string}  $cue
     */
    private function cueIsOnlyMusic(array $cue, ?AudioTimeline $timeline): bool
    {
        if (count(TranscriptCueEvidence::tokens($cue['text'])) < 4) {
            return false;
        }
        $windows = array_values(array_filter($timeline->windows ?? [], static fn (array $window): bool => $window['end'] > $cue['start'] && $window['start'] < $cue['end']));

        return $windows !== [] && $windows[0]['start'] <= $cue['start'] && $windows[array_key_last($windows)]['end'] >= $cue['end']
            && array_any($windows, static fn (array $window): bool => $window['music'] >= AudioTimeline::MUSIC_CUTOFF)
            && ! array_any($windows, static fn (array $window): bool => $window['speech'] >= AudioTimeline::SPEECH_CUTOFF);
    }

    /**
     * Where the speech cue's opening words are heard: its first words in order, or, when the first
     * one or two are not heard ("Aled," lost before "can we have…"), the next, or else its first
     * word alone near where the cue starts. Established only when the cue's own first word is
     * heard, once, after an observed gap.
     *
     * @param  array{start: float, end: float, text: string}  $cue
     * @param  list<array{start: float, end: float, word: string, window_start: float}>  $words  In time order
     * @return array{word: array{start: float, end: float, word: string, window_start: float}, established: bool, pause: array{start: float, end: float}, word_before: array{start: float, end: float, word: string}|null, source?: string}|null
     */
    private function openingHeard(array $cue, array $words, float $floor): ?array
    {
        $cueTokens = TranscriptCueEvidence::tokens($cue['text']);
        $tokens = [];

        foreach ($words as $index => $word) {
            foreach (TranscriptCueEvidence::tokens($word['word']) as $token) {
                $tokens[] = ['token' => $token, 'word' => $index];
            }
        }

        for ($skipped = 0; $skipped <= 2 && $skipped < count($cueTokens); $skipped++) {
            $run = array_slice($cueTokens, $skipped, self::ANCHOR_RUN);
            $found = [];

            for ($at = 0; $at < count($tokens); $at++) {
                $heard = array_column(array_slice($tokens, $at, count($run)), 'token');
                // A decode ending mid-run still anchors on the words it holds, two at least.
                $matches = $heard === array_slice($run, 0, count($heard)) && (count($heard) === count($run) || count($heard) >= 2);

                if ($matches && $words[$tokens[$at]['word']]['start'] >= $floor && ($at === 0 || $tokens[$at - 1]['word'] !== $tokens[$at]['word'])) {
                    $found[] = $tokens[$at]['word'];
                }
            }

            if ($found === []) {
                continue;
            }

            // Heard where the cue says it starts, the run is the cue's own; further off it can be
            // another line's (1346 §4375's "Let's pray once again" before "Let's pray."), and is
            // taken only when nothing nearer is heard (1250 §4911's prayer, timed 20 s early).
            $near = array_values(array_filter($found, static fn (int $index): bool => abs($words[$index]['start'] - $cue['start']) <= self::ANCHOR_REACH));
            $found = $near !== [] ? $near : $found;
            $onset = $this->onset($words, $found[0]);

            return [...$onset, 'source' => 'opening', 'established' => $onset['established'] && $skipped === 0 && count(array_unique($found)) === 1];
        }

        // A misheard opening ("We remain standing" heard as "We may have…", 949 §4859) still
        // anchors on the cue's first word, heard once where the cue says it starts.
        $first = array_values(array_filter(array_keys($words), static fn (int $index): bool => $cueTokens !== []
            && (TranscriptCueEvidence::tokens($words[$index]['word'])[0] ?? null) === $cueTokens[0]
            && abs($words[$index]['start'] - $cue['start']) <= self::ANCHOR_REACH && $words[$index]['start'] >= $floor));

        if ($first === []) {
            return null;
        }

        $onset = $this->onset($words, $first[0]);

        return [...$onset, 'source' => 'opening', 'established' => $onset['established'] && count($first) === 1];
    }

    /**
     * The first plausible word after the singing stops that the classifier hears as speech
     * ({@see self::heardAsSpeech()}), followed by another plausible word: a sung line it
     * half-hears as speech before the outro is the song's, and a lone word between smeared ones
     * is not speech the decode placed (1311 §4931's "a").
     *
     * @param  list<array{start: float, end: float, word: string, window_start: float}>  $words  In time order
     * @return array{word: array{start: float, end: float, word: string, window_start: float}, established: bool, pause: array{start: float, end: float}, word_before: array{start: float, end: float, word: string}|null, source?: string}|null
     */
    private function firstSpokenWord(array $words, ?AudioTimeline $timeline, float $from): ?array
    {
        if ($timeline === null) {
            return null;
        }

        foreach ($words as $index => $word) {
            $window = $timeline->windowAt(($word['start'] + $word['end']) / 2);

            $next = $words[$index + 1] ?? null;

            if ($word['start'] < $from || $word['end'] - $word['start'] > self::LONGEST_HEARD_WORD || $window === null
                || $timeline->windows[$window]['speech'] < AudioTimeline::SPEECH_CUTOFF
                || ! $this->heardAsSpeech($timeline, $window)
                || $word['end'] - $word['start'] > self::LONGEST_SPOKEN_WORD
                || $next === null || $next['end'] - $next['start'] > self::LONGEST_SPOKEN_WORD) {
                continue;
            }

            return $this->onset($words, $index);
        }

        return null;
    }

    /**
     * A window the classifier hears as speech alone, or holding music too only where speech alone
     * follows it: quick singing at speaking pace is music and speech at once, and is followed by
     * the outro or silence, not by speech (Codex review; 1028 §1400, 964 §4965 and 1304 §3870 all
     * open in such a window followed by speech alone).
     */
    private function heardAsSpeech(AudioTimeline $timeline, int $window): bool
    {
        return match ($timeline->classOf($window)) {
            SoundClass::Speech => true,
            SoundClass::Mixed => $window < $timeline->windowCount() - 1 && $timeline->classOf($window + 1) === SoundClass::Speech,
            default => false,
        };
    }

    /**
     * The first silence or quiet a finder returns from a time on that the music does not come back
     * after before the bound: sound returning in a window the classifier hears as music alone
     * means the song played on, so the search starts again there. After a measured silence,
     * the returning sound must stay above the threshold for as long as the silence had to last.
     *
     * @template T of float|array{start: float, end: float}
     *
     * @param  \Closure(float): (T|null)  $find
     * @param  array{samples: list<array{time: float, rms: float}>, threshold: float}  $levels
     * @return T|null
     */
    private function beforeMusicResumes(\Closure $find, array $levels, ?AudioTimeline $timeline, float $from, float $until, bool $requireSustainedReturn = false): float|array|null
    {
        while (($found = $find($from)) !== null) {
            $at = is_array($found) ? $found['start'] : $found;
            $back = null;
            $confirmed = false;

            foreach ($levels['samples'] as $sample) {
                if ($sample['time'] <= $at) {
                    continue;
                }

                if ($sample['time'] >= $until || ($back !== null && $sample['rms'] < $levels['threshold'])) {
                    break;
                }

                if ($sample['rms'] < $levels['threshold']) {
                    continue;
                }

                $back ??= $sample['time'];

                if (! $requireSustainedReturn || self::SONG_END_SILENCE_SECONDS - 0.0001 <= $sample['time'] - $back) {
                    $confirmed = true;

                    break;
                }
            }

            $window = $back !== null ? $timeline?->windowAt($back) : null;

            if (! $confirmed || $timeline === null || $window === null || $timeline->classOf($window) !== SoundClass::Music) {
                return $found;
            }

            $from = $back;
        }

        return null;
    }

    /**
     * By when the classifier hears speech from a time: the time itself when its window holds speech,
     * the end of the next window when only that one does, or null.
     */
    private function speechHeardBy(?AudioTimeline $timeline, float $time): ?float
    {
        $window = $timeline?->windowAt($time);

        if ($timeline === null || $window === null || $timeline->windows[$window]['speech'] >= AudioTimeline::SPEECH_CUTOFF) {
            return $time;
        }

        return $window + 1 < $timeline->windowCount() && $timeline->windows[$window + 1]['speech'] >= AudioTimeline::SPEECH_CUTOFF
            ? (float) $timeline->windows[$window + 1]['end'] : null;
    }

    /**
     * A heard word as a speech onset: established when the gap before it is observed, after a
     * plausible word, after a pause too long to be inside a smear, or the decode window's own margin.
     *
     * @param  list<array{start: float, end: float, word: string, window_start: float}>  $words
     * @return array{word: array{start: float, end: float, word: string, window_start: float}, established: bool, pause: array{start: float, end: float}, word_before: array{start: float, end: float, word: string}|null}
     */
    private function onset(array $words, int $index): array
    {
        $word = $words[$index];
        $before = null;

        for ($previous = $index - 1; $previous >= 0 && $before === null; $previous--) {
            $before = $words[$previous]['start'] < $word['start'] ? $words[$previous] : null;
        }

        if ($before === null) {
            $gap = $word['start'] - $word['window_start'];

            return ['word' => $word, 'established' => $gap >= self::OBSERVED_GAP,
                'pause' => ['start' => $word['window_start'], 'end' => $word['start']], 'word_before' => null];
        }

        return ['word' => $word, 'established' => $before['end'] <= $word['start'] + 0.001
            && ($before['end'] - $before['start'] <= self::LONGEST_HEARD_WORD || $word['start'] - $before['end'] >= self::OBSERVED_PAUSE),
            'pause' => ['start' => min($before['end'], $word['start']), 'end' => $word['start']], 'word_before' => $this->plain($before)];
    }

    /**
     * A plausible word the song itself sang: in a window holding music, when the timeline says.
     *
     * @param  array{start: float, end: float, word: string}  $word
     */
    private function isSung(array $word, ?AudioTimeline $timeline): bool
    {
        if ($word['end'] - $word['start'] > self::LONGEST_HEARD_WORD) {
            return false;
        }

        $window = $timeline?->windowAt(($word['start'] + $word['end']) / 2);

        return $timeline === null || ($window !== null && $timeline->windows[$window]['music'] >= AudioTimeline::MUSIC_CUTOFF);
    }

    /**
     * The first quiet between phrases after the last sound, before the bound: where an unresolved
     * song end sits.
     *
     * @param  array{samples: list<array{time: float, rms: float}>, threshold: float}  $levels
     * @return array{start: float, end: float}|null
     */
    private function firstQuiet(array $levels, float $from, float $until, float $seconds = self::SONG_END_QUIET_SECONDS): ?array
    {
        $runStart = null;
        $previous = null;

        foreach ($levels['samples'] as $sample) {
            if ($sample['time'] < $from) {
                continue;
            }

            if ($sample['time'] > $until) {
                break;
            }

            if ($sample['rms'] < $levels['threshold']) {
                $runStart ??= $sample['time'];
            } elseif ($runStart !== null) {
                if ($previous - $runStart >= $seconds - 0.0001) {
                    return ['start' => $runStart, 'end' => $previous];
                }

                $runStart = null;
            }

            $previous = $sample['time'];
        }

        return $runStart !== null && $previous - $runStart >= $seconds - 0.0001
            ? ['start' => $runStart, 'end' => $previous] : null;
    }

    /**
     * The last gap no heard word sounds in, between the last sound and the bound.
     *
     * @param  list<array{start: float, end: float, word: string, window_start: float}>  $words  In time order
     * @return array{start: float, end: float}|null
     */
    private function lastGap(array $words, float $from, float $until): ?array
    {
        $frontier = $from;
        $gap = null;

        foreach ($words as $word) {
            if ($word['start'] >= $until) {
                break;
            }

            if ($word['start'] > $frontier) {
                $gap = ['start' => $frontier, 'end' => $word['start']];
            }

            $frontier = max($frontier, $word['end']);
        }

        return $frontier < $until ? ['start' => $frontier, 'end' => $until] : $gap;
    }

    /**
     * @param  list<array{start: float, end: float, word: string}>  $words
     * @param  array{start: float, end: float}  $window
     * @return list<array{start: float, end: float, word: string, window_start: float}>
     */
    private function withWindow(array $words, array $window): array
    {
        return array_map(static fn (array $word): array => [...$word, 'window_start' => $window['start']], $words);
    }

    /**
     * Two decode windows can hear the same word: kept once, earliest window first.
     *
     * @param  list<array{start: float, end: float, word: string, window_start: float}>  $words
     * @return list<array{start: float, end: float, word: string, window_start: float}>
     */
    private function merged(array $words): array
    {
        usort($words, static fn (array $a, array $b): int => [$a['start'], $a['end']] <=> [$b['start'], $b['end']]);
        $kept = [];

        foreach ($words as $word) {
            $last = $kept[count($kept) - 1] ?? null;

            if ($last !== null && abs($last['start'] - $word['start']) < 0.001 && abs($last['end'] - $word['end']) < 0.001) {
                continue;
            }

            $kept[] = $word;
        }

        return $kept;
    }

    /**
     * @param  array{start: float, end: float, word: string}  $word
     * @return array{start: float, end: float, word: string}
     */
    private function plain(array $word): array
    {
        return ['start' => $word['start'], 'end' => $word['end'], 'word' => $word['word']];
    }

    /**
     * Where the first second of silence after the last sound starts, plus a short tail, or null.
     *
     * @param  array{samples: list<array{time: float, rms: float}>, threshold: float}  $levels
     */
    private function silenceOnset(array $levels, float $from, float $until): ?float
    {
        $runStart = null;

        foreach ($levels['samples'] as $sample) {
            if ($sample['time'] < $from) {
                continue;
            }

            if ($sample['rms'] >= $levels['threshold']) {
                $runStart = null;

                continue;
            }

            $runStart ??= $sample['time'];

            if ($runStart >= $until) {
                return null;
            }

            if (self::SONG_END_SILENCE_SECONDS - 0.0001 <= $sample['time'] - $runStart) {
                return $runStart + self::SONG_END_SILENCE_TAIL;
            }
        }

        return null;
    }

    /**
     * The run's sound levels and the threshold its silence is measured against, as
     * {@see SongSpeechEdges} reads them, or null when the run has no level log.
     *
     * @return array{samples: list<array{time: float, rms: float}>, threshold: float}|null
     */
    private function levels(MediaProcessingLog $log): ?array
    {
        return app(OutputEdgeDecodeWindow::class)->levels($log);
    }

    /** The run's classifier timeline, or null when it has none or it cannot be read. */
    private function timeline(MediaProcessingLog $log): ?AudioTimeline
    {
        $path = $log->audio_timeline_path;

        if (! is_string($path) || $path === '') {
            return null;
        }

        try {
            return AudioTimeline::fromJson((string) Storage::disk(ServiceArtifactDisk::for($path))->get($path));
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * An edge on a cue boundary already decided the cue is in the output, so the cut goes in the
     * pause just outside that cue's own words: before its first word at a start, after its last
     * word at an end. The largest-pause rule cannot see this side: the window margin beyond the
     * cue can be the largest gap, and cutting there drops the whole cue (949's last verse), while
     * a word timed before its cue starts (964's "During") is lost to a smaller gap inside the
     * sentence. The cue's edge is found by its opening or closing run of words near the boundary,
     * so a repeated "the" nearer the boundary cannot stand in for it; when no run matches, null
     * hands the edge back to the largest pause.
     *
     * A run heard more than once within reach is ambiguous (F03). Choosing an occurrence, or the
     * largest pause, can cut after the cue's own words; so the cut goes outside the outermost
     * occurrence, keeping every one, and `candidate_anchors` marks the edge unresolved for review.
     *
     * @param  list<array{start: float, end: float, word: string}>  $words
     * @param  array{start: float, end: float, cues: list<array{start: float, end: float, text: string}>}  $window
     * @return array{time: float, chosen_pause: array{start: float, end: float}, word_before: array{start: float, end: float, word: string}|null, word_after: array{start: float, end: float, word: string}|null, candidate_anchors?: list<array{start: float, end: float, word: string}>}|null
     */
    private function cueBoundaryPause(array $words, array $window, float $original, string $edge, ?string $closingLine = null): ?array
    {
        $isStart = $edge === 'start';
        // A cue touching the edge from the other side shares the boundary: its words may belong
        // to this output too (949's "thank you Mark"), so only the largest pause can place it.
        // An end on a line that closes a sentence keeps that sentence and none of the next line:
        // the largest pause there sat mid-sentence (1286's "and | preach", canary 13 listening).
        // Before a bare hymn number, K16 can name an unpunctuated final phrase to keep whole.
        $closing = array_values(array_filter($window['cues'], fn (array $cue): bool => ! $isStart
            && abs($cue['end'] - $original) <= self::CUE_BOUNDARY_TOLERANCE
            && ($this->endsSentence($cue['text']) || ($closingLine !== null
                && $this->normalize($cue['text']) === $this->normalize($closingLine)
                && count(array_filter($window['cues'], static fn (array $next): bool => abs($next['start'] - $original) <= self::CUE_BOUNDARY_TOLERANCE
                    && preg_match('/^\d+$/', trim($next['text'])) === 1)) === 1))));
        if (count($window['cues']) !== 1 && count($closing) !== 1) {
            return null;
        }
        $shared = count($window['cues']) !== 1;
        $cue = $closing[0] ?? $window['cues'][0];
        if (abs(($isStart ? $cue['start'] : $cue['end']) - $original) > self::CUE_BOUNDARY_TOLERANCE) {
            return null;
        }
        $cueTokens = explode(' ', $this->normalize($cue['text']));
        if ($cueTokens === ['']) {
            return null;
        }
        $run = $isStart ? array_slice($cueTokens, 0, self::ANCHOR_RUN) : array_slice($cueTokens, -self::ANCHOR_RUN);
        usort($words, static fn (array $a, array $b): int => $a['start'] <=> $b['start']);
        $tokens = [];
        foreach ($words as $index => $word) {
            foreach (explode(' ', $this->normalize($word['word'])) as $token) {
                if ($token !== '') {
                    $tokens[] = ['token' => $token, 'word' => $index];
                }
            }
        }
        $anchors = [];
        for ($at = 0; $at + count($run) <= count($tokens); $at++) {
            if (array_column(array_slice($tokens, $at, count($run)), 'token') !== $run) {
                continue;
            }
            $index = $tokens[$isStart ? $at : $at + count($run) - 1]['word'];
            if (abs(($isStart ? $words[$index]['start'] : $words[$index]['end']) - $original) <= self::ANCHOR_REACH) {
                $anchors[$index] = true;
            }
        }
        if ($anchors === []) {
            return null;
        }
        ksort($anchors);
        $candidates = [];
        foreach (array_keys($anchors) as $index) {
            $candidates[] = $words[$index];
        }
        // Words are in start order, so the first anchor opens earliest; the closing anchor is the
        // one that ends latest.
        $anchor = $candidates[0];
        foreach ($candidates as $candidate) {
            if (! $isStart && $candidate['end'] > $anchor['end']) {
                $anchor = $candidate;
            }
        }
        // The nearest gap no word is still sounding in: a word overlapping the anchor stays whole.
        $pauses = array_filter($this->pauses($words, $window), static fn (array $pause): bool => $isStart
            ? $pause['end'] <= $anchor['start'] + 0.001 : $pause['start'] >= $anchor['end'] - 0.001);
        // A closing sentence heard twice is no better placed than before; the largest pause keeps
        // it (1105's "Amen. Amen.", ruled right).
        if (($pauses === [] && count($candidates) === 1) || ($shared && count($candidates) > 1)) {
            return null;
        }
        if ($pauses === []) {
            $decision = $this->pause($words, $window, $original, $edge);
        } else {
            $pause = $isStart ? $pauses[array_key_last($pauses)] : $pauses[array_key_first($pauses)];
            $decision = ['time' => max($pause['start'], min($original, $pause['end'])),
                'chosen_pause' => ['start' => $pause['start'], 'end' => $pause['end']],
                'word_before' => $pause['word_before'], 'word_after' => $pause['word_after']];
        }
        // The cut after the latest occurrence at an end, or before the earliest at a start, keeps
        // every one; a sentence heard twice on its own line is then placed, as 1105's is (941's
        // "Amen. Amen." beside its song, K16; 1300's opening "Politicians."). A phrase that is not
        // a whole sentence may be a neighbour's words, so it stays unresolved (F03).
        if (count($candidates) > 1 && ! $this->endsSentence($cue['text'])) {
            $decision['candidate_anchors'] = $candidates;
        }

        return $decision;
    }

    /**
     * Where the edge's words are placed: the cue's own anchor, else the pause nearest an edge
     * between two lines, else the largest pause. One placement for the plan and for the cut the
     * sentence check is asked about (Codex review, 2026-10-08: the two differed between lines).
     *
     * @param  list<array{start: float, end: float, word: string}>  $words
     * @param  array{start: float, end: float, cues: list<array{start: float, end: float, text: string}>, between?: true}  $window
     * @return array{time: float, chosen_pause: array{start: float, end: float}, word_before: array{start: float, end: float, word: string}|null, word_after: array{start: float, end: float, word: string}|null, candidate_anchors?: list<array{start: float, end: float, word: string}>}
     */
    private function wordPause(array $words, array $window, float $original, string $edge, ?string $closingLine = null, bool $untied = false): array
    {
        $decision = $this->cueBoundaryPause($words, $window, $original, $edge)
            ?? (isset($window['between']) ? $this->nearestPause($words, $window, $original, $edge) : $this->pause($words, $window, $original, $edge));

        if ($closingLine !== null && $edge === 'end') {
            $closing = $this->cueBoundaryPause($words, $window, $original, $edge, $closingLine);
            if ($closing !== null && $closing['time'] > $decision['time']) {
                $decision = $closing;
            }
        }

        if ($edge !== 'end' || isset($decision['candidate_anchors'])) {
            return $decision;
        }
        $decision = $this->atSentenceEnd($words, $window, $original, $decision);

        return $closingLine === null || ! $untied ? $decision : $this->beforeUnfinishedClosingSentence($words, $window, $original, $decision, $closingLine);
    }

    /**
     * An untied K16 end whose line runs on past the sermon's sentence into the start of the next stops at
     * the sentence the line closed: "…faithful to the Lord Jesus. Well, we'll pray and then we'll"
     * (1191) and "…in his name amen now it may be that" (952), whose answers re-asked on 12-01 named
     * that line where the earlier answers ended at the sentence. A line that finishes a sentence is
     * left alone, as is the unpunctuated phrase K16 keeps before a bare hymn number (1216), and an
     * end with no sentence end heard before it in the decode. A tied answer's line runs on into the
     * introduction K16 keeps (1111, 1198), so its end is not stepped back.
     *
     * @param  list<array{start: float, end: float, word: string}>  $words
     * @param  array{start: float, end: float, cues: list<array{start: float, end: float, text: string}>}  $window
     * @param  array{time: float, chosen_pause: array{start: float, end: float}, word_before: array{start: float, end: float, word: string}|null, word_after: array{start: float, end: float, word: string}|null}  $decision
     * @return array{time: float, chosen_pause: array{start: float, end: float}, word_before: array{start: float, end: float, word: string}|null, word_after: array{start: float, end: float, word: string}|null}
     */
    private function beforeUnfinishedClosingSentence(array $words, array $window, float $original, array $decision, string $closingLine): array
    {
        $before = $decision['word_before'];
        if ($before === null || $this->endsSentence($before['word']) || $this->endsSentence($closingLine)) {
            return $decision;
        }
        foreach ($window['cues'] as $next) {
            if (abs($next['start'] - $original) <= self::CUE_BOUNDARY_TOLERANCE && preg_match('/^\d+$/', trim($next['text'])) === 1) {
                return $decision;
            }
        }
        $sentenceEnds = array_values(array_filter($this->pauses($words, $window), fn (array $pause): bool => $pause['word_before'] !== null
            && $this->endsSentence($pause['word_before']['word']) && $pause['start'] < $decision['time'] - self::CUE_BOUNDARY_TOLERANCE));
        $pause = $sentenceEnds === [] ? null : $sentenceEnds[array_key_last($sentenceEnds)];

        return $pause === null ? $decision : ['time' => $pause['start'], 'chosen_pause' => ['start' => $pause['start'], 'end' => $pause['end']],
            'word_before' => $pause['word_before'], 'word_after' => $pause['word_after']];
    }

    /**
     * An end the pause rule moved into the middle of a sentence stops instead at the sentence end
     * it passed, the one nearest where detection put it. The largest pause moved full-pass endings
     * inward past a closing "did?" ("Adoniram Judson | did?") or "shall we?" ("as | God's people"),
     * ruled "sentence cut off" (operator listening, 2026-10-12). A cut before every word of the
     * window drops them on purpose ("Thank you."), and an end is never carried past where either
     * detection or the pause put it: a later sentence end may be the next speaker's.
     *
     * @param  list<array{start: float, end: float, word: string}>  $words
     * @param  array{start: float, end: float, cues: list<array{start: float, end: float, text: string}>}  $window
     * @param  array{time: float, chosen_pause: array{start: float, end: float}, word_before: array{start: float, end: float, word: string}|null, word_after: array{start: float, end: float, word: string}|null, candidate_anchors?: list<array{start: float, end: float, word: string}>}  $decision
     * @return array{time: float, chosen_pause: array{start: float, end: float}, word_before: array{start: float, end: float, word: string}|null, word_after: array{start: float, end: float, word: string}|null, candidate_anchors?: list<array{start: float, end: float, word: string}>}
     */
    private function atSentenceEnd(array $words, array $window, float $original, array $decision): array
    {
        $before = $decision['word_before'];

        if ($before === null || $this->endsSentence($before['word'])) {
            return $decision;
        }

        [$from, $to] = [min($original, $decision['time']) - self::CUE_BOUNDARY_TOLERANCE, max($original, $decision['time']) + self::CUE_BOUNDARY_TOLERANCE];
        // The word detection's end falls inside is the output's to finish (1335's "did?" decoded past it).
        foreach ($words as $word) {
            if ($word['start'] < $original && $word['end'] > $original) {
                $to = max($to, $word['end'] + self::CUE_BOUNDARY_TOLERANCE);
            }
        }
        $distance = static fn (array $pause): float => abs(max($pause['start'], min($original, $pause['end'])) - $original);
        $sentenceEnds = array_values(array_filter($this->pauses($words, $window), fn (array $pause): bool => $pause['word_before'] !== null
            && $this->endsSentence($pause['word_before']['word']) && $pause['start'] >= $from && $pause['start'] <= $to));
        usort($sentenceEnds, static fn (array $a, array $b): int => $distance($a) <=> $distance($b));
        $pause = $sentenceEnds[0] ?? null;

        if ($pause === null) {
            return $decision;
        }

        // At the sentence's last word; the spoken-end tail then gives it room.
        return ['time' => $pause['start'], 'chosen_pause' => ['start' => $pause['start'], 'end' => $pause['end']],
            'word_before' => $pause['word_before'], 'word_after' => $pause['word_after']];
    }

    /**
     * A start the pause rule moved inward keeps an opening invitation it passed, and never opens inside
     * a sentence (K19, operator 2026-11-06). The largest pause in 1137's window was the closing margin
     * after "Luke chapter 13.", 0.08 s longer than the pause before "Well, do have your Bibles open",
     * so the sermon opened after that invitation (pre-round discovery, 2026-11-05: 87 starts in 84 runs
     * moved inward past decoded words). A start the move left inside a sentence goes back to that
     * sentence's start (1105's "We're taking │ our way", heard better whole). Then each whole sentence
     * the move passed comes back while it is an invitation or the reading's announcement, nearest the
     * cut first; another sentence stays out and stops the walk: the leader's "Thank you, Lisa." (1292)
     * and a handover's reply (1233) were heard as not the reading's (operator, 2026-11-06).
     *
     * A boundary is a pause between a decoded sentence end and a word. The window's opening is not one:
     * recordings that begin mid-speech opened at their first fragment, against starts ruled right
     * there. Dropping the tail of the sentence before the item stands: that tail is no sentence of its
     * own (1214's "Lord."). A start is carried earlier than detection put it only back to an invitation detection cut
     * inside ({@see self::openedOnStraddledInvitation()}).
     *
     * @param  list<array{start: float, end: float, word: string}>  $words
     * @param  array{start: float, end: float, cues: list<array{start: float, end: float, text: string}>}  $window
     * @param  array{time: float, chosen_pause: array{start: float, end: float}, word_before: array{start: float, end: float, word: string}|null, word_after: array{start: float, end: float, word: string}|null, candidate_anchors?: list<array{start: float, end: float, word: string}>}  $decision
     * @return array{time: float, chosen_pause: array{start: float, end: float}, word_before: array{start: float, end: float, word: string}|null, word_after: array{start: float, end: float, word: string}|null, candidate_anchors?: list<array{start: float, end: float, word: string}>}
     */
    private function keptOpeningInvitation(array $words, array $window, float $original, array $decision): array
    {
        if (isset($decision['candidate_anchors']) || $decision['time'] <= $original + self::CUE_BOUNDARY_TOLERANCE) {
            return $decision;
        }

        $placed = static fn (array $pause): float => max($pause['start'], min($original, $pause['end']));
        $boundaries = array_values(array_filter($this->pauses($words, $window), fn (array $pause): bool => $pause['word_after'] !== null
            && $pause['word_before'] !== null && $this->endsSentence($pause['word_before']['word'])
            && $pause['word_after']['end'] - $pause['word_after']['start'] <= self::ANCHOR_REACH
            && $placed($pause) >= $original - 0.001 && $placed($pause) < $decision['time'] - self::CUE_BOUNDARY_TOLERANCE));
        usort($boundaries, static fn (array $a, array $b): int => $placed($b) <=> $placed($a));

        if ($boundaries === []) {
            return $decision;
        }

        $kept = null;
        $until = $decision['time'];
        $before = $decision['word_before'];

        if ($before !== null && ! $this->endsSentence($before['word'])) {
            $kept = array_shift($boundaries);
            $until = $placed($kept);
        }

        foreach ($boundaries as $pause) {
            $sentence = implode('', array_column(array_filter($words, static fn (array $word): bool => ($word['start'] + $word['end']) / 2 >= $placed($pause)
                && ($word['start'] + $word['end']) / 2 < $until), 'word'));

            if (preg_match(self::OPENING_INVITATION, $sentence) !== 1) {
                break;
            }

            $kept = $pause;
            $until = $placed($pause);
        }

        return $kept === null ? $decision : ['time' => $placed($kept), 'chosen_pause' => ['start' => $kept['start'], 'end' => $kept['end']],
            'word_before' => $kept['word_before'], 'word_after' => $kept['word_after']];
    }

    /**
     * A recording that opens part-way through a sentence does not open the output there: the start goes to the end of
     * that sentence, {@see self::FIRST_WORD_LEAD} before the next word. 1101 opened on the leader's "here, Hosea and
     * chapter 8." and, after 14 s of quiet, the reader's own "Hosea chapter 8, and we're going to read the whole chapter"
     * (operator 12-01: the first word is halfway through a sentence). The transcript's line says where that sentence
     * ends (operator 12-01, over the decode's "here."), found among the decoded words by its closing run. Only at the
     * recording's opening, and only on a line that opens lower-case and closes a sentence; a start is never moved earlier.
     * A sentence that announces the reading stays unless the next sentence names its book again (K19: dropping the
     * reading's announcement is a defect; 999's "to 1 Timothy chapter 1." is its only one, 1105's Hosea is said again).
     * J2's sentence start may still carry it back where the wider decode hears a pause before the opening words (1063).
     *
     * @param  list<array{start: float, end: float, word: string}>  $words
     * @param  array{start: float, end: float, cues: list<array{start: float, end: float, text: string}>}  $window
     * @param  list<array{start: float, end: float, text: string}>  $cues
     * @param  array{time: float, chosen_pause: array{start: float, end: float}, word_before: array{start: float, end: float, word: string}|null, word_after: array{start: float, end: float, word: string}|null, candidate_anchors?: list<array{start: float, end: float, word: string}>}  $decision
     * @return array{time: float, chosen_pause: array{start: float, end: float}, word_before: array{start: float, end: float, word: string}|null, word_after: array{start: float, end: float, word: string}|null, candidate_anchors?: list<array{start: float, end: float, word: string}>}
     */
    private function afterOpeningSentenceTail(array $words, array $window, array $cues, float $original, array $decision): array
    {
        if ($original > self::CUE_BOUNDARY_TOLERANCE || isset($decision['candidate_anchors'])) {
            return $decision;
        }
        $line = array_find($window['cues'], static fn (array $cue): bool => $cue['start'] <= $original + self::CUE_BOUNDARY_TOLERANCE);
        if ($line === null || preg_match('/^\s*\p{Ll}/u', $line['text']) !== 1 || preg_match('/^(.*?[.!?])(?=\s|$)/u', $line['text'], $sentence) !== 1) {
            return $decision;
        }
        if (preg_match(self::OPENING_INVITATION, $sentence[1]) === 1 || preg_match(self::BIBLE_BOOK, $sentence[1]) === 1) {
            preg_match_all(self::BIBLE_BOOK, $sentence[1], $named);
            $next = substr($line['text'], strlen($sentence[1]));
            foreach ($cues as $cue) {
                if (preg_match('/[.!?]/u', $next) === 1) {
                    break;
                }
                if ($cue['start'] >= $line['end'] - self::CUE_BOUNDARY_TOLERANCE) {
                    $next .= ' '.$cue['text'];
                }
            }
            preg_match_all(self::BIBLE_BOOK, $next, $again);
            $again = array_map(strtolower(...), $again[1]);
            if (! array_any($named[1], static fn (string $book): bool => in_array(strtolower($book), $again, true))) {
                return $this->atClosingReference($sentence[1], $words, $window, $decision);
            }
        }
        // The sentence may say its closing words more than once (1166's "to Psalm 85, Psalm 85."): its end is their last.
        $run = array_slice(explode(' ', $this->normalize($sentence[1])), -2);
        $closing = $this->sayingOf($words, $run, $this->timesSaid($sentence[1], $run), last: true);
        $pause = $closing === null ? null : array_find($this->pauses($words, $window), static fn (array $pause): bool => $pause['word_before'] !== null
            && abs($pause['word_before']['end'] - $closing['end']) <= 0.001);
        // Nothing decoded after it in the window: where the sentence closes its line, the transcript's next line says where
        // speech resumes (1166's reader, 21.8); a line that runs on has words the decode missed, so the start stays.
        $closesLine = trim(substr($line['text'], strlen($sentence[1]))) === '';
        $resumes = $pause['word_after']['start']
            ?? ($closesLine ? array_find($cues, static fn (array $cue): bool => $cue['start'] >= $line['end'] - self::CUE_BOUNDARY_TOLERANCE)['start'] ?? null : null);
        if ($pause === null || $resumes === null) {
            return $decision;
        }
        $time = max((float) $pause['start'], (float) $resumes - self::FIRST_WORD_LEAD);

        return $time <= $decision['time'] ? $decision : ['time' => $time, 'chosen_pause' => ['start' => $pause['start'], 'end' => $pause['end']],
            'word_before' => $pause['word_before'], 'word_after' => $pause['word_after']];
    }

    /**
     * The reading's only announcement, clipped by the recording's opening, opens on its last comma clause where that is
     * the bare reference: 1157's "to 2 Chronicles, 2 Chronicles chapter 30." opens on "2 Chronicles chapter 30."
     * (operator 12-01: a clipped sentence is never ideal, but one whole reference beats both losing it and keeping
     * "to"). Otherwise the clipped announcement stays whole.
     *
     * @param  list<array{start: float, end: float, word: string}>  $words
     * @param  array{start: float, end: float, cues: list<array{start: float, end: float, text: string}>}  $window
     * @param  array{time: float, chosen_pause: array{start: float, end: float}, word_before: array{start: float, end: float, word: string}|null, word_after: array{start: float, end: float, word: string}|null, candidate_anchors?: list<array{start: float, end: float, word: string}>}  $decision
     * @return array{time: float, chosen_pause: array{start: float, end: float}, word_before: array{start: float, end: float, word: string}|null, word_after: array{start: float, end: float, word: string}|null, candidate_anchors?: list<array{start: float, end: float, word: string}>}
     */
    private function atClosingReference(string $sentence, array $words, array $window, array $decision): array
    {
        $comma = strrpos($sentence, ',');
        $clause = $comma === false ? '' : trim(substr($sentence, $comma + 1));
        if ($clause === '' || preg_match(self::BARE_REFERENCE, $clause) !== 1) {
            return $decision;
        }
        $run = array_slice(explode(' ', $this->normalize($clause)), 0, 2);
        $first = $this->sayingOf($words, $run, $this->timesSaid($sentence, $run), last: false);
        $pause = $first === null ? null : array_find($this->pauses($words, $window), static fn (array $pause): bool => $pause['word_after'] !== null
            && abs($pause['word_after']['start'] - $first['start']) <= 0.001);
        if ($pause === null) {
            return $decision;
        }
        $time = max((float) $pause['start'], (float) $first['start'] - self::FIRST_WORD_LEAD);

        return $time <= $decision['time'] ? $decision : ['time' => $time, 'chosen_pause' => ['start' => $pause['start'], 'end' => $pause['end']],
            'word_before' => $pause['word_before'], 'word_after' => $pause['word_after']];
    }

    /**
     * How many times a run of normalised words is said in a text.
     *
     * @param  list<string>  $run
     */
    private function timesSaid(string $text, array $run): int
    {
        $said = explode(' ', $this->normalize($text));
        $times = 0;
        for ($at = 0; $at + count($run) <= count($said); $at++) {
            $times += array_slice($said, $at, count($run)) === $run ? 1 : 0;
        }

        return $times;
    }

    /**
     * The decoded word that opens (or, with `last`, closes) the n-th saying of a run of normalised words, if heard that often.
     *
     * @param  list<array{start: float, end: float, word: string}>  $words
     * @param  list<string>  $run
     * @return array{start: float, end: float, word: string}|null
     */
    private function sayingOf(array $words, array $run, int $times, bool $last): ?array
    {
        usort($words, static fn (array $a, array $b): int => $a['start'] <=> $b['start']);
        $tokens = [];
        foreach ($words as $index => $word) {
            foreach (explode(' ', $this->normalize($word['word'])) as $token) {
                if ($token !== '') {
                    $tokens[] = ['token' => $token, 'word' => $index];
                }
            }
        }
        for ($at = 0; $run !== [] && $at + count($run) <= count($tokens); $at++) {
            if (array_column(array_slice($tokens, $at, count($run)), 'token') === $run && --$times === 0) {
                return $words[$tokens[$last ? $at + count($run) - 1 : $at]['word']];
            }
        }

        return null;
    }

    /**
     * A start detection cut inside an invitation or the reading's announcement opens on that sentence's start, earlier
     * than detection, where it stayed at detection or moved only to that sentence's end: 1308 lost "Colossians chapter
     * 4, starting to read at verse 2.", 1339 "Genesis chapter 37 verses 1 to 11.", and 1250's join opened inside the
     * preacher's handover; each was heard better whole (operator, "Opening Invitations", 2026-11-06). The sentence
     * begins at a sentence boundary or after the window's quiet opening, at least {@see self::OPENING_MARGIN_PAUSE} with
     * no word decoded (1308's). A window clipped onto the line before it, as 1354's song cue, or opening with the
     * recording has no such margin. Never across music: 1154's hard cut from a song into the middle of its reading's
     * introduction was heard worse than dropping that part sentence (K18 page, 2026-11-06), and without a timeline
     * nothing shows the stretch is not music.
     *
     * @param  list<array{start: float, end: float, word: string}>  $words
     * @param  array{start: float, end: float, cues: list<array{start: float, end: float, text: string}>}  $window
     * @param  array{time: float, chosen_pause: array{start: float, end: float}, word_before: array{start: float, end: float, word: string}|null, word_after: array{start: float, end: float, word: string}|null, candidate_anchors?: list<array{start: float, end: float, word: string}>}  $decision
     * @return array{time: float, chosen_pause: array{start: float, end: float}, word_before: array{start: float, end: float, word: string}|null, word_after: array{start: float, end: float, word: string}|null, candidate_anchors?: list<array{start: float, end: float, word: string}>}
     */
    private function openedOnStraddledInvitation(MediaProcessingLog $log, array $words, array $window, float $original, array $decision): array
    {
        if (isset($decision['candidate_anchors'])) {
            return $decision;
        }

        $placed = static fn (array $pause): float => max($pause['start'], min($original, $pause['end']));
        $endsSentence = fn (array $pause): bool => $pause['word_before'] !== null && $this->endsSentence($pause['word_before']['word']);
        $quietOpening = static fn (array $pause): bool => $pause['word_before'] === null && $pause['length'] >= self::OPENING_MARGIN_PAUSE && $window['start'] > 0.0;
        $pauses = $this->pauses($words, $window);
        $before = array_values(array_filter($pauses, static fn (array $pause): bool => $pause['word_after'] !== null
            && $pause['word_after']['end'] - $pause['word_after']['start'] <= self::ANCHOR_REACH
            && ($endsSentence($pause) || $quietOpening($pause)) && $placed($pause) < $original - 0.001));
        $after = array_filter($pauses, static fn (array $pause): bool => $endsSentence($pause) && $placed($pause) >= $original - 0.001);

        if ($before === []) {
            return $decision;
        }

        usort($before, static fn (array $a, array $b): int => $placed($b) <=> $placed($a));
        $from = $placed($before[0]);
        $until = $after === [] ? INF : min(array_map($placed, $after));

        if (abs($decision['time'] - $original) > self::CUE_BOUNDARY_TOLERANCE && abs($decision['time'] - $until) > self::CUE_BOUNDARY_TOLERANCE) {
            return $decision;
        }

        $sentence = array_filter($words, static fn (array $word): bool => ($word['start'] + $word['end']) / 2 >= $from && ($word['start'] + $word['end']) / 2 < $until);

        if (! array_any($sentence, static fn (array $word): bool => ($word['start'] + $word['end']) / 2 < $original)
            || preg_match(self::OPENING_INVITATION, implode('', array_column($sentence, 'word'))) !== 1) {
            return $decision;
        }

        $timeline = $this->timeline($log);

        if ($timeline === null || $timeline->musicShare($from, $original) >= 0.5) {
            return $decision;
        }

        return ['time' => $from, 'chosen_pause' => ['start' => $before[0]['start'], 'end' => $before[0]['end']],
            'word_before' => $before[0]['word_before'], 'word_after' => $before[0]['word_after']];
    }

    /**
     * A spoken end that stops inside a sentence goes on to that sentence's stop. Whisper splits its
     * cues by time, not grammar, and a word pause at a cue boundary can fall mid-sentence: 1218's
     * reading ended "…may be in you and ‖ that your joy may be complete.", and 1111 §1928's talk
     * on "which is good ‖ not good.", 1005 §1237's on "Well, let's ‖ sing again." (Codex transcript
     * audit; each heard better finished, operator 12-04). The sentence check is asked only
     * between two spoken items, and {@see self::atWideSentenceStop()} only takes an end moved
     * inward, so an end left where detection put it, or moved out, had no guard.
     *
     * The end must sit between a word that closes no sentence and a lower-case word, and the wide
     * decode must hear no stop at the cut ("his word. ‖ let's" is two sentences with the decode's
     * case lost). The stop is the wide decode's, confirmed by the cues, or failing that the end of the
     * sentence's closing cue. With no stop, it stands.
     *
     * @param  list<array{start: float, end: float, text: string}>  $cues
     * @param  list<array{start: float, end: float, word: string}>  $words
     * @param  array<string, mixed>  $decision
     * @return array<string, mixed>
     */
    private function onToSentenceStop(MediaProcessingLog $log, array $cues, array $words, float $original, array $decision): array
    {
        // A sentence still running where the sermon starts is the sermon's, which opens there: 1204's
        // reading ran 12 s on, through "So we turn to this second letter…" (operator, 12-05).
        if ($this->sermonStartsAt($log, $original)) {
            return $decision;
        }
        $continued = $this->sentenceStopAfter($log, $cues, $words, $original, $decision);
        if ($continued === $decision) {
            return $decision;
        }
        // Words heard over music past the cut are lyrics, not the speaker's sentence (982 §1060).
        $timeline = $this->timeline($log);

        return $timeline !== null && $timeline->musicShare((float) $decision['time'], (float) $continued['time']) >= 0.5 ? $decision : $continued;
    }

    private function sermonStartsAt(MediaProcessingLog $log, float $time): bool
    {
        return $log->serviceSections()->where('section_type', ServiceSectionType::Sermon->value)
            ->whereBetween('start_time', [$time - 0.001, $time + 0.001])->exists();
    }

    /**
     * @param  list<array{start: float, end: float, text: string}>  $cues
     * @param  list<array{start: float, end: float, word: string}>  $words
     * @param  array<string, mixed>  $decision
     * @return array<string, mixed>
     */
    private function sentenceStopAfter(MediaProcessingLog $log, array $cues, array $words, float $original, array $decision): array
    {
        $before = $decision['word_before'] ?? null;
        $after = $decision['word_after'] ?? null;
        $cut = (float) $decision['time'];

        if (isset($decision['candidate_anchors']) || $cut < $original - self::CUE_BOUNDARY_TOLERANCE
            || ! is_array($before) || $this->endsSentence((string) $before['word'])
            || ! is_array($after) || preg_match('/^\p{Ll}/u', trim((string) $after['word'])) !== 1) {
            return $decision;
        }
        // The cut must be inside a cue that also holds the word before it. A cut the cues put between
        // two lines is between sentences, whatever words the decoder smeared across it: 1247's "Amen. ‖
        // Well, let's turn to God's word", 1256's "…sing again. ‖ And we're going to" (operator, 12-04),
        // and 1283's "…over all the earth. ‖ Thank you.", whose smeared "Thank" began 0.85 s before
        // its cue (heard right where it stood, 12-04).
        $spoken = array_values(array_filter($cues, static fn (array $cue): bool => TranscriptCueEvidence::hasWords($cue)));
        $holding = null;
        foreach ($spoken as $index => $cue) {
            if ($cue['start'] < (float) $before['start'] + self::CUE_BOUNDARY_TOLERANCE && $cue['end'] > $cut + self::CUE_BOUNDARY_TOLERANCE) {
                $holding = $index;
                break;
            }
        }
        if ($holding === null) {
            return $decision;
        }
        // The sentence is the one the cues put the cut in: its stop is in the holding cue or, where that
        // cue ends without one, in the next ("…to Ecclesi ‖ astes chapter 3.", 1147). The cues bound the
        // search; there is no time limit (E28).
        $hasStop = static fn (array $cue): bool => preg_match('/[.!?]/u', $cue['text']) === 1;
        $closing = $hasStop($spoken[$holding]) ? $spoken[$holding] : (isset($spoken[$holding + 1]) && $hasStop($spoken[$holding + 1]) ? $spoken[$holding + 1] : null);
        if ($closing === null) {
            return $decision;
        }
        $bound = (float) $closing['end'] + self::CUE_BOUNDARY_TOLERANCE;

        $evidence = app(OutputEdgeWordTimings::class);
        $window = $evidence->window($cues, $original, $log->duration, $log);
        $wide = [];
        if ($window !== null && isset($window['window_rule'])) {
            try {
                $wide = $evidence->read($log, $window)['words'];
            } catch (OutputEdgeTimingsMissing) {
                $wide = [];
            }
        }

        $atCut = null;
        foreach ($wide as $word) {
            if ($word['end'] >= $cut - self::SENTENCE_STOP_AT_CUT && $word['end'] <= $cut + self::SENTENCE_STOP_AT_CUT
                && ($atCut === null || abs($word['end'] - $cut) < abs($atCut['end'] - $cut))) {
                $atCut = $word;
            }
        }
        if ($atCut !== null && $this->endsSentence($atCut['word'])) {
            return $decision;
        }

        // A wide-decode stop inside a cue that has no stop of its own before its end is the decoder's
        // punctuation, not the speaker's: 1147's "Ecclesiastes?" fell inside "astes chapter 3." (12-04).
        $confirmed = function (float $time) use ($spoken): bool {
            foreach ($spoken as $cue) {
                if ($cue['start'] < $time - self::CUE_BOUNDARY_TOLERANCE && $cue['end'] > $time + self::CUE_BOUNDARY_TOLERANCE) {
                    return preg_match('/[.!?]/u', (string) mb_substr(trim($cue['text']), 0, -1)) === 1;
                }
            }

            return true;
        };
        $ahead = array_filter($wide, static fn (array $word): bool => $word['end'] > $cut + self::CUE_BOUNDARY_TOLERANCE && $word['end'] <= $bound);
        foreach ($ahead as $index => $word) {
            if ($this->endsSentence($word['word']) && $confirmed((float) $word['end'])) {
                $next = $wide[$index + 1] ?? null;

                return ['time' => $word['end'], 'chosen_pause' => ['start' => $word['end'], 'end' => max($word['end'], $next['start'] ?? $bound)],
                    'word_before' => $word, 'word_after' => $next, 'continued_sentence' => ['from' => $cut, 'source' => 'wide']];
            }
        }
        if (array_any($ahead, fn (array $word): bool => preg_match('/[,;:]/u', $word['word']) === 1
            || ($this->endsSentence($word['word']) && $confirmed((float) $word['end'])))) {
            // The wide decode punctuates here and heard no stop: no cue overrules it.
            return $decision;
        }

        if (! $this->endsSentence($closing['text'])) {
            return $decision;
        }
        $inSentence = array_values(array_filter($words, static fn (array $word): bool => $word['start'] >= $cut && $word['start'] < $closing['end']));
        if ($inSentence === []) {
            return $decision;
        }
        $last = $inSentence[array_key_last($inSentence)];
        // The end must close the sentence. Where the timing decode's last word in it is not the stop, the
        // decode dropped the sentence's tail and the closing cue's end is the stop: 1147's decode ended on
        // "Ecclesiastes?", a stop the cues do not confirm, and never heard "chapter 3.", which the operator
        // ruled the reading keeps (12-05).
        if (! $this->endsSentence((string) $last['word']) || ! $confirmed((float) $last['end'])) {
            $tokens = preg_split('/\s+/u', trim($closing['text'])) ?: [];
            // A cue can close before its last decoded word does (1111's "good" ran 0.48 s past it).
            $last = ['start' => (float) $closing['start'], 'end' => max((float) $closing['end'], (float) $last['end']), 'word' => ' '.end($tokens)];
        }
        $next = array_values(array_filter($words, static fn (array $word): bool => $word['start'] >= $last['end']))[0] ?? null;

        return ['time' => $last['end'], 'chosen_pause' => ['start' => $last['end'], 'end' => max($last['end'], $next['start'] ?? $bound)],
            'word_before' => $last, 'word_after' => $next, 'continued_sentence' => ['from' => $cut, 'source' => 'cue']];
    }

    /**
     * A spoken start placed after the last word the timing decode heard, inside a cue that goes on
     * with whole sentences that decode dropped, starts after them. 1233's reading started after
     * "I would love that." with "Thank you, Tobias." still to come: the timing decode stopped at
     * "that.", the wide decode and the cue heard the rest of the handover, and the operator ruled
     * the reading starts after it, on "So our scripture reading…" (11-06).
     *
     * The cut must follow a word that closes a sentence with no decoded word after it, inside a cue
     * that goes on past it; the wide decode's words there must end on a sentence stop, and the start
     * goes to the wide decode's next word. Anything less and the cut stands.
     *
     * @param  list<array{start: float, end: float, text: string}>  $cues
     * @param  array<string, mixed>  $decision
     * @return array<string, mixed>
     */
    private function afterDroppedSentence(MediaProcessingLog $log, array $cues, float $original, array $decision): array
    {
        $before = $decision['word_before'] ?? null;
        $cut = (float) $decision['time'];

        if (isset($decision['candidate_anchors']) || ($decision['word_after'] ?? null) !== null
            || ! is_array($before) || ! $this->endsSentence((string) $before['word'])) {
            return $decision;
        }
        $cue = array_values(array_filter($cues, static fn (array $cue): bool => TranscriptCueEvidence::hasWords($cue)
            && $cue['start'] < $cut - self::CUE_BOUNDARY_TOLERANCE && $cue['end'] > $cut + self::CUE_BOUNDARY_TOLERANCE))[0] ?? null;
        if ($cue === null) {
            return $decision;
        }

        $evidence = app(OutputEdgeWordTimings::class);
        $window = $evidence->window($cues, $original, $log->duration, $log);
        if ($window === null || ! isset($window['window_rule'])) {
            return $decision;
        }
        try {
            $wide = $evidence->read($log, $window)['words'];
        } catch (OutputEdgeTimingsMissing) {
            return $decision;
        }

        $dropped = array_values(array_filter($wide, static fn (array $word): bool => $word['start'] >= $cut - self::CUE_BOUNDARY_TOLERANCE
            && $word['start'] < $cue['end']));
        if ($dropped === [] || ! $this->endsSentence($dropped[array_key_last($dropped)]['word'])) {
            return $decision;
        }
        $last = $dropped[array_key_last($dropped)];
        $next = array_values(array_filter($wide, static fn (array $word): bool => $word['start'] >= $last['end']))[0] ?? null;
        if ($next === null) {
            return $decision;
        }

        return ['time' => $next['start'], 'chosen_pause' => ['start' => $last['end'], 'end' => $next['start']],
            'word_before' => $last, 'word_after' => $next,
            'dropped_sentence' => ['from' => $cut, 'words' => trim(implode('', array_column($dropped, 'word')))]];
    }

    private function endsSentence(string $text): bool
    {
        return preg_match('/[.!?][\'"’”)]*$/u', trim($text)) === 1;
    }

    private function normalize(string $text): string
    {
        return trim((string) preg_replace('/[^a-z0-9]+/', ' ', strtolower($text)));
    }

    /** @param list<array{start: float, end: float, word: string}> $words
     * @param  array{start: float, end: float, cues: list<array{start: float, end: float, text: string}>}  $window
     * @return array{time: float, chosen_pause: array{start: float, end: float}, word_before: array{start: float, end: float, word: string}|null, word_after: array{start: float, end: float, word: string}|null}
     */
    private function pause(array $words, array $window, float $original, string $edge): array
    {
        $pauses = $this->pauses($words, $window);
        if ($pauses === []) {
            throw new \RuntimeException('edge_word_timings_invalid: no pause adjacent to edge cues');
        }
        // A word smeared beyond the anchor's reach was not said where the decode puts it, so a
        // cut against it is not where the output starts or ends: the window margin before a 5.7 s
        // "Let's" moved 1273's song start 17 s into the song before (canary 13 listening).
        // Nor does a cut move inward past one, dropping what may be the output's own words: its
        // timing is unknown, not silence (1311 §4876's start jumped 29 s past a smeared "The" and
        // "End"; canary 14). With no pause left, the edge stays where detection put it.
        $smeared = array_values(array_filter($words, static fn (array $word): bool => $word['end'] - $word['start'] > self::ANCHOR_REACH));
        $placed = array_values(array_filter($pauses, static function (array $pause) use ($edge, $original, $smeared): bool {
            $time = max($pause['start'], min($original, $pause['end']));
            [$word, $against] = $edge === 'start' ? [$pause['word_after'], $pause['end']] : [$pause['word_before'], $pause['start']];

            if ($word !== null && abs($time - $against) <= 0.001 && $word['end'] - $word['start'] > self::ANCHOR_REACH) {
                return false;
            }

            $inward = $edge === 'start' ? $time > $original + 0.001 : $time < $original - 0.001;
            [$from, $to] = [min($time, $original), max($time, $original)];

            return ! $inward || ! array_any($smeared, static fn (array $word): bool => $word['start'] >= $from - 0.001 && $word['end'] <= $to + 0.001);
        }));

        if ($placed === []) {
            return ['time' => $original, 'chosen_pause' => ['start' => $original, 'end' => $original], 'word_before' => null, 'word_after' => null];
        }

        // The margin before a window's first word is no place to end a line that closes a sentence: the whole line would go,
        // and 1195's reading lost "they returned to their country by another route." to it. Only where the decode heard the
        // line: 1311's and 1363's smeared one word over it and piled the rest up after its end, and place nothing.
        $closesHere = $edge === 'end' && array_any($window['cues'], fn (array $cue): bool => abs($cue['end'] - $original) <= self::CUE_BOUNDARY_TOLERANCE && $this->endsSentence($cue['text']))
            && array_any($words, static fn (array $word): bool => $word['start'] < $original - self::CUE_BOUNDARY_TOLERANCE && $word['end'] - $word['start'] <= self::ANCHOR_REACH);
        $afterAWord = $closesHere ? array_values(array_filter($placed, static fn (array $pause): bool => $pause['word_before'] !== null)) : [];
        $pauses = $afterAWord === [] ? $placed : $afterAWord;
        $distance = static fn (array $pause): float => abs(max($pause['start'], min($original, $pause['end'])) - $original);
        usort($pauses, static fn (array $a, array $b): int => ($b['length'] <=> $a['length']) ?: $distance($a) <=> $distance($b));
        // With no gap long enough to be observed, the largest is noise: the edge stays nearest
        // where it was (1273's contiguous words after its smeared opening).
        if ($pauses[0]['length'] < self::OBSERVED_GAP - 0.001) {
            usort($pauses, static fn (array $a, array $b): int => $distance($a) <=> $distance($b));
        }
        $pause = $pauses[0];

        return ['time' => max($pause['start'], min($original, $pause['end'])),
            'chosen_pause' => ['start' => $pause['start'], 'end' => $pause['end']],
            'word_before' => $pause['word_before'], 'word_after' => $pause['word_after']];
    }

    /**
     * Gaps in the window that no word is sounding in, in time order. The frontier is the latest
     * end of every word so far, so a gap after a short word inside a longer one is not a pause.
     *
     * @param  list<array{start: float, end: float, word: string}>  $words
     * @param  array{start: float, end: float}  $window
     * @return list<array{start: float, end: float, length: float, word_before: array{start: float, end: float, word: string, smeared?: bool}|null, word_after: array{start: float, end: float, word: string, smeared?: bool}|null}>
     */
    private function pauses(array $words, array $window): array
    {
        usort($words, static fn (array $a, array $b): int => $a['start'] <=> $b['start']);
        $pauses = [];
        $left = null;
        $frontier = $window['start'];
        foreach ([...$words, null] as $right) {
            $end = $right['start'] ?? $window['end'];
            // A decode can end its last word a float's width past the window (1292's "old." at
            // 1506.0000000000002 in a window to 1506): that is no word sounding beyond it.
            if ($end >= $frontier - 0.001) {
                $pauses[] = ['start' => min($frontier, $end), 'end' => $end, 'length' => max(0.0, $end - $frontier), 'word_before' => $left, 'word_after' => $right];
            }
            if ($right !== null && $right['end'] >= $frontier) {
                $frontier = $right['end'];
                $left = $right;
            }
        }

        return $pauses;
    }

    /** @param list<array{start: float, end: float, word: string}> $words
     * @param  list<array{start: float, end: float, text: string}>  $cues
     */
    private function disagrees(array $words, array $cues): bool
    {
        $normalize = $this->normalize(...);
        $inCue = array_filter($words, static function (array $word) use ($cues): bool {
            foreach ($cues as $cue) {
                if ($word['start'] < $cue['end'] && $word['end'] > $cue['start']) {
                    return true;
                }
            }

            return false;
        });

        return $normalize(implode(' ', array_column($inCue, 'word'))) !== $normalize(implode(' ', array_column($cues, 'text')));
    }
}
