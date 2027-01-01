<?php

declare(strict_types=1);

namespace App\Services\Processing;

use App\Enums\TalkType;
use App\Models\MediaProcessingLog;
use App\Models\Sermon;
use Illuminate\Support\Arr;

/**
 * @phpstan-import-type RetryPlan from ProcessingPhaseRegistry
 */
class ProcessingPhaseResetService
{
    /**
     * @param  RetryPlan  $retryPlan
     */
    public function resetForRetry(MediaProcessingLog $processingLog, array $retryPlan): void
    {
        $resetScope = $retryPlan['reset_scope'] ?? 'none';

        match ($resetScope) {
            'analyze_segments' => $this->resetAnalyzeSegments($processingLog),
            'service_structure_validation' => $this->resetServiceStructureValidation($processingLog),
            'submit_to_processing' => $this->resetSubmitToProcessing($processingLog),
            default => null,
        };
    }

    private function resetServiceStructureValidation(MediaProcessingLog $processingLog): void
    {
        $processingLog->writeProcessingMetadata(static fn (array $metadata): array => Arr::except($metadata, 'manual_review'));
    }

    private function resetAnalyzeSegments(MediaProcessingLog $processingLog): void
    {
        $processingLog->segments()->delete();

        $processingLog->update([
            'sermon_start_time' => null,
            'sermon_end_time' => null,
            'threshold_method' => null,
            'adaptive_threshold' => null,
            'rms_stats' => null,
        ]);
    }

    private function resetSubmitToProcessing(MediaProcessingLog $processingLog): void
    {
        $existingSermon = $processingLog->sermon;

        if (! $existingSermon instanceof Sermon) {
            $existingSermon = Sermon::query()
                ->where('livestream_processing_id', $processingLog->processing_id)
                // A talk the run published carries its processing id too, and is never its sermon.
                ->where('content_type', TalkType::Sermon)
                ->latest('id')
                ->first();
        }

        $processingLog->writeProcessingMetadata(
            static fn (array $metadata): array => Arr::except($metadata, ['final_video_path', 'sermon_creation_completed_at']),
            $existingSermon instanceof Sermon ? ['sermon_id' => $existingSermon->id] : [],
        );
    }
}
