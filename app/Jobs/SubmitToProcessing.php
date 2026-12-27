<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Data\SermonCreationOptions;
use App\Data\ServiceSermonAbsence;
use App\Enums\ProcessingStep;
use App\Enums\TalkType;
use App\Models\HistoricImportNestedJob;
use App\Models\MediaProcessingLog;
use App\Models\Sermon;
use App\Services\HistoricMedia\HistoricProcessingThroughput;
use App\Services\Processing\MediaProcessingRunTransitionService;
use App\Services\Processing\ProcessingRunOrchestrator;
use App\Services\Processing\RequiredMediaOutputs;
use App\Services\Sermon\BetterSermonRecording;
use App\Services\Sermon\PublicSermonProtection;
use App\Services\Sermon\SermonCreationService;
use App\Traits\ChecksCancellation;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

class SubmitToProcessing implements ShouldQueue
{
    use ChecksCancellation, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $timeout = 1800;

    public function __construct(
        private MediaProcessingLog $processingLog
    ) {}

    public function handle(
        SermonCreationService $sermonCreationService,
        ?MediaProcessingRunTransitionService $processingRunTransitions = null
    ): void {
        $processingRunTransitions ??= app(MediaProcessingRunTransitionService::class);

        if ($this->abortIfCancelled('SubmitToProcessing')) {
            return;
        }

        try {
            // Update status to show sermon processing is starting
            $processingRunTransitions->markAsProcessing($this->processingLog, ProcessingStep::SermonCreation->value);

            Log::info('Starting sermon creation from livestream', [
                'processing_id' => $this->processingLog->processing_id,
                'audio_path' => $this->processingLog->audio_file_path,
            ]);

            if ($this->concludeWithoutSermon()) {
                return;
            }

            if (app(PublicSermonProtection::class)->hold($this->processingLog)) {
                $this->chained = [];

                return;
            }

            if ($this->concludeWithAdoptedSermon()) {
                return;
            }

            if (! $this->processingLog->audio_file_path) {
                throw new \Exception('Sermon audio path not found in processing log');
            }

            // Get sermon disk configuration
            $sermonDisk = config('media-processing.storage.sermon_disk', 'public');
            $diskInstance = Storage::disk($sermonDisk);

            Log::info('Checking for audio file', [
                'processing_id' => $this->processingLog->processing_id,
                'sermon_audio_path' => $this->processingLog->audio_file_path,
                'sermon_disk' => $sermonDisk,
            ]);

            // Use Storage::exists() for all disk types (works for both local and S3)
            if (! $diskInstance->exists($this->processingLog->audio_file_path)) {
                // Additional diagnostics
                $diskExists = Storage::disk($sermonDisk)->exists($this->processingLog->audio_file_path);
                $alternativeFiles = [];
                $parentDirs = [];

                // Look for files in the expected directory
                $expectedDir = dirname($this->processingLog->audio_file_path);
                try {
                    if (Storage::disk($sermonDisk)->exists($expectedDir)) {
                        $alternativeFiles = Storage::disk($sermonDisk)->files($expectedDir);
                    }

                    // Also check parent directories for diagnostic purposes
                    $parentDirs = [
                        'sermons' => Storage::disk($sermonDisk)->exists('sermons') ? Storage::disk($sermonDisk)->files('sermons') : [],
                        'sermons/audio' => Storage::disk($sermonDisk)->exists('sermons/audio') ? Storage::disk($sermonDisk)->files('sermons/audio') : [],
                    ];
                } catch (\Exception $e) {
                    Log::warning('Could not list files in expected directory', [
                        'directory' => $expectedDir,
                        'error' => $e->getMessage(),
                    ]);
                }

                // Check if there are any similar files with the same processing ID
                $processingUuid = explode('_', basename($this->processingLog->audio_file_path))[0];
                $similarFiles = [];
                if ($processingUuid) {
                    try {
                        $allFiles = Storage::disk($sermonDisk)->allFiles('sermons');
                        $similarFiles = array_filter($allFiles, fn ($file) => str_contains($file, $processingUuid));
                    } catch (\Exception $e) {
                        Log::warning('Could not search for similar files', [
                            'processing_uuid' => $processingUuid,
                            'error' => $e->getMessage(),
                        ]);
                    }
                }

                Log::error('Sermon audio file not found - detailed diagnostics', [
                    'processing_id' => $this->processingLog->processing_id,
                    'expected_path' => $this->processingLog->audio_file_path,
                    'relative_path' => $this->processingLog->audio_file_path,
                    'disk_exists_check' => $diskExists,
                    'files_in_expected_dir' => $alternativeFiles,
                    'parent_directory_contents' => $parentDirs,
                    'similar_files_found' => $similarFiles,
                    'processing_log_status' => $this->processingLog->status,
                    'processing_log_error' => $this->processingLog->error_message,
                    'sermon_disk' => $sermonDisk,
                ]);

                throw new \Exception('Sermon audio file not found: '.$this->processingLog->audio_file_path.' - Check logs for detailed diagnostics');
            }

            // Validate that the file is accessible via the public disk for web serving
            if ($sermonDisk === 'public' && ! Storage::disk('public')->exists($this->processingLog->audio_file_path)) {
                throw new \Exception('Sermon audio file not accessible via public disk: '.$this->processingLog->audio_file_path);
            }

            $metadata = [
                'livestream_processing_id' => $this->processingLog->processing_id,
                'original_filename' => $this->processingLog->original_filename,
                'segment_start_time' => $this->processingLog->sermon_start_time,
                'segment_end_time' => $this->processingLog->sermon_end_time,
                'video_file_path' => $this->processingLog->video_file_path,
            ];

            $existingSermon = $this->resolveExistingLivestreamSermon();

            if ($existingSermon instanceof Sermon) {
                $sermon = $this->refreshExistingLivestreamSermon($existingSermon);
                $sermonId = $sermon->id;

                Log::info('Refreshing existing sermon record from livestream reprocessing', [
                    'processing_id' => $this->processingLog->processing_id,
                    'sermon_id' => $sermonId,
                    'sermon_title' => $sermon->title,
                ]);
            } else {
                // Create sermon using unified service
                $options = SermonCreationOptions::fromLivestream($this->processingLog, $metadata);
                $sermon = $sermonCreationService->createSermon($this->processingLog, $options);
                $sermonId = $sermon->id;

                // Update this processing log with the sermon ID immediately
                $this->processingLog->update(['sermon_id' => $sermonId]);

                Log::info('Created sermon record directly from livestream', [
                    'processing_id' => $this->processingLog->processing_id,
                    'sermon_id' => $sermonId,
                    'sermon_title' => $sermon->title,
                ]);
            }

            // A sermon cut as audio has no video to store.
            $storesVideo = app(RequiredMediaOutputs::class)->requiresMainVideo($this->processingLog);

            if ($storesVideo) {
                $this->registerHistoricVideoStorage();
                $this->ensureVideoStorageFollows();
            }

            // Validate that the sermon record has a valid audio file path
            if ($sermonId) {
                $sermon = Sermon::query()->find($sermonId);
                if ($sermon && $sermon->audio_file_path) {
                    // Verify the audio file is accessible for web serving
                    if (! Storage::disk('public')->exists($sermon->audio_file_path)) {
                        Log::warning('Sermon audio file may not be web-accessible', [
                            'sermon_id' => $sermonId,
                            'filename' => $sermon->audio_file_path,
                            'processing_id' => $this->processingLog->processing_id,
                        ]);
                    }
                }
            }

            $processingRunTransitions->updateRunFields($this->processingLog, [
                'sermon_id' => $sermonId,
                // The run stays at this step until StoreSermonVideo finishes, so a retry stores the video.
                'current_step' => $storesVideo ? ProcessingStep::SermonSubmitted->value : ProcessingStep::Transcription->value,
                'processing_metadata' => array_merge(
                    $this->processingLog->processing_metadata?->toArray() ?? [],
                    ['sermon_creation_completed_at' => now()->toISOString()]
                ),
            ]);

            Log::info('Sermon creation from livestream completed', [
                'processing_id' => $this->processingLog->processing_id,
                'sermon_id' => $sermonId,
            ]);

            // Job chain will automatically proceed to transcription job

        } catch (\Exception $e) {
            Log::error('Sermon creation from livestream failed', [
                'processing_id' => $this->processingLog->processing_id,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            $processingRunTransitions->markAsFailed($this->processingLog, 'Sermon creation from livestream failed: '.$e->getMessage());

            // Cleanup will be handled by the chain failure handler

            throw $e;
        }
    }

    public function failed(\Throwable $exception): void
    {
        Log::error('SubmitToProcessing job failed permanently', [
            'processing_id' => $this->processingLog->processing_id,
            'error' => $exception->getMessage(),
            'attempts' => $this->attempts(),
        ]);

        app(MediaProcessingRunTransitionService::class)->markAsFailed(
            $this->processingLog,
            'Sermon creation from livestream failed after '.$this->tries.' attempts: '.$exception->getMessage()
        );

        // Cleanup will be handled by the chain failure handler
    }

    /**
     * A run of a service with no sermon never comes here from extraction, but a retry can bring it:
     * a cleanup that refused to run leaves its run at this step. It ends as extraction ends it.
     */
    private function concludeWithoutSermon(): bool
    {
        if (! $this->processingLog->assertedSermonAbsence() instanceof ServiceSermonAbsence) {
            return false;
        }

        Log::info('Sermon creation skipped: the detected structure asserts this service held no sermon', [
            'processing_id' => $this->processingLog->processing_id,
        ]);

        $this->chained = [];
        app(ProcessingRunOrchestrator::class)->concludeWithoutOwnSermon($this->processingLog);

        return true;
    }

    /**
     * A run resumed here after its cut (894) meets the better recording's sermon at creation
     * rather than extraction: it adopts that sermon as {@see ExtractSermon} would, instead of
     * failing on its custody, and its cut is left for cleanup.
     */
    private function concludeWithAdoptedSermon(): bool
    {
        $duration = $this->processingLog->sermonDurationForRecord()
            ?? (float) $this->processingLog->sermon_end_time - (float) $this->processingLog->sermon_start_time;
        $recordings = app(BetterSermonRecording::class);
        $adopted = $duration > 0 ? $recordings->holderFor($this->processingLog, $duration) : null;

        if ($adopted === null) {
            return false;
        }

        $recordings->adopt($this->processingLog, $adopted);
        Log::info('Sermon creation skipped: a better recording of the service holds the sermon', [
            'processing_id' => $this->processingLog->processing_id,
            'sermon_id' => $adopted['sermon']->id,
            'holder_processing_id' => $adopted['holder']->processing_id,
        ]);

        $this->chained = [];
        app(ProcessingRunOrchestrator::class)->concludeWithoutOwnSermon($this->processingLog);

        return true;
    }

    private function refreshExistingLivestreamSermon(Sermon $sermon): Sermon
    {
        $updates = [
            'audio_file_path' => $this->processingLog->audio_file_path,
            ...(filled($this->processingLog->audio_file_path) ? $sermon->recordingRecoveredAttributes() : []),
            'source_type' => SermonCreationOptions::serviceSourceType($this->processingLog),
            'livestream_processing_id' => $this->processingLog->processing_id,
            'segment_start_time' => $this->processingLog->sermon_start_time,
            'segment_end_time' => $this->processingLog->sermon_end_time,
        ];

        $duration = $this->processingLog->sermonDurationForRecord();

        if ($duration !== null) {
            $updates['duration'] = $duration;
        }

        $audioDuration = $this->processingLog->sermonAudioDurationForRecord();

        if ($audioDuration !== null) {
            $updates['audio_duration'] = $audioDuration;
        }

        $sermon->update($updates);

        return $sermon->fresh() ?? $sermon;
    }

    /** The sermon this run already made. Its talks are saved as sermons too, and may come first (32823). */
    private function resolveExistingLivestreamSermon(): ?Sermon
    {
        $existingSermon = $this->processingLog->sermon;

        if ($existingSermon instanceof Sermon) {
            return $existingSermon;
        }

        return Sermon::query()
            ->where('livestream_processing_id', $this->processingLog->processing_id)
            ->where('content_type', TalkType::Sermon)
            ->latest('id')
            ->first();
    }

    /**
     * A chain queued before #1504 was deployed has no storage step, so put one next. Delete this
     * once every run queued before that release has finished.
     */
    private function ensureVideoStorageFollows(): void
    {
        foreach ($this->chained as $job) {
            if (str_contains($job, StoreSermonVideo::class)) {
                return;
            }
        }

        $videoJob = new StoreSermonVideo($this->processingLog);
        $historicQueue = app(HistoricProcessingThroughput::class)->historicQueueFor(StoreSermonVideo::class);

        if ($historicQueue !== null) {
            $videoJob->onQueue($historicQueue);
        }

        $this->prependToChain($videoJob);
    }

    /** Record the storage step as the operation's own work, so its audit waits for it. */
    private function registerHistoricVideoStorage(): void
    {
        $operationId = $this->processingLog->historic_import_operation_id;

        if ($operationId === null) {
            return;
        }

        $nestedJob = HistoricImportNestedJob::query()->firstOrNew([
            'historic_import_operation_id' => $operationId,
            'job_key' => StoreSermonVideo::nestedJobKey($this->processingLog->processing_id),
        ]);

        if ($nestedJob->exists
            && ($nestedJob->media_processing_log_id !== $this->processingLog->id
                || $nestedJob->job_type !== StoreSermonVideo::class)) {
            throw new \RuntimeException(
                'Historic sermon video storage is owned by a different processing run: '
                .$this->processingLog->processing_id,
            );
        }

        if ($nestedJob->exists && $nestedJob->state === 'completed' && ! $this->processingLog->isReExtraction()) {
            return;
        }

        if ($nestedJob->exists && in_array($nestedJob->state, ['queued', 'running', 'retryable'], true)) {
            return;
        }

        if ($nestedJob->exists && ! in_array($nestedJob->state, ['failed', 'cancelled', 'completed'], true)) {
            throw new \RuntimeException(
                "Historic sermon video storage has an unknown nested state '{$nestedJob->state}' for processing ID: "
                .$this->processingLog->processing_id,
            );
        }

        $nestedJob->forceFill([
            'media_processing_log_id' => $this->processingLog->id,
            'job_type' => StoreSermonVideo::class,
            'state' => 'queued',
            'attempts' => 0,
            'error_fingerprint' => null,
            'dispatched_at' => now(),
            'settled_at' => null,
        ])->save();
    }
}
