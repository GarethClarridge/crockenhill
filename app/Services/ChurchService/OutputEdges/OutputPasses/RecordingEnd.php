<?php

declare(strict_types=1);

namespace App\Services\ChurchService\OutputEdges\OutputPasses;

use App\Services\ChurchService\OutputEdges\EdgeDecision;
use App\Services\ChurchService\OutputEdges\EdgeReason;
use App\Services\ChurchService\OutputEdges\OutputToPlan;
use App\Services\Sermon\SermonExtractionPlanResolver;

/** An end past the recording's own, brought back to it. */
class RecordingEnd
{
    /**
     * @param  list<array{start_time: float, end_time: float}>  $spans
     * @param  list<array<string, mixed>>  $audit
     * @return list<array{start_time: float, end_time: float}>
     */
    public function apply(OutputToPlan $output, array $spans, array &$audit): array
    {
        $duration = $output->evidence->duration;
        foreach ($spans as $index => &$span) {
            if ($duration !== null && SermonExtractionPlanResolver::endWithinRecording($span['end_time'], $duration) !== $span['end_time']) {
                $audit[] = EdgeDecision::placed($index, 'end', $span['end_time'], (float) $duration, EdgeReason::SourceEnd)->toArray();
                $span['end_time'] = (float) $duration;
            }
        }

        return $spans;
    }
}
