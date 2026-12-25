<?php

declare(strict_types=1);

namespace App\Services\ChurchService\OutputEdges\OutputPasses;

use App\Services\ChurchService\CueSafeExtractionPlan;
use App\Services\ChurchService\OutputEdges\EdgeReason;
use App\Services\ChurchService\OutputEdges\OutputEdgeEvidence;

/** Refused edges an operator has answered. */
class AnsweredEdges
{
    /**
     * Refused edges an operator has answered, heard from the excerpts of the recording around
     * them: "right" keeps the cut, "cut_at" moves it to the time given. Only an answer given on
     * this evidence applies ({@see CueSafeExtractionPlan::edgeAnswerKey()}); the audit keeps the refusal's reason.
     *
     * @param  list<array{start_time: float, end_time: float}>  $spans
     * @param  list<array<string, mixed>>  $audit
     * @return list<array{start_time: float, end_time: float}>
     */
    public function apply(OutputEdgeEvidence $evidence, array $spans, array &$audit): array
    {
        $answers = $evidence->recorded(CueSafeExtractionPlan::EDGE_ANSWERS_KEY) ?? [];

        if (! is_array($answers) || $answers === []) {
            return $spans;
        }

        foreach ($audit as &$entry) {
            if (EdgeReason::of($entry)?->isUnresolved() !== true) {
                continue;
            }

            $key = CueSafeExtractionPlan::edgeAnswerKey($entry);
            $answer = array_values(array_filter($answers, static fn (mixed $answer): bool => is_array($answer) && ($answer['key'] ?? null) === $key))[0] ?? null;

            if ($answer === null) {
                continue;
            }

            $time = ($answer['decision'] ?? null) === 'cut_at' && is_numeric($answer['time'] ?? null) ? (float) $answer['time'] : (float) $entry['time'];
            $span = $spans[(int) $entry['span_index']];
            $spans[(int) $entry['span_index']] = $entry['edge'] === 'start'
                ? ['start_time' => $time, 'end_time' => $span['end_time']]
                : ['start_time' => $span['start_time'], 'end_time' => $time];
            $entry = [...$entry, 'unresolved_reason' => $entry['reason'], 'reason' => EdgeReason::OperatorAnsweredEdge->value, 'proposed_time' => $entry['time'], 'time' => $time, 'answer' => $answer];
        }
        unset($entry);

        return $spans;
    }
}
