<?php

declare(strict_types=1);

namespace App\Services\Sermon;

use App\Data\LivestreamProcessingResult;
use App\Data\ProcessingResult;
use App\Data\ServiceSourceMap;
use App\Data\ServiceSourcePart;
use App\Data\StandardProcessingResponse;
use App\Enums\MediaType;
use App\Enums\ProcessingIntent;
use App\Enums\SermonService;
use App\Models\HistoricImportOperation;
use App\Models\LivestreamSegment;
use App\Models\MediaProcessingLog;
use App\Services\Media\MediaCodecFingerprint;
use App\Services\Media\ServiceSourceAssembler;
use App\Services\Media\SourceMediaCapabilityProbe;
use App\Services\Media\Video\VideoSegmentationService;
use App\Services\Media\Video\VideoStorageService;
use App\Services\Processing\ProcessingInitiator;
use App\Services\Processing\ProcessingRunOrchestrator;
use App\Traits\SanitizesLogData;
use Exception;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Service for orchestrating the livestream media processing lifecycle.
 *
 * This service serves as the primary entry point for livestream video uploads,
 * managing the sequence of storage validation, temporary file persistence,
 * metadata extraction, and the initiation of the background processing pipeline.
 * It also provides methods for managing active processing runs (retry, cancel)
 * and retrieving their current status and results.
 */
class LivestreamSegmentationService
{
    use SanitizesLogData;

    public function __construct(
        private readonly VideoStorageService $storageService,
        private readonly VideoSegmentationService $segmentationService,
        private readonly ProcessingInitiator $processingInitiator,
        private readonly ProcessingRunOrchestrator $orchestrator,
    ) {}

    /**
     * Entry point for all livestream video uploads.
     *
     * Validates available storage space (requiring 2x file size), stores the
     * file temporarily, extracts initial metadata, and initiates the
     * background processing pipeline.
     *
     * @param  UploadedFile  $videoFile  The uploaded video file
     * @param  string|null  $clientFileDate  Optional date provided by the client
     * @param  string|null  $fileHash  Pre-computed file hash for deduplication
     * @param  string|null  $dedupKey  Pre-built deduplication key
     * @param  SermonService|null  $serviceOverride  Operator-selected service; when set, overrides automatic detection
     * @param  string|null  $serviceDateOverride  Server-derived service date; when set, overrides inferred recording dates
     * @return ProcessingResult The result of the initiation attempt
     *
     * @throws Exception If storage space is insufficient or video format is invalid
     * @throws RuntimeException If storage service fails to return required file paths
     */
    /**
     * @param  array<string, mixed>  $processingMetadata
     * @param  MediaType  $medium  what was uploaded: a livestream, or a whole service recorded as
     *                             sound only (an audio upload with the whole-service intent), whose
     *                             probed capabilities decide its outputs before anything is cut
     */
    public function startProcessing(UploadedFile $videoFile, ?string $clientFileDate = null, ?string $fileHash = null, ?string $dedupKey = null, ?SermonService $serviceOverride = null, ?string $serviceDateOverride = null, array $processingMetadata = [], MediaType $medium = MediaType::Livestream): ProcessingResult
    {
        try {
            Log::info('Starting livestream processing', $this->sanitizeArrayForLog([
                'original_filename' => $videoFile->getClientOriginalName(),
                'file_size' => $videoFile->getSize(),
                'client_file_date' => $clientFileDate,
            ]));

            if (! $this->storageService->validateStorageSpace($videoFile->getSize())) {
                throw new Exception('Insufficient storage space for processing');
            }

            $historicImport = $processingMetadata['historic_import'] ?? null;
            $stagedDerivative = is_array($historicImport)
                ? ($historicImport['staged_derivative'] ?? null)
                : null;

            if (is_array($historicImport) && array_key_exists('staged_derivative', $historicImport)) {
                if (! is_array($stagedDerivative)) {
                    throw new RuntimeException('Historic derivative adoption metadata is invalid.');
                }

                $uploadResult = $this->storageService->adoptHistoricStagedVideo(
                    $videoFile,
                    $stagedDerivative,
                    $historicImport,
                    $dedupKey ?? '',
                );
            } else {
                $expectedHistoricSourceSize = $this->approvedHistoricSourceSize($historicImport);
                $uploadResult = $expectedHistoricSourceSize === null
                    ? $this->storageService->storeUploadedVideo($videoFile)
                    : $this->storageService->storeUploadedVideo($videoFile, $expectedHistoricSourceSize);
            }

            return $this->beginRun($videoFile, $uploadResult, $clientFileDate, $fileHash, $dedupKey, $serviceOverride, $serviceDateOverride, $processingMetadata, $medium);

        } catch (Exception $e) {
            Log::error('Failed to start livestream processing', $this->sanitizeArrayForLog([
                'error' => $e->getMessage(),
                'trace' => self::sanitizeStackTrace($e->getTraceAsString()),
                'original_filename' => $videoFile->getClientOriginalName(),
            ]));

            throw $e;
        }
    }

