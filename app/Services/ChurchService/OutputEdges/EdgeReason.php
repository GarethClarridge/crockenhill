<?php

declare(strict_types=1);

namespace App\Services\ChurchService\OutputEdges;

use App\Services\ChurchService\DependentSongOpening;
use App\Services\ChurchService\OutputEdgeAnswers;
use App\Services\ChurchService\OutputEdges\SongEnds\SongEnding;
use App\Services\ChurchService\OutputEdges\WordEdges\SplitJoin;
use App\Services\ChurchService\SongEndOutro;
use App\Services\ChurchService\SongEndSpeechOnset;
use App\Services\ChurchService\SongMusicEdges;
use App\Services\ChurchService\SongStartGap;
use App\Services\ChurchService\SongTailSpeechOnset;
use App\Services\Media\Audio\LeadingQuietAssessment;

/**
 * Why an output's edge is where it is, as a plan's `cue_edge_widening` records it. The values are stored on runs and
 * sections, and an operator's answer to a refused edge is bound to one, so none may change.
 */
enum EdgeReason: string
{
    /** The edge sits in a pause between two decoded words. */
    case WordPause = 'word_pause';

    /** A part's first line was stretched over a gap with no voice, so it starts just before the first denoised speech. */
    case DenoisedOpening = 'denoised_opening';

    /** A line that only tells people to sit is left out, and the part starts in the pause after it. */
    case AfterSeating = 'after_seating';

    /** A prayer response or an invitation to the reader ends before the reading itself. */
    case AfterHandover = 'after_handover';

    /** The opening reading lost its start to the feed, so the part starts at the next whole reading. */
    case IntactReading = 'intact_reading';

    /** No word was decoded at the edge, so every transcript line it falls inside is kept whole. */
    case NoWordsWholeCue = 'no_words_whole_cue';

    /** The decoder heard words but could not time them reliably. */
    case UnusableWordTimes = 'unusable_word_times';

    /**
     * The audit reason for an edge on a cue boundary whose opening or closing run is heard more
     * than once within reach: the words cannot say which occurrence the cue starts or ends with.
     */
    case AmbiguousCueAnchor = 'ambiguous_cue_anchor';

    /** The sentence check's answer moved the edge. */
    case SentenceCheck = 'sentence_check';

    /** The audit reason of an edge of a split join ({@see SplitJoin::splitEdgeFrom()}). */
    case SplitJoinEdge = 'split_join_edge';

    /** An edge left in a muted feed, moved to the sound. */
    case DeadFeed = 'dead_feed';

    /** An end past the recording's, brought back to it. */
    case SourceEnd = 'source_end';

    /** A song's start moved past the end of the sentence spoken before it. */
    case SongStartSentence = 'song_start_sentence';

    /** A song's opening reviewed for a linking announcement ({@see DependentSongOpening}). */
    case SongStartDependent = 'song_start_dependent';

    /** A song's start moved past digital silence. */
    case SongStartDigitalSilence = 'song_start_digital_silence';

    /** A song's start at music that plays before the cut the other rules placed ({@see SongMusicEdges}). */
    case SongStartMusicIntroduction = 'song_start_music_introduction';

    /** A song's start moved on to its first music, with nobody talking before it. */
    case SongStartBeforeAnyMusic = 'song_start_before_any_music';

    /** A song's start moved on to its first music, past talking. */
    case SongStartAfterTalking = 'song_start_after_talking';

    /** The start was on the music already, but partway through the last word before it ({@see SongStartGap}). */
    case SongStartAfterLastWord = 'song_start_after_last_word';

    /** A song that ends at a second of silence. */
    case SongEndSilence = 'song_end_silence';

    /** A song that ends where speech is heard to start. */
    case SongEndSpeech = 'song_end_speech';

    /**
     * The audit reason for a song end with nothing to say where speech after it starts: no heard
     * word, cue or classifier window before the reach. Whether the cut is right is a question, so
     * a consumer must not execute the plan unasked.
     */
    case SongEndUnresolved = 'song_end_onset_unresolved';

    /**
     * The audit reason for a song end at speech whose onset the evidence cannot establish (canary
     * 12, B1): its opening words are not heard, or only the cue or the classifier says where the
     * speech starts. Canary 13 refused 23 of 92 song ends this way. Its sound fades out instead
     * (operator, 2026-10-07): any unidentified words at the cut fade with the song, which sounds
     * deliberate, so the cut is no longer a question.
     */
    case SongEndFade = 'song_end_fade';

    /**
     * The audit reason for a song end where speech starts over its last music: the end is the
     * speech's first transcript line, and the music under it fades.
     */
    case SongEndSpeechOverMusic = 'song_end_speech_over_music';

    /** Overlapping aligned decodes agree where the speech after a song starts ({@see SongEndSpeechOnset}). */
    case SongEndAgreedSpeechOnset = 'song_end_agreed_speech_onset';

    /** Overlapping decodes of a song's tail agree where speech starts in it ({@see SongTailSpeechOnset}). */
    case SongEndTailSpeechOnset = 'song_end_tail_speech_onset';

