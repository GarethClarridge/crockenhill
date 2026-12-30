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
use App\Services\ChurchService\OutputEdges\OutputPasses\OpeningQuiet;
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
 *  - a spoken opening the word times cannot place;
 *  - speech recovery left undecoded, which only widens, after every rule that could cut into it;
 *  - the operator's edges after every rule, since what the operator set by ear stands;
 *  - the recording's own end, which even the operator's cannot pass;
 *  - the quiet a spoken part opens on, last, so it is measured from the start all of them settled.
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
        private readonly OpeningQuiet $openingQuiet,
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
     * The passes that read decoded words, up to where an edge that rests on words timed badly is sent to review.
     *
     * @param  list<array{start_time: float, end_time: float}>  $spans  The output's parts, their edges placed
     * @param  list<array<string, mixed>>  $audit
     * @return list<array{start_time: float, end_time: float}>
     */
    public function place(OutputToPlan $output, array $spans, array &$audit): array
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

        return $spans;
    }

    /**
     * What follows once every edge is placed: the operator's answers, and the rules no answer or decoded word decides.
     *
     * @param  list<array{start_time: float, end_time: float}>  $spans
     * @param  list<array<string, mixed>>  $audit
     * @return list<array{start_time: float, end_time: float}>
     */
    public function settle(OutputToPlan $output, array $spans, array &$audit, ?OutputEdgeAnswers $edgeAnswers): array
    {
        [$evidence, $cues, $detected] = [$output->evidence, $output->cues, $output->spans];

        $audit = $this->answerIdentity->apply($evidence, $output->composedSpans, $output->songEnds, $output->sermonEnd, $cues, $output->levels, $output->timeline, $audit);
        $spans = $this->answeredEdges->apply($evidence, $spans, $audit);
        if (! $output->songEnds) {
            $spans = $this->spokenOpening->apply($evidence, $cues, $spans, $audit);
            $spans = $this->unresolvedIntervals->apply($evidence, $detected, $spans, $audit);
        }
        $spans = $this->operatorEdges->apply($evidence, $detected, $spans, $audit, $edgeAnswers);

        $spans = $this->recordingEnd->apply($output, $spans, $audit);

        return $output->songEnds ? $spans : $this->openingQuiet->apply($output, $spans, $audit);
    }
}
