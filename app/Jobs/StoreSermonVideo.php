<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Enums\ProcessingStep;
use App\Models\HistoricImportNestedJob;
use App\Models\MediaProcessingLog;
use App\Services\Processing\MediaProcessingRunTransitionService;
use App\Services\Processing\SermonMetadataIntegrationService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Moves the extracted sermon video to permanent storage and links it to the sermon record.
 *
 * An ordinary step of every service chain, straight after the sermon record is made: when it
 * fails the chain stops, so no sermon is published without its video and nothing deletes the cut.
 */
class StoreSermonVideo extends ProcessingJob implements ShouldQueue
{
    use InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $timeout = 1800;

    /**
     * Give a remote storage write time to settle before its bounded retry.
     *
     * @return list<int>
     */
    public function backoff(): array
    {
        return [60, 300];
    }

    public function __construct(
        private MediaProcessingLog $processingLog,
    ) {
        $this->onQueue(config()->string('media-processing.queues.video', 'video-processing'));
    }

    public function handle(
        SermonMetadataIntegrationService $metadataIntegrationService,
        MediaProcessingRunTransitionService $processingRunTransitions,
    ): void {
        $processingLog = $this->processingLog->fresh();

        if (! $processingLog instanceof MediaProcessingLog) {
            Log::warning('StoreSermonVideo: processing log not found, skipping', [
                'processing_id' => $this->processingLog->processing_id,
            ]);

            return;
        }

        if ($processingLog->isCancelled()) {
            $this->markHistoricNestedJobCancelled($processingLog);

            Log::info('StoreSermonVideo: processing cancelled, skipping video upload', [
                'processing_id' => $processingLog->processing_id,
            ]);

            return;
        }

        if (! $this->prepareHistoricNestedJob($processingLog)) {
            return;
        }

        $sermonId = $processingLog->sermon_id;

        Log::info('StoreSermonVideo: starting video upload', [
            'processing_id' => $processingLog->processing_id,
            'sermon_id' => $sermonId,
        ]);

        try {
            if ($sermonId === null) {
                throw new \RuntimeException('The run has no sermon record to store its video against.');
            }

            $finalVideoPath = $metadataIntegrationService->storeVideoForSermon(
                $processingLog->processing_id,
                $sermonId,
            );

            $metadataIntegrationService->linkVideoToSermon(
                $processingLog->processing_id,
                $sermonId,
                $finalVideoPath,
            );

            /**
             * Record which cut is now on disk, so a later extraction can tell
             * whether it has superseded this video rather than inferring it from
             * whether the store job happens to be marked complete.
             * {@see MediaProcessingLog::recordStoredSermonVideo()}
             */
            $observedDuration = $processingLog->observedSermonMediaDuration();

            if ($observedDuration !== null) {
                $extractedSegments = data_get($processingLog->processing_metadata?->toArray(), 'trim.segments');

                $processingLog->recordStoredSermonVideo(
                    $observedDuration,
                    is_array($extractedSegments) && $extractedSegments !== [] ? $extractedSegments : null,
                );
            }

            $this->markHistoricNestedJobCompleted($processingLog);

            // Until now a retry had to come back here; from now on it can start at the transcript.
            if ($processingLog->current_step === ProcessingStep::SermonSubmitted->value) {
                $processingRunTransitions
                    ->updateStep($processingLog, ProcessingStep::Transcription->value);
            }
        } catch (\Throwable $exception) {
            $this->markHistoricNestedJobRetryable($processingLog, $exception);

            throw $exception;
        }

        Log::info('StoreSermonVideo: video upload complete', [
            'processing_id' => $processingLog->processing_id,
            'sermon_id' => $sermonId,
            'final_video_path' => $finalVideoPath,
        ]);
    }

    protected function logJobFailure(\Throwable $exception): void
    {
        Log::error('StoreSermonVideo: job failed permanently', [
            'processing_id' => $this->processingLog->processing_id,
            'sermon_id' => $this->processingLog->sermon_id,
            'error' => $exception->getMessage(),
            'attempts' => $this->attempts(),
        ]);
    }