    /**
     * The audit reason for a song faded into speech no decodes agree on, whose outro the separated
     * voice track finds dying away before the talking ({@see SongEndOutro::endingFromTheVoiceTrack()}).
     * Like {@see self::SongEndAgreedSpeechOnset}, it keeps the cut it replaced.
     */
    case SongEndVoiceTrackTalking = 'song_end_voice_track_talking';

    /** A song's end moved on while its music plays past the cut ({@see SongMusicEdges}). */
    case SongEndMusicPlaysOn = 'song_end_music_plays_on';

    /** A song's end moved on to where its last note stopped, or to the talking over it. */
    case SongEndLastNote = 'song_end_last_note';

    /** A song's end moved back to where its music stopped. */
    case SongEndNoMusicLeft = 'song_end_no_music_left';

    /** Two songs run together, and the change is at the quietest second. */
    case SongChangeDip = 'song_change_dip';

    /** A spoken start moved past the sound of the song before it. */
    case AfterSongSound = 'after_song_sound';

    /** The audit reason for a spoken start moved back to the first word of its sentence (J2). */
    case SpokenStartSentence = 'spoken_start_sentence';

    /**
     * The audit reason for a spoken start that is not at the start of a sentence, with none to be
     * found within reach, or only inside music: where to start is asked (J2).
     */
    case SpokenStartUnresolved = 'spoken_start_sentence_unresolved';

    /** The audit reason for a spoken start moved on to its first heard word, past silence or a smeared lead-in (J3). */
    case SpokenStartFirstWord = 'spoken_start_first_word';

    /** A start taken off a first word the decoder timed at its window's start, over the sound of the item before. */
    case SpokenStartOffWindowStart = 'spoken_start_off_window_start';

    /** A start moved on past the last note of a song it opened on. */
    case SpokenStartAfterLastNote = 'spoken_start_after_last_note';

    /** A start moved back over a transcript line, or part of one, the word times had dropped. */
    case SpokenStartAudibleCue = 'spoken_start_audible_cue';

    /** A start put back at the recording's opening, whose first sentence it had been moved into. */
    case RecordingJoinsSentence = 'recording_joins_sentence';

    /** A talk's start moved over a long opening silence ({@see LeadingQuietAssessment}). */
    case TalkLeadingQuiet = 'talk_leading_quiet';

    /**
     * The audit reason for a sermon end beside a song whose last spoken line leaves its thought
     * unfinished, where nothing shows the next line is speech: whether to cut there is asked.
     */
    case SpokenEndUnresolved = 'spoken_end_thought_unresolved';

    /**
     * The audit reason for a cut widened over speech recovery left without words (F11): it goes
     * into both outputs bordering it (operator, 2026-10-06), since no edge rule can place it.
     */
    case UnresolvedInterval = 'unresolved_interval_in_both';

    /** The audit reason for a refused edge an operator has answered; its old reason is kept. */
    case OperatorAnsweredEdge = 'operator_answered_edge';

    /** The audit reason for an output edge the operator set by ear ({@see OutputEdgeAnswers}); the planner's own is kept. */
    case OperatorSetEdge = 'operator_set_edge';

    /** The audit reason for an operator's edge the plan cannot apply: the planner's edge stands, and the plan is invalid. */
    case OperatorEdgeRefused = 'operator_edge_refused';

    /**
     * The reason a stored entry, or a rule's decision, gives; null when it gives none.
     *
     * @param  array<string, mixed>|null  $entry
     */
    public static function of(?array $entry): ?self
    {
        $reason = $entry['reason'] ?? null;

        return is_string($reason) ? self::tryFrom($reason) : null;
    }

    /**
     * Whether the planner could not place the edge, so that the cut is a question for the operator and the plan must
     * not be executed unasked.
     */
    public function isUnresolved(): bool
    {
        return in_array($this, [self::UnusableWordTimes, self::AmbiguousCueAnchor, self::SongEndUnresolved, self::SpokenEndUnresolved, self::SpokenStartUnresolved], true);
    }

    /** Whether it moves a song's end past a cut while the next item keeps that cut ({@see SongEnding::cutBeforeTheMove()}). */
    public function endsPastTheCut(): bool
    {
        return in_array($this, [self::SongEndAgreedSpeechOnset, self::SongEndVoiceTrackTalking], true);
    }

    /** Whether the next item may start where the song ends: its end was placed by silence, by speech, or by the fade into speech. */
    public function placesTheNextItem(): bool
    {
        return in_array($this, [self::SongEndSilence, self::SongEndSpeech, self::SongEndFade, self::SongEndSpeechOverMusic], true);
    }

    /** Whether a song ends at speech with its sound faded out: the ends overlapping decodes and the separated voice may still move. */
    public function fadesIntoSpeech(): bool
    {
        return in_array($this, [self::SongEndSpeech, self::SongEndFade], true);
    }

    /** Whether any rule ended a song at speech, so that its fade may still hold some. */
    public function endsAtSpeech(): bool
    {
        return in_array($this, [self::SongEndFade, self::SongEndSpeech, self::SongEndSpeechOverMusic, self::SongEndAgreedSpeechOnset,
            self::SongEndVoiceTrackTalking, self::SongEndTailSpeechOnset], true);
    }

    /** Whether the operator placed the edge. */
    public function isTheOperators(): bool
    {
        return in_array($this, [self::OperatorSetEdge, self::OperatorAnsweredEdge], true);
    }
}
