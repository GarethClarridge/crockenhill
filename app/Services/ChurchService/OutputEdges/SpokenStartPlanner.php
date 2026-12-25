<?php

declare(strict_types=1);

namespace App\Services\ChurchService\OutputEdges;

use App\Services\ChurchService\OutputEdges\WordEdges\ClosingAmen;
use App\Services\ChurchService\OutputEdges\WordEdges\DroppedSentence;
use App\Services\ChurchService\OutputEdges\WordEdges\DroppedWords;
use App\Services\ChurchService\OutputEdges\WordEdges\SentenceCheckedEdge;
use App\Services\ChurchService\OutputEdges\WordEdges\SplitJoin;
use App\Services\ChurchService\OutputEdges\WordEdges\WholeLines;
use App\Services\ChurchService\OutputEdges\WordEdges\WordPlacedEdge;

/**
 * Where a talk, reading or sermon part starts, by the words around its detected start. In order:
 *  - a join between two parts that is cut out (J4), whose edge is the voice's and nothing else's;
 *  - the pause between the decoded words;
 *  - the sentence check, whose banked answers are bound to the cut it was asked about, so every rule that may move
 *    the cut comes after it;
 *  - past the Amen that closes the item before, whatever placed the start;
 *  - past a sentence the word times dropped, only where the check was not asked, since its answer settles the sentence;
 *  - past a dropped word that is still sounding, on a cut still in the pause;
 *  - with no decoded words, the whole transcript lines the start falls inside.
 *
 * The song before it, sentence starts and dead feed are judged afterwards, in {@see OutputPasses}.
 */
class SpokenStartPlanner
{
    public function __construct(
        private readonly ClosingAmen $closingAmen,
        private readonly DroppedSentence $droppedSentence,
        private readonly DroppedWords $droppedWords,
        private readonly SentenceCheckedEdge $sentenceCheckedEdge,
        private readonly SplitJoin $splitJoin,
        private readonly WordPlacedEdge $wordPlacedEdge,
    ) {}

    /** @param array{start_time: float, end_time: float} $span The part as planned so far */
    public function plan(OutputToPlan $output, int $index, array $span): ?EdgeDecision
    {
        $evidence = $output->evidence;
        $cues = $output->cues;
        $original = $span['start_time'];
        $atSplitJoin = false;
        if ($output->meetsItsNeighbour($index, 'start')) {
            $atSplitJoin = $this->splitJoin->splitsAt($evidence, $original, $output->audioOnly);
            if (! $atSplitJoin) {
                return null;
            }
            $split = $this->splitJoin->place($evidence, $original, 'start');
            if ($split !== null) {
                return SplitJoin::placed($index, 'start', $original, $split);
            }
        }

        $window = $evidence->timingWindow($cues, $original);
        $words = $window === null ? [] : $this->splitJoin->wordsBeside($evidence, $window, $atSplitJoin);
        if ($window === null || $words === []) {
            $time = WholeLines::around($cues, $original, 'start');

            return $time === $original && $window === null ? null : WholeLines::placed($index, 'start', $cues, $original, $window, ['time' => $time]);
        }

        $decision = $this->wordPlacedEdge->place($evidence, $words, $window, $cues, $original, 'start', songEnds: false);
        $reason = isset($decision['candidate_anchors']) ? EdgeReason::AmbiguousCueAnchor : EdgeReason::WordPause;
        $sentenceCheck = null;
        if ($reason === EdgeReason::WordPause) {
            [$decision, $sentenceCheck] = $this->sentenceCheckedEdge->apply($evidence, $cues, $words, $window, $original, 'start', $decision);
            $reason = $sentenceCheck['moved'] ?? false ? EdgeReason::SentenceCheck : $reason;
        }
        $decision = $this->closingAmen->after($decision, $words);
        if ($reason === EdgeReason::WordPause && ! ($sentenceCheck['asked'] ?? false)) {
            $decision = $this->droppedSentence->after($evidence, $cues, $original, $decision);
        }
        if ($reason === EdgeReason::WordPause) {
            $decision = $this->droppedWords->afterDroppedWordBeforeSpeech($evidence, $decision);
        }

        return WordPlacedEdge::placed($index, 'start', $original, $words, $window, $decision, $reason, $sentenceCheck);
    }
}