    protected function onJobFailure(\Throwable $exception): void
    {
        $nestedJob = $this->historicNestedJob($this->processingLog);
        if ($nestedJob instanceof HistoricImportNestedJob
            && ! in_array($nestedJob->state, ['completed', 'cancelled'], true)) {
            $nestedJob->forceFill([
                'state' => 'failed',
                'error_fingerprint' => $this->errorFingerprint($exception),
                'settled_at' => now(),
            ])->save();
        }

        // The chain has failed the run; a retry starts from the storage.
        app(MediaProcessingRunTransitionService::class)->updateStep(
            $this->processingLog->fresh() ?? $this->processingLog,
            ProcessingStep::SermonSubmitted->value,
        );
    }

    public static function nestedJobKey(string $processingId): string
    {
        return 'store-sermon-video-'.$processingId;
    }

    private function prepareHistoricNestedJob(MediaProcessingLog $processingLog): bool
    {
        $nestedJob = $this->historicNestedJob($processingLog);

        if ($processingLog->historic_import_operation_id === null) {
            return true;
        }

        if (! $nestedJob instanceof HistoricImportNestedJob) {
            throw new \RuntimeException(
                'Historic sermon video storage is not registered for processing ID: '.$processingLog->processing_id,
            );
        }

        if ($nestedJob->state === 'completed' && ! $processingLog->isReExtraction()) {
            Log::info('StoreSermonVideo: historic storage already completed, skipping duplicate', [
                'processing_id' => $processingLog->processing_id,
                'sermon_id' => $processingLog->sermon_id,
            ]);

            return false;
        }

        if ($nestedJob->state === 'failed' && ! $processingLog->isReExtraction()) {
            throw new \RuntimeException(
                'Historic sermon video storage has already failed permanently for processing ID: '
                .$processingLog->processing_id,
            );
        }

        $nestedJob->forceFill([
            'state' => 'running',
            'attempts' => $nestedJob->attempts + 1,
            'error_fingerprint' => null,
            'settled_at' => null,
        ])->save();

        return true;
    }

    private function markHistoricNestedJobCompleted(MediaProcessingLog $processingLog): void
    {
        $nestedJob = $this->historicNestedJob($processingLog);

        if (! $nestedJob instanceof HistoricImportNestedJob) {
            return;
        }

        $nestedJob->forceFill([
            'state' => 'completed',
            'error_fingerprint' => null,
            'settled_at' => now(),
        ])->save();
    }

    private function markHistoricNestedJobRetryable(
        MediaProcessingLog $processingLog,
        \Throwable $exception,
    ): void {
        $nestedJob = $this->historicNestedJob($processingLog);

        if (! $nestedJob instanceof HistoricImportNestedJob) {
            return;
        }

        $nestedJob->forceFill([
            'state' => 'retryable',
            'error_fingerprint' => $this->errorFingerprint($exception),
            'settled_at' => null,
        ])->save();
    }

    private function markHistoricNestedJobCancelled(MediaProcessingLog $processingLog): void
    {
        $nestedJob = $this->historicNestedJob($processingLog);

        if (! $nestedJob instanceof HistoricImportNestedJob
            || $nestedJob->state === 'completed') {
            return;
        }

        $nestedJob->forceFill([
            'state' => 'cancelled',
            'settled_at' => now(),
        ])->save();
    }

    private function historicNestedJob(MediaProcessingLog $processingLog): ?HistoricImportNestedJob
    {
        if ($processingLog->historic_import_operation_id === null) {
            return null;
        }

        return HistoricImportNestedJob::query()
            ->where('historic_import_operation_id', $processingLog->historic_import_operation_id)
            ->where('media_processing_log_id', $processingLog->id)
            ->where('job_key', self::nestedJobKey($processingLog->processing_id))
            ->where('job_type', self::class)
            ->first();
    }

    private function errorFingerprint(\Throwable $exception): string
    {
        return hash('sha256', $exception::class."\0".$exception->getMessage());
    }
}