    /**
     * Entry point for a whole service recorded as sound in more than one part
     * (two sides of a tape, a recorder restarted mid-service), given in playing
     * order. The parts are joined sample-exact into one lossless working source
     * that every step reads, and the run records where each part sits on it, so
     * nothing is inferred across a join. The stored copies of the parts are
     * removed once the working source is verified; it holds all their samples.
     *
     * @param  list<UploadedFile>  $parts  in playing order
     * @param  list<string>  $partHashes  each part's sha256, in the same order
     * @param  string  $membershipHash  identity of the ordered membership
     * @param  array<string, mixed>  $processingMetadata
     */
    public function startPartsProcessing(array $parts, array $partHashes, string $membershipHash, ?string $clientFileDate = null, ?string $dedupKey = null, ?SermonService $serviceOverride = null, ?string $serviceDateOverride = null, array $processingMetadata = []): ProcessingResult
    {
        if (count($parts) < 2 || count($parts) !== count($partHashes)) {
            throw new RuntimeException('A service in parts needs at least two parts, each with its hash.');
        }

        $totalBytes = array_sum(array_map(static fn (UploadedFile $part): int => (int) $part->getSize(), $parts));

        // The parts and the working source sit on the temp disk together while it is built.
        if (! $this->storageService->validateStorageSpace($totalBytes * 2)) {
            throw new Exception('Insufficient storage space for processing');
        }

        $disk = (string) config('media-processing.storage.temp_disk', 'local');
        $storedParts = [];
        $workingPath = 'livestream/temp/'.Str::uuid()->toString().'.flac';
        // Once a run row names the working source it is the run's to keep: a failure to dispatch
        // after that must leave it for the retry the deduplicated resubmission resolves to.
        $runOwnsWorkingSource = false;

        try {
            $sourceParts = [];

            foreach ($parts as $index => $part) {
                $stored = $this->storageService->storeUploadedVideo($part);
                $storedParts[] = $stored['temp_path'];
                $sourceParts[] = new ServiceSourcePart(
                    ordinal: $index + 1,
                    sourceKey: $part->getClientOriginalName(),
                    absolutePath: $stored['full_path'],
                    sha256: $partHashes[$index],
                    bytes: (int) filesize($stored['full_path']),
                );
            }

            $assembled = app(ServiceSourceAssembler::class)->assemble($sourceParts, Storage::disk($disk)->path($workingPath));
            $map = $assembled['map'];

            return $this->beginRun($parts[0], [
                'temp_path' => $workingPath,
                'full_path' => $assembled['working_path'],
                'original_filename' => $parts[0]->getClientOriginalName(),
                'file_size' => (int) $map->workingBytes,
                'mime_type' => 'audio/flac',
            ], $clientFileDate, $membershipHash, $dedupKey, $serviceOverride, $serviceDateOverride, $processingMetadata, MediaType::Audio, $map,
                onPersisted: static function () use (&$runOwnsWorkingSource): void {
                    $runOwnsWorkingSource = true;
                });
        } catch (Exception $e) {
            Log::error('Failed to start processing a service in parts', $this->sanitizeArrayForLog([
                'error' => $e->getMessage(),
                'parts' => array_map(static fn (UploadedFile $part): string => $part->getClientOriginalName(), $parts),
            ]));

            throw $e;
        } finally {
            foreach ($storedParts as $storedPart) {
                Storage::disk($disk)->delete($storedPart);
            }

            if (! $runOwnsWorkingSource) {
                Storage::disk($disk)->delete($workingPath);
            }
        }
    }

