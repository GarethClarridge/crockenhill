<?php

declare(strict_types=1);

namespace App\Services\ChurchService\OutputEdges\OutputPasses;

use App\Exceptions\OutputEdgeTimingsMissing;
use App\Services\ChurchService\OutputEdges\EdgeReason;
use App\Services\ChurchService\OutputEdges\OutputEdgeEvidence;
use App\Services\ChurchService\OutputEdges\WordEdges\SentenceCheckedEdge;
use App\Services\ChurchService\OutputEdges\WordEdges\WordPlacedEdge;
use App\Services\ChurchService\SpokenEdgeSentenceCheck;

/** The sentence check on an opening the dead-feed rule exposed. */
class DeadFeedOpeningCheck
{
    public function __construct(
        private readonly SentenceCheckedEdge $sentenceCheckedEdge,
        private readonly SpokenEdgeSentenceCheck $spokenEdgeSentenceCheck,
        private readonly WordPlacedEdge $wordPlacedEdge,
    ) {}

    /**
     * A muted recording can open on a microphone check (957). Check the opening the dead-feed
     * rule actually exposes, after that rule, using the same banked identity as the edge step.
     * An opening whose words were never decoded says so on its edge (`unchecked`), so that it is
     * not taken for one the check passed (#1523).
     *
     * @param  list<array{start: float, end: float, text: string}>  $cues
     * @param  list<array{start_time: float, end_time: float}>  $spans
     * @param  list<array<string, mixed>>  $audit
     * @return list<array{start_time: float, end_time: float}>
     */
    public function apply(OutputEdgeEvidence $evidence, array $cues, array $spans, array &$audit): array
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
            $evidence->askAround($cues, $original);
            $placed = $this->wordPlacedEdge->read($evidence, $cues, $original, 'start');
            if ($placed === null) {
                if ($this->wordsMissing($evidence, $cues, $original) && $this->spokenEdgeSentenceCheck->canCheck($evidence, $original, 'start', deadFeedOpening: true)) {
                    $entry['dead_feed']['unchecked'] = 'words_missing';
                }

                continue;
            }
            $decision = $this->wordPlacedEdge->place($evidence, $placed['words'], $placed['window'], $cues, $original, 'start', songEnds: false);
            [$decision, $check] = $this->sentenceCheckedEdge->apply($evidence, $cues, $placed['words'], $placed['window'], $original, 'start', $decision, deadFeedOpening: true);
            // Only a move inward: the dead feed before this opening holds nothing to take back in.
            if (! ($check['moved'] ?? false) || $decision['time'] <= $original || $decision['time'] >= $span['end_time']) {
                continue;
            }
            $spans[$index] = [...$span, 'start_time' => (float) $decision['time']];
            $entry = [...$entry, ...$decision, 'reason' => EdgeReason::SentenceCheck->value, 'sentence_check' => $check,
                'seconds_moved' => $decision['time'] - $entry['original_time'], 'seconds_added' => abs($decision['time'] - $entry['original_time'])];
        }
        unset($entry);

        return $spans;
    }

    /** @param  list<array{start: float, end: float, text: string}>  $cues */
    private function wordsMissing(OutputEdgeEvidence $evidence, array $cues, float $time): bool
    {
        $window = $evidence->timingWindow($cues, $time);

        if ($window === null) {
            return false;
        }

        try {
            $evidence->decode($window);
        } catch (OutputEdgeTimingsMissing) {
            return true;
        }

        return false;
    }
}
