<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Models\MediaProcessingLog;
use App\Services\Processing\ProcessingPipelineBuilder;

/** Builds each pipeline from {@see ProcessingRunStepJob}s, named after the start that queued them. */
class ProcessingRunStepPipeline extends ProcessingPipelineBuilder
{
    public static string $start = 'old';

    public function buildAudioPipeline(MediaProcessingLog $log): array
    {
        return self::steps($log, self::$start.' 1', self::$start.' 2', self::$start.' 3');
    }

    public function buildDirectVideoPipeline(MediaProcessingLog $log): array
    {
        return $this->buildAudioPipeline($log);
    }

    public function buildAutoTrimVideoPipeline(MediaProcessingLog $log): array
    {
        return $this->buildAudioPipeline($log);
    }

    public function buildLivestreamParallelJobs(MediaProcessingLog $log, bool $resuming = false): array
    {
        return self::steps($log, self::$start.' parallel');
    }

    public function buildLivestreamChainJobs(MediaProcessingLog $log, bool $resuming = false): array
    {
        return self::steps($log, self::$start.' 1');
    }

    public function buildServiceWithoutOwnSermonChainJobs(MediaProcessingLog $log): array
    {
        return self::steps($log, 'tail 1', 'tail 2');
    }

    /** @return list<ProcessingRunStepJob> */
    private static function steps(MediaProcessingLog $log, string ...$steps): array
    {
        return array_map(static fn (string $step): ProcessingRunStepJob => new ProcessingRunStepJob($log, $step), array_values($steps));
    }
}