    /**
     * Create the run for a source already on the temp disk and start its chain.
     *
     * @param  array{temp_path: string, full_path: string, original_filename: string, file_size: int, mime_type: string|null}  $uploadResult
     * @param  array<string, mixed>  $processingMetadata
     * @param  (callable(): void)|null  $onPersisted  told once the run row names the source
     */
    private function beginRun(UploadedFile $videoFile, array $uploadResult, ?string $clientFileDate, ?string $fileHash, ?string $dedupKey, ?SermonService $serviceOverride, ?string $serviceDateOverride, array $processingMetadata, MediaType $medium, ?ServiceSourceMap $sourceMap = null, ?callable $onPersisted = null): ProcessingResult
    {
        $fullPath = $uploadResult['full_path'];
        $tempPath = $uploadResult['temp_path'];
        // A failed probe is a failure, never "no picture" (audio-only plan §11.1).
        $capabilities = $medium === MediaType::Audio ? app(SourceMediaCapabilityProbe::class)->probe($fullPath) : null;

        if ($capabilities !== null && ! $capabilities->hasAudio) {
            throw new Exception('The recording has no audio stream to process.');
        }

        if ($capabilities === null && ! $this->segmentationService->validateVideoFile($fullPath)) {
            throw new Exception('Invalid video file format');
        }

        $metadata = $this->segmentationService->getVideoMetadata($fullPath);

        $processingMetadata = $this->withStagedCodecFingerprint($processingMetadata, $fullPath);

        $additionalLogData = [
            'source_file_path' => $tempPath,
            'file_size' => $uploadResult['file_size'],
            // An assembled source's length is its counted samples, not a container's estimate.
            'duration' => $sourceMap?->durationSeconds() ?? $metadata['duration'],
            'file_hash' => $fileHash,
            'dedup_key' => $dedupKey,
            'processing_metadata' => array_merge($processingMetadata, [
                'upload_time' => now()->toISOString(),
                'format_details' => $metadata,
                'mime_type' => $uploadResult['mime_type'],
                'file_format' => pathinfo($tempPath, PATHINFO_EXTENSION),
            ]),
        ];

        if ($medium === MediaType::Audio) {
            $additionalLogData['processing_intent'] = ProcessingIntent::WholeService;
        }

        $processingLog = $this->processingInitiator->initiateProcessing(
            $videoFile,
            $medium,
            $clientFileDate,
            $additionalLogData,
            serviceOverride: $serviceOverride,
            serviceDateOverride: $serviceDateOverride,
        );

        if ($onPersisted !== null && $processingLog->exists) {
            $onPersisted();
        }

        $historicOperationId = data_get($processingMetadata, 'historic_import.operation_id');

        if (is_string($historicOperationId)) {
            $operation = HistoricImportOperation::query()->where('operation_id', $historicOperationId)->first();

            if (! $operation instanceof HistoricImportOperation || $operation->notification_mode !== 'external_disabled') {
                throw new RuntimeException('Historic processing operation binding is missing or does not suppress external notifications.');
            }

            $processingLog->historic_import_operation_id = $operation->id;
            $processingLog->save();
        }

        if ($capabilities !== null) {
            $processingLog->putSourceCapabilities($capabilities);
        }

        if ($sourceMap !== null) {
            $processingLog->putServiceSourceMap($sourceMap);
        }

        $this->orchestrator->start($processingLog);

        Log::info('Livestream processing initiated', $this->sanitizeArrayForLog([
            'processing_id' => $processingLog->processing_id,
            'log_id' => $processingLog->id,
        ]));

        return ProcessingResult::success(
            processingId: $processingLog->processing_id,
            message: 'Livestream processing initiated successfully'
        );
    }

