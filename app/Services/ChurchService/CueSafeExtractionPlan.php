<?php

declare(strict_types=1);

namespace App\Services\ChurchService;

use App\Actions\HoldSectionForContentReview;
use App\Actions\TrimSermonLeadingQuiet;
use App\Data\ChurchServiceTranscript;
use App\Enums\ServiceSectionType;
use App\Exceptions\OutputEdgeTimingsMissing;
use App\Models\MediaProcessingLog;
use App\Models\ServiceSection;
use App\Models\Song;
use App\Services\ChurchService\OutputEdges\DecodedWords;
use App\Services\ChurchService\OutputEdges\EdgeDecision;
use App\Services\ChurchService\OutputEdges\EdgeReason;
use App\Services\ChurchService\OutputEdges\OutputEdgeEvidence;
use App\Services\ChurchService\OutputEdges\OutputPasses\AfterSongSound;
use App\Services\ChurchService\OutputEdges\OutputPasses\AnsweredEdges;
use App\Services\ChurchService\OutputEdges\OutputPasses\AnswerIdentity;
use App\Services\ChurchService\OutputEdges\OutputPasses\AudibleCueOpenings;
use App\Services\ChurchService\OutputEdges\OutputPasses\DeadFeedOpeningCheck;
use App\Services\ChurchService\OutputEdges\OutputPasses\OperatorEdges;
use App\Services\ChurchService\OutputEdges\OutputPasses\OutOfDeadFeed;
use App\Services\ChurchService\OutputEdges\OutputPasses\PastTheSongsLastNote;
use App\Services\ChurchService\OutputEdges\OutputPasses\SentenceStarts;
use App\Services\ChurchService\OutputEdges\OutputPasses\SentenceTheRecordingJoins;
use App\Services\ChurchService\OutputEdges\OutputPasses\SongChangeDip;
use App\Services\ChurchService\OutputEdges\OutputPasses\SongsMusic;
use App\Services\ChurchService\OutputEdges\OutputPasses\UnresolvedIntervals;
use App\Services\ChurchService\OutputEdges\SongEnds\SongEnd;
use App\Services\ChurchService\OutputEdges\SongEnds\SpeechAfterSong;
use App\Services\ChurchService\OutputEdges\SongEnds\SungWords;
use App\Services\ChurchService\OutputEdges\SpokenEnds\KeptLine;
use App\Services\ChurchService\OutputEdges\SpokenEnds\LastLineSounds;
use App\Services\ChurchService\OutputEdges\SpokenEnds\LastWordSounds;
use App\Services\ChurchService\OutputEdges\SpokenEnds\NextLine;
use App\Services\ChurchService\OutputEdges\SpokenEnds\NextWordSound;
use App\Services\ChurchService\OutputEdges\SpokenEnds\SentenceStop;
use App\Services\ChurchService\OutputEdges\SpokenEnds\SpokenEndTail;
use App\Services\ChurchService\OutputEdges\SpokenEnds\WordHeardElsewhere;
use App\Services\ChurchService\OutputEdges\WordEdges\ClosingAmen;
use App\Services\ChurchService\OutputEdges\WordEdges\DroppedSentence;
use App\Services\ChurchService\OutputEdges\WordEdges\DroppedWords;
use App\Services\ChurchService\OutputEdges\WordEdges\SentenceCheckedEdge;
use App\Services\ChurchService\OutputEdges\WordEdges\SongOpeningSentence;
use App\Services\ChurchService\OutputEdges\WordEdges\SplitJoin;
use App\Services\ChurchService\OutputEdges\WordEdges\WordPlacedEdge;
use App\Services\Media\Audio\AudioTimeline;
use App\Services\Media\Audio\LeadingQuietAssessment;
use App\Services\Sermon\SermonExtractionPlanResolver;
use Throwable;

/** Put output edges in measured word pauses; no-word windows retain whole-cue widening. */
class CueSafeExtractionPlan
{
    /** Where an operator's answers to refused edges are kept on the run. */
    public const EDGE_ANSWERS_KEY = 'unresolved_edge_answers';

