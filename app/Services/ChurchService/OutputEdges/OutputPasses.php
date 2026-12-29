<?php

declare(strict_types=1);

namespace App\Services\ChurchService\OutputEdges;

use App\Services\ChurchService\OutputEdgeAnswers;
use App\Services\ChurchService\OutputEdges\OutputPasses\AfterSongSound;
use App\Services\ChurchService\OutputEdges\OutputPasses\AnsweredEdges;
use App\Services\ChurchService\OutputEdges\OutputPasses\AnswerIdentity;
use App\Services\ChurchService\OutputEdges\OutputPasses\AudibleCueOpenings;
use App\Services\ChurchService\OutputEdges\OutputPasses\DeadFeedOpeningCheck;
use App\Services\ChurchService\OutputEdges\OutputPasses\DependentOpening;
use App\Services\ChurchService\OutputEdges\OutputPasses\OperatorEdges;
use App\Services\ChurchService\OutputEdges\OutputPasses\OutOfDeadFeed;
use App\Services\ChurchService\OutputEdges\OutputPasses\PastTheSongsLastNote;
use App\Services\ChurchService\OutputEdges\OutputPasses\RecordingEnd;
use App\Services\ChurchService\OutputEdges\OutputPasses\SentenceStarts;
use App\Services\ChurchService\OutputEdges\OutputPasses\SentenceTheRecordingJoins;
use App\Services\ChurchService\OutputEdges\OutputPasses\SongChangeDip;
use App\Services\ChurchService\OutputEdges\OutputPasses\SongsMusic;
use App\Services\ChurchService\OutputEdges\OutputPasses\SpokenOpening;
use App\Services\ChurchService\OutputEdges\OutputPasses\UnresolvedIntervals;
use App\Services\ChurchService\OutputEdgeWordTimings;
use App\Services\Media\Audio\LeadingQuietAssessment;

/**
 * The rules that judge an output's placed edges together, in their one order, after the four edge planners.
 *
 * A spoken output:
 *  - the sound of the song before it first, so every later rule starts from a cut the song has left;
 *  - the sentence the recording joins, before sentence starts, which would move the opening past it;
 *  - sentence starts, then openings the word times dropped, which are looked for before the start that gave;
 *  - the song's last note, off a start the rules above may have put on it;
 *  - dead feed, and then the sentence check on the opening that dead feed exposed.
 *
 * A song:
 *  - digital silence at its start, so nothing below reads a muted feed as quiet;
 *  - the dip between two songs, its own end and then its start at the end of the song before;
 *  - an opening line that depends on the speech before it;
 *  - its music last, which starts and ends the song wherever the words put it.
 *
 * Then either:
 *  - what an answer to a refused edge is bound to, before the answers that are matched on it;
 *  - a spoken opening the word times cannot place, and one only a second decode shows;
 *  - speech recovery left undecoded, which only widens, after every rule that could cut into it;
 *  - the operator's edges after every rule, since what the operator set by ear stands;
 *  - the recording's own end, which even the operator's cannot pass.
 */
class OutputPasses
{
    public function __construct(
        private readonly SpokenOpening $spokenOpening,
        private readonly AfterSongSound $afterSongSound,
        private readonly AnsweredEdges $answeredEdges,
        private readonly AnswerIdentity $answerIdentity,
        private readonly AudibleCueOpenings $audibleCueOpenings,
        private readonly DeadFeedOpeningCheck $deadFeedOpeningCheck,
        private readonly DependentOpening $dependentOpening,
        private readonly OperatorEdges $operatorEdges,
        private readonly OutOfDeadFeed $outOfDeadFeed,
        private readonly PastTheSongsLastNote $pastTheSongsLastNote,
        private readonly RecordingEnd $recordingEnd,
        private readonly SentenceStarts $sentenceStarts,
        private readonly SentenceTheRecordingJoins $sentenceTheRecordingJoins,
        private readonly SongChangeDip $songChangeDip,
        private readonly SongsMusic $songsMusic,
        private readonly UnresolvedIntervals $unresolvedIntervals,
    ) {}