    /** @param array<string, mixed>|null $historicImport */
    /**
     * Fill a deferred historic codec fingerprint from the staged copy.
     *
     * The importer leaves this to us for a single-source dispatch so the pass
     * never opens the removable archive just to describe streams. By this point
     * the source-to-staging copy is closed and size-verified, so the staged file
     * is the same bytes and is the cheap one to read.
     *
     * @param  array<string, mixed>  $processingMetadata
     * @return array<string, mixed>
     */
    private function withStagedCodecFingerprint(array $processingMetadata, string $stagedFullPath): array
    {
        $historicImport = $processingMetadata['historic_import'] ?? null;

        if (! is_array($historicImport)
            || ($historicImport['codec_fingerprint_source'] ?? null) !== 'staged_copy') {
            return $processingMetadata;
        }

        $historicImport['codec_fingerprint'] = app(MediaCodecFingerprint::class)->for($stagedFullPath);
        $processingMetadata['historic_import'] = $historicImport;

        return $processingMetadata;
    }

    /** @param array<string, mixed>|null $historicImport */
    private function approvedHistoricSourceSize(?array $historicImport): ?int
    {
        if (($historicImport['sha256_basis'] ?? null) !== 'approved_manifest_not_reverified_at_dispatch') {
            return null;
        }

        $sources = $historicImport['sources'] ?? null;

        if (! is_array($sources) || count($sources) !== 1 || ! array_is_list($sources)) {
            return null;
        }

        $size = $sources[0]['size'] ?? null;

        return is_int($size) && $size >= 0 ? $size : null;
    }

    /**
     * Restart a failed or cancelled livestream processing run.
     *
     * Ensures the record exists and is in a retryable state before
     * re-dispatching the processing jobs.
     *
     * @param  string  $processingId  The unique processing identifier
     * @return LivestreamProcessingResult The updated processing result
     *
     * @throws Exception If record not found or status is not retryable
     */
    public function retryProcessing(string $processingId): LivestreamProcessingResult
    {
        $processingLog = MediaProcessingLog::query()
            ->where('processing_id', $processingId)
            ->wholeService()
            ->first();

        if (! $processingLog) {
            throw new Exception('Processing record not found');
        }

        if (! $processingLog->status->isRetryable()) {
            throw new Exception('Only failed or cancelled processing can be retried');
        }

        $this->orchestrator->retry($processingLog);

        return $this->buildProcessingResult($processingLog->fresh() ?? $processingLog);
    }

    /**
     * Attempt to cancel an active livestream processing run.
     *
     * @param  string  $processingId  The unique processing identifier
     * @return bool True if cancellation was successful
     *
     * @throws Exception If record not found or already complete
     */
    public function cancelProcessing(string $processingId): bool
    {
        $processingLog = MediaProcessingLog::query()
            ->where('processing_id', $processingId)
            ->wholeService()
            ->first();

        if (! $processingLog) {
            throw new Exception('Processing record not found');
        }

        if ($processingLog->isComplete()) {
            throw new Exception('Cannot cancel completed processing');
        }

        return $this->orchestrator->cancel($processingLog);
    }

    /**
     * Retrieve the current processing status for a given ID.
     *
     * Eager-loads associated segments and sermon records to provide a
     * comprehensive state snapshot.
     *
     * @param  string  $processingId  The unique processing identifier
     * @return StandardProcessingResponse The current state snapshot
     *
     * @throws Exception If the processing record is not found
     */
    public function getProcessingStatus(string $processingId): StandardProcessingResponse
    {
        $processingLog = MediaProcessingLog::query()
            ->where('processing_id', $processingId)
            ->with(['segments', 'sermon'])
            ->first();

        if (! $processingLog) {
            throw new Exception('Processing record not found');
        }

        return StandardProcessingResponse::fromProcessingLog($processingLog);
    }