    /**
     * A section's own output: the section, or a talk with the reading it is answered to go with
     * ({@see TalkReadingPairing}), one span per section. The reading takes the pause before the
     * talk, so the two meet and play straight through, as a sermon's silent joins do. A talk's or song's
     * output takes the operator's start and end ({@see OutputEdgeAnswers}).
     *
     * @return array{segments: list<array{start_time: float, end_time: float}>, audio_segments?: list<array{start_time: float, end_time: float}>|null, cue_edge_widening: list<array<string, mixed>>, audio_fade_out: float|null, audio_voice_removal?: array{from: float, instruments: array{disk: string, path: string}, instruments_start: float}|null, dead_feed_excisions?: list<array<string, mixed>>, dead_feed_input_identity?: string}
     */
    public function forSection(ServiceSection $section, ?ChurchServiceTranscript $transcript = null, ?OutputEdgeEvidence $evidence = null): array
    {
        $evidence ??= OutputEdgeEvidence::of($section->processingLog, $transcript);
        $sections = app(TalkReadingPairing::class)->sectionsCut($section, $evidence->sections(...));
        $spans = [];

        foreach ($sections as $index => $part) {
            $next = $sections[$index + 1] ?? null;
            $spans[] = ['start_time' => (float) $part->start_time, 'end_time' => $next === null ? (float) $part->end_time : (float) $next->start_time];
        }

        $plan = $this->forSpans(
            $evidence,
            $spans,
            songEnds: $section->section_type === ServiceSectionType::Song,
            edgeAnswers: in_array($section->section_type, [ServiceSectionType::ShortTalk, ServiceSectionType::Song], true) ? OutputEdgeAnswers::of($section, $sections) : null,
            songLyrics: $section->section_type === ServiceSectionType::Song ? $evidence->lyricsOf($section) : null,
        );
        if (! in_array($section->section_type, [ServiceSectionType::Sermon, ServiceSectionType::ShortTalk], true)) {
            return $plan;
        }
        if ($section->section_type === ServiceSectionType::ShortTalk) {
            $plan = [...$plan, ...$this->startingAtTheVoice($evidence, $plan['segments'], $plan['cue_edge_widening'])];
        }
        $excision = app(DeadFeedExcision::class)->excise($evidence->deadFeed(), $sections, $plan['segments']);

        return [...$plan, ...$excision, 'dead_feed_input_identity' => $evidence->deadFeedInputIdentity()];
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
    private function startingAtTheVoice(OutputEdgeEvidence $evidence, array $segments, array $audit): array
    {
        $first = $segments[0] ?? null;
        $levels = $first === null ? null : $evidence->levels();
        if ($first === null || $levels === null || array_any($audit, static fn (array $entry): bool => $entry['edge'] === 'start'
            && $entry['span_index'] === 0 && EdgeReason::of($entry)?->isTheOperators() === true)) {
            return ['segments' => $segments, 'cue_edge_widening' => $audit];
        }
        $quiet = app(LeadingQuietAssessment::class)->assess($levels->samples, $first['start_time'], $first['end_time'], $evidence->recordedCues());
        if ($quiet['new_start'] === null) {
            return ['segments' => $segments, 'cue_edge_widening' => $audit];
        }
        $audit[] = EdgeDecision::placed(0, 'start', $first['start_time'], $quiet['new_start'], EdgeReason::TalkLeadingQuiet,
            [...EdgeDecision::NO_WORDS, 'leading_quiet' => $quiet])->toArray();

        return ['segments' => [['start_time' => $quiet['new_start'], 'end_time' => $first['end_time']], ...array_slice($segments, 1)], 'cue_edge_widening' => $audit];
    }

    /**
     * Where the speech that ends each span would start, were the span a song: the edges whose word
     * timings {@see self::forSection()} reads for a song's end, beyond the span's own.
     *
     * @param  list<array{start_time: float, end_time: float}>  $spans
     * @return list<float>
     */
    public function songEndSpeechEdges(MediaProcessingLog|OutputEdgeEvidence $run, array $spans, ?ChurchServiceTranscript $transcript = null): array
    {
        $evidence = OutputEdgeEvidence::of($run, $transcript);
        $cues = $evidence->cues();
        $levels = $evidence->levels();
        $timeline = $evidence->timeline();
        $starts = app(SpeechAfterSong::class)->songStarts($evidence);
        $edges = [];

        foreach ($spans as $span) {
            $end = (float) $span['end_time'];
            $cue = app(SpeechAfterSong::class)->speechAfterSong($cues, $end, $levels, $timeline, app(SungWords::class)->singingStops($timeline, $end), app(SpeechAfterSong::class)->songAfter($starts, $end) !== null);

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
    public function forSpans(MediaProcessingLog|OutputEdgeEvidence $run, array $spans, bool $songEnds = false, bool $sermonEnd = false, ?OutputEdgeAnswers $edgeAnswers = null, ?ChurchServiceTranscript $transcript = null, ?string $songLyrics = null, ?bool $splitJoins = null): array
    {
        $evidence = OutputEdgeEvidence::of($run, $transcript);
        $cues = $evidence->cues();
        $levels = $songEnds ? $evidence->levels() : null;
        $timeline = $songEnds || $sermonEnd ? $evidence->timeline() : null;
        // K16: a sermon followed by a song ends where the banked introduction answer says.
        $introduction = $sermonEnd ? app(SermonSongIntroductionCheck::class) : null;
        $introductionJoin = $introduction?->join($evidence, $spans);
        // The output as composed: the K16 question and the operator's answers are about it.
        $composedSpans = $spans;
        $introductionAnswer = $introductionJoin === null ? null : $introduction->read($evidence, $composedSpans);
        $keptLine = $introductionAnswer === null ? null : app(KeptLine::class)->whereKeptLineWasHeard($evidence, $cues, app(KeptLine::class)->atKeptCue($cues, $introductionAnswer), $introductionJoin['end']);
        // An earlier part with a song before the next part ends on its own last line the same way.
        $innerKeptLines = [];
        foreach ($introduction === null ? [] : $introduction->innerParts($evidence, $composedSpans) as $part) {
            $innerJoin = app(SermonSongIntroductionCheck::class)->join($evidence, $composedSpans, $part);
            $innerAnswer = app(SermonSongIntroductionCheck::class)->read($evidence, $composedSpans, $part);
            $innerKeptLines[$part] = $innerJoin === null || $innerAnswer === null ? null
                : app(KeptLine::class)->whereKeptLineWasHeard($evidence, $cues, app(KeptLine::class)->atKeptCue($cues, $innerAnswer), $innerJoin['end']);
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
        $audioOnly = ! $songEnds && ($splitJoins ?? ! $evidence->requiresMainVideo());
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
                    $atSplitJoin = app(SplitJoin::class)->splitsAt($evidence, $original, $audioOnly);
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
                        ?? throw new OutputEdgeTimingsMissing(sprintf('edge_word_timings_missing: run %s has no answer on where its sermon ends beside the song (K16)', $evidence->processingId));
                    $thoughtComplete = ($songIntroduction['end'] ?? null) !== null;
                    if ($thoughtComplete && abs($songIntroduction['end'] - $original) > 0.001) {
                        [$movedFrom, $original] = [$original, $songIntroduction['end']];
                    }
                }
                $time = $original;
                if ($atSplitJoin && ($placed = app(SplitJoin::class)->place($evidence, $original, $edge)) !== null) {
                    $span[$key] = $placed['time'];
                    $audit[] = EdgeDecision::placed($index, $edge, $original, $placed['time'], EdgeReason::SplitJoinEdge, [...EdgeDecision::NO_WORDS,
                        'chosen_pause' => $placed['chosen_pause'], 'word_before' => $placed['word_before'], 'word_after' => $placed['word_after'],
                        'sentence_check' => null, 'moved_beside_song_from' => null, 'song_introduction' => null])->toArray();

                    continue;
                }
                $window = $evidence->timingWindow($cues, $original);
                if ($songEnds && $edge === 'end') {
                    $decision = app(SongEnd::class)->place($evidence, $cues, $window, $original, $levels, $timeline,
                        start: max((float) $sectionSpans[$index]['start_time'], (float) $span['start_time']), lyrics: $songLyrics);
                    if ($decision !== null) {
                        $span[$key] = $decision['time'];
                        $audit[] = EdgeDecision::placed($index, $edge, $original, $decision['time'], EdgeReason::from($decision['reason']),
                            ['window' => $window, 'cue' => $window['cues'][0] ?? null, 'cues' => $window['cues'] ?? [], ...$decision])->toArray();

                        continue;
                    }
                }
                if ($window !== null) {
                    $payload = $evidence->decode($window);
                    // A spoken edge is placed among speech: the decoder's "*music*" is no word of it (canary 163).
                    $words = $songEnds ? $payload['words'] : $payload['spoken_words'];
                    // J4: a phrase the decoder smeared over the dead air must not read as speech inside it (run 241).
                    $words = $atSplitJoin ? DecodedWords::withoutSmear($words, $payload['tokens'] ?? $words) : $words;
                    if ($words !== []) {
                        $decision = app(WordPlacedEdge::class)->place($evidence, $words, $window, $cues, $original, $edge, $songEnds,
                            closingLine: $besideSong ? ($songIntroduction['line'] ?? null) : null,
                            untied: $besideSong && ($songIntroduction['ties_to_sermon'] ?? null) === false);
                        $sentenceStartMoved = false;
                        if ($songEnds && $edge === 'start') {
                            $afterSentence = app(SongOpeningSentence::class)->after($words, $window, $cues, $decision);
                            if ($afterSentence['time'] >= $span['end_time']) {
                                $afterSentence = $decision;
                            }
                            $sentenceWindow = $evidence->wideWindow($cues, $original);
                            if ($sentenceWindow !== null && isset($sentenceWindow['window_rule'])) {
                                // A line that cannot have been said where it is timed is no sign that a
                                // sentence runs on past the decode (1005 §1240, an intro's invented 30 s line).
                                $said = array_values(array_filter($cues, static fn (array $cue): bool => ! TranscriptCueEvidence::isTimingSuspect($cue, $timeline)));
                                $sentenceWords = app(SongOpeningSentence::class)->evidenceAtTiming($words, $evidence->decode($sentenceWindow)['words'], $sentenceWindow, $said);
                                $wideSentence = app(SongOpeningSentence::class)->after($sentenceWords, $sentenceWindow, $said, $afterSentence, textEvidence: true);
                                // Unknown wide text never retimes an existing cut. A confirmed stop can.
                                if ($wideSentence['time'] > $afterSentence['time']) {
                                    $afterSentence = $wideSentence;
                                }
                            }
                            if ($afterSentence['time'] > $decision['time'] && $afterSentence['time'] < $span['end_time']) {
                                $decision = app(DroppedWords::class)->afterDroppedWordSounds($afterSentence, $evidence->levels());
                                $sentenceStartMoved = true;
                            }
                        }

                        if ($besideSong) {
                            $decision = app(SpokenEndTail::class)->besideASong($decision);
                        }
                        $reason = isset($decision['candidate_anchors']) ? EdgeReason::AmbiguousCueAnchor
                            : ($sentenceStartMoved ? EdgeReason::SongStartSentence : EdgeReason::WordPause);
                        $sentenceCheck = null;
                        if ($reason === EdgeReason::WordPause) {
                            [$decision, $sentenceCheck] = app(SentenceCheckedEdge::class)->apply($evidence, $cues, $words, $window, $original, $edge, $decision);
                            $reason = $sentenceCheck['moved'] ?? false ? EdgeReason::SentenceCheck : $reason;
                        }
                        // After the sentence check, whose banked answers are bound to the cut it was asked about.
                        if ($edge === 'start' && ! $songEnds) {
                            $decision = app(ClosingAmen::class)->after($decision, $words);
                            if ($reason === EdgeReason::WordPause && ! ($sentenceCheck['asked'] ?? false)) {
                                $decision = app(DroppedSentence::class)->after($evidence, $cues, $original, $decision);
                            }
                            if ($reason === EdgeReason::WordPause) {
                                $decision = app(DroppedWords::class)->afterDroppedWordBeforeSpeech($evidence, $decision);
                            }
                        }
                        if ($edge === 'end' && ! $songEnds && ! $besideSong && $reason === EdgeReason::WordPause && ! ($sentenceCheck['asked'] ?? false)) {
                            $decision = app(SentenceStop::class)->onTo($evidence, $cues, $words, $original, $decision);
                        }
                        if ($edge === 'end') {
                            $heardWords ??= $evidence->heardWords(spokenOnly: ! $songEnds);
                            $endLevels = $levels ?? $evidence->levels();
                            $decision = app(WordHeardElsewhere::class)->before(app(SpokenEndTail::class)->after($decision), $heardWords, $endLevels);
                            if ($besideSong && $thoughtComplete) {
                                $decision = app(NextLine::class)->before($decision, $cues, $songIntroduction, DecodedWords::withWindow($words, $window), $endLevels);
                            }
                            $decision = app(NextWordSound::class)->before($decision, $endLevels);
                            $decision = $songEnds ? $decision : app(LastWordSounds::class)->after(app(LastWordSounds::class)->beforeWordInside($decision, $endLevels), $endLevels);
                            $reason = ($decision['end_by_sound']['continuous_sound'] ?? false) ? EdgeReason::SpokenEndUnresolved : $reason;
                            if (! $songEnds && ! $besideSong && $reason === EdgeReason::WordPause && app(SentenceStop::class)->stopsInsideASentence($decision, $original)) {
                                $reason = EdgeReason::SpokenEndUnresolved;
                            }
                        }
                        $span[$key] = $decision['time'];
                        $audit[] = EdgeDecision::placed($index, $edge, $movedFrom ?? $original, $decision['time'], $thoughtComplete ? $reason : EdgeReason::SpokenEndUnresolved,
                            ['window' => $window, 'cue' => $window['cues'][0], 'cues' => $window['cues'], ...$decision, 'sentence_check' => $sentenceCheck,
                                'text_disagreement' => DecodedWords::disagrees($words, $window['cues']),
                                'moved_beside_song_from' => $movedFrom, 'song_introduction' => $songIntroduction])->toArray();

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
                $lineDecision = $besideSong && $thoughtComplete ? app(NextLine::class)->before(['time' => $time], $cues, $songIntroduction) : ['time' => $time];
                if ($edge === 'end' && ! $songEnds && ! $besideSong) {
                    $lineDecision = app(LastLineSounds::class)->after($cues, $lineDecision['time'], $evidence->levels());
                }
                $time = $lineDecision['time'];
                $span[$key] = $time;
                if ($time !== $original || $window !== null || $movedFrom !== null || ! $thoughtComplete) {
                    $included = array_values(array_filter($cues, static fn (array $cue): bool => $cue['start'] < max($time, $original) && $cue['end'] > min($time, $original)));
                    $audit[] = EdgeDecision::placed($index, $edge, $movedFrom ?? $original, $time, $thoughtComplete ? EdgeReason::NoWordsWholeCue : EdgeReason::SpokenEndUnresolved,
                        [...EdgeDecision::NO_WORDS, 'cue' => $included[0] ?? ($window['cues'][0] ?? null), 'cues' => $included, 'window' => $window,
                            ...$lineDecision, 'moved_beside_song_from' => $movedFrom, 'song_introduction' => $songIntroduction])->toArray();
                }
            }
        }
        unset($span);
        if (! $songEnds) {
            $spans = app(AfterSongSound::class)->apply($evidence, $cues, $sectionSpans, $spans, $audit);
            $spans = app(SentenceTheRecordingJoins::class)->apply($evidence, $cues, $sectionSpans, $spans, $audit);
            $spans = app(SentenceStarts::class)->apply($evidence, $cues, $sectionSpans, $spans, $audit);
            $spans = app(AudibleCueOpenings::class)->apply($evidence, $cues, $spans, $audit);
            $spans = app(PastTheSongsLastNote::class)->apply($evidence, $cues, $sectionSpans, $spans, $audit);
        }
        $spans = app(OutOfDeadFeed::class)->apply($evidence, $sectionSpans, $spans, $audit, songStartsOnly: $songEnds, levels: $levels, cues: $cues);
        if ($songEnds) {
            $spans = app(SongChangeDip::class)->at($evidence, $cues, $sectionSpans, $spans, $audit, $levels);
            $spans = app(SongChangeDip::class)->at($evidence, $cues, $sectionSpans, $spans, $audit, $levels, start: true);
            foreach ($spans as $index => &$span) {
                $cut = (float) $span['start_time'];
                $dependent = app(DependentSongOpening::class)->review($evidence, $cues, $cut, (float) $span['end_time'], (float) $sectionSpans[$index]['start_time']);
                if ($dependent['window'] === null) {
                    continue;
                }
                $entry = EdgeDecision::placed($index, 'start', $cut, $cut, EdgeReason::SongStartDependent, ['dependent_opening' => $dependent])->toArray();
                if ($dependent['time'] > $cut) {
                    $decision = app(DroppedWords::class)->afterDroppedWordSounds(['time' => $dependent['time'],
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
            $spans = app(SongsMusic::class)->apply($evidence, $cues, $sectionSpans, $spans, $audit, $timeline);
        } else {
            $spans = app(DeadFeedOpeningCheck::class)->apply($evidence, $cues, $spans, $audit);
        }
        $audit = app(AnswerIdentity::class)->apply($evidence, $composedSpans, $songEnds, $sermonEnd, $cues, $levels, $timeline, $audit);
        $spans = app(AnsweredEdges::class)->apply($evidence, $spans, $audit);
        $spans = $songEnds ? $spans : app(UnresolvedIntervals::class)->apply($evidence, $sectionSpans, $spans, $audit);
        $spans = app(OperatorEdges::class)->apply($evidence, $sectionSpans, $spans, $audit, $edgeAnswers);
        foreach ($spans as $index => &$span) {
            if ($evidence->duration !== null && SermonExtractionPlanResolver::endWithinRecording($span['end_time'], $evidence->duration) !== $span['end_time']) {
                $audit[] = EdgeDecision::placed($index, 'end', $span['end_time'], (float) $evidence->duration, EdgeReason::SourceEnd)->toArray();
                $span['end_time'] = (float) $evidence->duration;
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
        if ($splitJoins === null && ! $songEnds && ! $audioOnly && app(SplitJoin::class)->any($evidence, $sectionSpans)) {
            $plan['audio_segments'] = app(SplitJoin::class)->audioSegments($evidence, $plan['segments'], fn (): array => $this->forSpans(
                $evidence, $composedSpans, sermonEnd: $sermonEnd, edgeAnswers: $edgeAnswers, songLyrics: $songLyrics, splitJoins: true,
            )['segments']);
        }

        return $plan;
    }

    /**
     * The sermon output's end {@see self::forSpans()} reads beside a song (K16): the banked
     * introduction answer's end, whose word timings the edge step must decode, beyond the spans' own.
     *
     * @param  list<array{start_time: float, end_time: float}>  $spans  The sermon output's spans
     * @return list<float>
     */
    public function spokenEndsBesideSongs(MediaProcessingLog|OutputEdgeEvidence $run, array $spans): array
    {
        $evidence = OutputEdgeEvidence::of($run);
        if ($spans === []) {
            return [];
        }

        $introduction = app(SermonSongIntroductionCheck::class);
        $edges = [];
        foreach ([null, ...$introduction->innerParts($evidence, $spans)] as $part) {
            $end = (float) $spans[$part ?? array_key_last($spans)]['end_time'];
            $answer = $introduction->read($evidence, $spans, $part);
            if (($answer['end'] ?? null) !== null && abs($answer['end'] - $end) > 0.001) {
                $edges[] = $answer['end'];
            }
            $join = $answer === null ? null : $introduction->join($evidence, $spans, $part);
            if ($join !== null) {
                $cues = $evidence->recordedCues();
                foreach (app(KeptLine::class)->unheardKeptLineCopies($evidence, $cues, app(KeptLine::class)->atKeptCue($cues, $answer), $join['end']) as $copy) {
                    $edges[] = $copy['end'];
                }
            }
        }

        return $edges;
    }

    /** The run's classifier timeline, or null when it has none or it cannot be read. */
    public function audioTimeline(MediaProcessingLog|OutputEdgeEvidence $run): ?AudioTimeline
    {
        $evidence = OutputEdgeEvidence::of($run);

        return $evidence->timeline();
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
     * The operator's edges a plan could not apply, with the reason the planner gave
     * ({@see OperatorEdges::apply()}): the plan is not cut until each is changed or cleared.
     *
     * @param  list<array<string, mixed>>  $audit  a plan's `cue_edge_widening`
     * @return list<array{span_index: int, edge: string, refusal: string, section_id: int|null}>
     */
    public static function refusedOperatorEdges(array $audit): array
    {
        return array_values(array_map(
            static fn (array $entry): array => ['span_index' => (int) $entry['span_index'], 'edge' => (string) $entry['edge'],
                'refusal' => (string) ($entry['refusal'] ?? ''), 'section_id' => is_int($entry['operator_edge']['section_id'] ?? null) ? $entry['operator_edge']['section_id'] : null],
            array_filter($audit, static fn (array $entry): bool => EdgeReason::of($entry) === EdgeReason::OperatorEdgeRefused),
        ));
    }

    /**
     * The edges a plan could not place: an ambiguous cue anchor, whose cut keeps every occurrence
     * the cue might start or end with, so nothing of the cue is dropped, and a song end whose
     * speech onset is not established ({@see EdgeReason::SongEndUnresolved}). Whether the cut is right
     * is a question; a consumer must not execute the plan unasked.
     *
     * @param  list<array<string, mixed>>  $audit  a plan's `cue_edge_widening`
     * @return list<array{span_index: int, edge: string, original_time: float}>
     */
    public static function unresolvedEdges(array $audit): array
    {
        return array_values(array_map(
            static fn (array $entry): array => ['span_index' => (int) $entry['span_index'], 'edge' => (string) $entry['edge'], 'original_time' => (float) $entry['original_time']],
            array_filter($audit, static fn (array $entry): bool => EdgeReason::of($entry)?->isUnresolved() === true),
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
    public function heldSectionsCrossed(MediaProcessingLog|OutputEdgeEvidence $run, array $segments, array $cutSectionIds): array
    {
        $evidence = OutputEdgeEvidence::of($run);

        return array_values($evidence->sections()
            ->filter(fn (ServiceSection $section): bool => ! in_array($section->id, $cutSectionIds, true)
                && HoldSectionForContentReview::isHeld($section->metadata->reviewFlags ?? [])
                && array_any($this->heldContent($section, $evidence), static fn (array $held): bool => array_any($segments,
                    static fn (array $segment): bool => $segment['start_time'] < $held[1] - 0.001 && $segment['end_time'] > $held[0] + 0.001)))
            ->map(static fn (ServiceSection $section): int => $section->id)->all());
    }

    /**
     * The stretches of a held section its hold protects: its own output's cut and its holds' recorded
     * spans, inside the section's bounds; or the whole span when its own cut cannot be planned.
     *
     * @return list<array{0: float, 1: float}>
     */
    private function heldContent(ServiceSection $section, OutputEdgeEvidence $evidence): array
    {
        $bounds = [(float) $section->start_time, (float) $section->end_time];
        if (! in_array($section->section_type, [ServiceSectionType::Song, ServiceSectionType::ShortTalk, ServiceSectionType::BibleReading], true)) {
            return [$bounds];
        }
        try {
            $stretches = array_map(static fn (array $segment): array => [(float) $segment['start_time'], (float) $segment['end_time']], $this->forSection($section, evidence: $evidence)['segments']);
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

        return EdgeReason::of($entry)?->endsPastTheCut() === true ? [...$entry, ...$entry['replaced']] : $entry;
    }
}