    /**
     * @param  list<array{start_time: float, end_time: float}>  $spans  The output's parts, their edges placed
     * @param  list<array<string, mixed>>  $audit
     * @return list<array{start_time: float, end_time: float}>
     */
    public function apply(OutputToPlan $output, array $spans, array &$audit, ?OutputEdgeAnswers $edgeAnswers): array
    {
        [$evidence, $cues, $detected] = [$output->evidence, $output->cues, $output->spans];

        if ($output->songEnds) {
            $spans = $this->outOfDeadFeed->apply($evidence, $detected, $spans, $audit, songStartsOnly: true, levels: $output->levels, cues: $cues);
            $spans = $this->songChangeDip->at($evidence, $cues, $detected, $spans, $audit, $output->levels);
            $spans = $this->songChangeDip->at($evidence, $cues, $detected, $spans, $audit, $output->levels, start: true);
            $spans = $this->dependentOpening->apply($output, $spans, $audit);
            $spans = $this->songsMusic->apply($evidence, $cues, $detected, $spans, $audit, $output->timeline, $output->lyrics);
        } else {
            $spans = $this->afterSongSound->apply($evidence, $cues, $detected, $spans, $audit);
            $spans = $this->sentenceTheRecordingJoins->apply($evidence, $cues, $detected, $spans, $audit);
            $spans = $this->sentenceStarts->apply($evidence, $cues, $detected, $spans, $audit);
            $spans = $this->audibleCueOpenings->apply($evidence, $cues, $spans, $audit);
            $spans = $this->pastTheSongsLastNote->apply($evidence, $cues, $detected, $spans, $audit);
            $spans = $this->outOfDeadFeed->apply($evidence, $detected, $spans, $audit, cues: $cues);
            $spans = $this->deadFeedOpeningCheck->apply($evidence, $cues, $spans, $audit);
        }

        $audit = $this->answerIdentity->apply($evidence, $output->composedSpans, $output->songEnds, $output->sermonEnd, $cues, $output->levels, $output->timeline, $audit);
        $spans = $this->answeredEdges->apply($evidence, $spans, $audit);
        if (! $output->songEnds) {
            $spans = $this->spokenOpening->apply($evidence, $cues, $spans, $audit);
            $spans = $this->trimRetriedOpenings($output, $spans, $audit);
            $spans = $this->unresolvedIntervals->apply($evidence, $detected, $spans, $audit);
        }
        $spans = $this->operatorEdges->apply($evidence, $detected, $spans, $audit, $edgeAnswers);

        return $this->recordingEnd->apply($output, $spans, $audit);
    }

    /**
     * Preserve the complete original decision unless the classifier clears the
     * interval from that cut. A retry can shorten the trim, never extend it.
     *
     * @param  list<array{start_time:float,end_time:float}>  $spans
     * @param  list<array<string,mixed>>  $audit
     * @return list<array{start_time:float,end_time:float}>
     */
    private function trimRetriedOpenings(OutputToPlan $output, array $spans, array &$audit): array
    {
        $evidence = $output->evidence;
        foreach ($spans as $index => $span) {
            if ($output->meetsItsNeighbour($index, 'start') || array_any($audit, static fn (array $entry): bool => $entry['span_index'] === $index && $entry['edge'] === 'start' && EdgeReason::of($entry)?->isTheOperators() === true)) {
                continue;
            }
            $original = $output->spans[$index]['start_time'];
            $window = $evidence->timingWindow($output->cues, $original, spokenStart: true);
            $old = $span['start_time'];
            if (($window['window_rule'] ?? null) !== OutputEdgeWordTimings::SPOKEN_RETRY || $old < $window['start'] || $old >= $window['end']) {
                continue;
            }
            $speech = $evidence->firstPossibleSpeech($old, min($span['end_time'], $window['end']));
            if ($speech === null) {
                continue;
            }
            $retry = $evidence->decode($window);
            $time = min($speech, $retry['spoken_words'][0]['start'] ?? $speech) - EdgeTimings::FIRST_WORD_LEAD;
            if ($time <= max($old, $original)) {
                continue;
            }
            // The talk's final level-based trim runs after these passes. Moving
            // inside its quiet stretch can leave too little quiet to trigger it. It
            // never trims speech nobody could transcribe, so nor is it expected to.
            if ($index === 0 && $output->talkEnd && ($levels = $evidence->levels()) !== null) {
                $untranscribed = array_column($this->unresolvedIntervals->required($evidence, $output->spans, $audit), 'interval');
                $quiet = app(LeadingQuietAssessment::class)->assess($levels->samples, $old, $span['end_time'], $evidence->recordedCues(), $untranscribed);
                if ($quiet['new_start'] !== null && $quiet['new_start'] >= $time) {
                    continue;
                }
            }
            $audit[] = EdgeDecision::placed($index, 'start', $old, $time, EdgeReason::NoWordsWholeCue, EdgeDecision::NO_WORDS)->toArray();
            $spans[$index]['start_time'] = $time;
        }

        return $spans;
    }
}