    /**
     * Retrieve detailed results for a given livestream processing ID.
     *
     * Similar to getProcessingStatus but returns a specialized
     * LivestreamProcessingResult DTO with segment-level detail.
     *
     * @param  string  $processingId  The unique processing identifier
     * @return LivestreamProcessingResult The detailed results
     *
     * @throws Exception If the processing record is not found
     */
    public function getProcessingResult(string $processingId): LivestreamProcessingResult
    {
        $processingLog = MediaProcessingLog::query()
            ->where('processing_id', $processingId)
            ->with(['segments', 'sermon'])
            ->first();

        if (! $processingLog) {
            throw new Exception('Processing record not found');
        }

        return $this->buildProcessingResult($processingLog);
    }

    /**
     * Get a high-level summary of all livestream processing activity.
     *
     * Returns counts for each status and the overall success rate.
     *
     * @return array{
     *     total_processing_requests: int,
     *     pending: int,
     *     processing: int,
     *     completed: int,
     *     failed: int,
     *     success_rate: float|int
     * }
     */
    public function getProcessingSummary(): array
    {
        $total = MediaProcessingLog::query()->livestream()->count();
        $pending = MediaProcessingLog::query()->livestream()->where('status', 'pending')->count();
        $processing = MediaProcessingLog::query()->livestream()->where('status', 'processing')->count();
        $completed = MediaProcessingLog::query()->livestream()->where('status', 'completed')->count();
        $failed = MediaProcessingLog::query()->livestream()->where('status', 'failed')->count();

        return [
            'total_processing_requests' => $total,
            'pending' => $pending,
            'processing' => $processing,
            'completed' => $completed,
            'failed' => $failed,
            'success_rate' => $total > 0 ? round(($completed / $total) * 100, 2) : 0,
        ];
    }

    private function buildProcessingResult(MediaProcessingLog $processingLog): LivestreamProcessingResult
    {
        $processingMetadata = $processingLog->processing_metadata?->toArray() ?? [];

        $segments = $processingLog->segments->map(function (LivestreamSegment $segment) {
            return new \App\Data\LivestreamSegment(
                startTime: (float) ($segment->start_time ?? 0.0),
                endTime: (float) ($segment->end_time ?? 0.0),
                duration: (float) ($segment->duration ?? 0.0),
                classification: $segment->classification->value,
                avgRms: (float) ($segment->avg_rms ?? 0.0),
                peakRms: (float) ($segment->peak_rms ?? 0.0),
                isSermonCandidate: $segment->is_sermon_candidate,
                segmentOrder: (int) ($segment->segment_order ?? 0),
                metadata: $segment->metadata,
            );
        })->toArray();

        $segmentsSummary = null;
        if ($processingLog->segments->isNotEmpty()) {
            $segmentsSummary = LivestreamSegment::getSegmentsSummary($processingLog->id);
        }

        return new LivestreamProcessingResult(
            processingId: $processingLog->processing_id,
            status: $processingLog->status->value,
            originalFilename: $processingLog->original_filename,
            fileSize: (int) ($processingLog->file_size ?? 0),
            fileFormat: is_string($processingMetadata['file_format'] ?? null)
                ? $processingMetadata['file_format']
                : 'unknown',
            duration: $processingLog->duration,
            sermonStartTime: $processingLog->sermon_start_time,
            sermonEndTime: $processingLog->sermon_end_time,
            sermonId: $processingLog->sermon_id,
            errorMessage: $processingLog->error_message,
            processingMetadata: $processingMetadata,
            startedAt: $processingLog->started_at?->toISOString(),
            completedAt: $processingLog->completed_at?->toISOString(),
            segments: $segments,
            segmentsSummary: $segmentsSummary,
        );
    }
}
