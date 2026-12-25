<?php

declare(strict_types=1);

namespace App\Services\ChurchService\OutputEdges;

use App\Services\ChurchService\OutputEdges\WordEdges\SentenceCheckedEdge;
use App\Services\ChurchService\OutputEdges\WordEdges\SongStartSentence;
use App\Services\ChurchService\OutputEdges\WordEdges\WholeLines;
use App\Services\ChurchService\OutputEdges\WordEdges\WordPlacedEdge;

/**
 * Where a song starts, by the words around its detected start. In order:
 *  - the pause between the decoded words;
 *  - past the end of a sentence spoken before it, which moves the pause's cut and so comes after it;
 *  - the sentence check last, and only on a cut still in the pause: its banked answers are bound to that cut;
 *  - with no decoded words, the whole transcript lines the start falls inside.
 *
 * The song's music, dead feed and the song before it are judged afterwards, in {@see OutputPasses}.
 */
class SongStartPlanner
{
    public function __construct(
        private readonly SentenceCheckedEdge $sentenceCheckedEdge,
        private readonly SongStartSentence $songStartSentence,
        private readonly WordPlacedEdge $wordPlacedEdge,
    ) {}

    /** @param array{start_time: float, end_time: float} $span The song as planned so far */
    public function plan(OutputToPlan $output, int $index, array $span): ?EdgeDecision
    {
        if ($output->meetsItsNeighbour($index, 'start')) {
            return null;
        }
        $evidence = $output->evidence;
        $original = $span['start_time'];
        $window = $evidence->timingWindow($output->cues, $original);
        $words = $window === null ? [] : $evidence->decode($window)['words'];

        if ($window === null || $words === []) {
            $time = WholeLines::around($output->cues, $original, 'start');

            return $time === $original && $window === null ? null : WholeLines::placed($index, 'start', $output->cues, $original, $window, ['time' => $time]);
        }

        $decision = $this->wordPlacedEdge->place($evidence, $words, $window, $output->cues, $original, 'start', songEnds: true);
        $afterSentence = $this->songStartSentence->after($output, $words, $window, $original, $span['end_time'], $decision);
        $decision = $afterSentence ?? $decision;
        $reason = match (true) {
            isset($decision['candidate_anchors']) => EdgeReason::AmbiguousCueAnchor,
            $afterSentence !== null => EdgeReason::SongStartSentence,
            default => EdgeReason::WordPause,
        };
        $sentenceCheck = null;
        if ($reason === EdgeReason::WordPause) {
            [$decision, $sentenceCheck] = $this->sentenceCheckedEdge->apply($evidence, $output->cues, $words, $window, $original, 'start', $decision);
            $reason = $sentenceCheck['moved'] ?? false ? EdgeReason::SentenceCheck : $reason;
        }

        return WordPlacedEdge::placed($index, 'start', $original, $words, $window, $decision, $reason, $sentenceCheck);
    }
}
