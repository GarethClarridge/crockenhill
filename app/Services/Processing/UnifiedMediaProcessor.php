<?php

declare(strict_types=1);

namespace App\Services\Processing;

use App\Actions\GetMediaProcessingStatus;
use App\Contracts\ProvidesSafeMessage;
use App\Data\ProcessingResult;
use App\Data\RecordedPart;
use App\Data\RecordedParts;
use App\Data\SermonMetadata;
use App\Data\StandardProcessingResponse;
use App\Data\VideoProcessingOptions;
use App\Enums\MediaType;
use App\Enums\ProcessingIntent;
use App\Enums\ProcessingStatus;
use App\Enums\ProcessingStep;
use App\Enums\SermonService;
use App\Exceptions\InvalidFileException;
use App\Models\MediaProcessingLog;
use App\Services\HistoricMedia\HistoricStagingContextRegistry;
use App\Services\Sermon\LivestreamSegmentationService;
use App\Services\Sermon\PublicSermonProtection;
use App\Traits\SanitizesLogData;
use Illuminate\Contracts\Container\BindingResolutionException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class UnifiedMediaProcessor
{
    use SanitizesLogData;

    /**
     * Orchestrates the complete media processing lifecycle.
     *
     * Serves as the central coordination layer between controllers,
     * initiators, validators, and the background job orchestrator.
     */
    public function __construct(
        private readonly ProcessingInitiator $processingInitiator,
        private readonly MetadataExtractionService $metadataService,
        private readonly MediaValidationService $mediaValidation,
        private readonly ProcessingRunOrchestrator $processingRunOrchestrator,
        private readonly GetMediaProcessingStatus $getMediaProcessingStatus,
        private readonly HistoricStagingContextRegistry $stagingContextRegistry,
    ) {}

    /**
     * Entry point for all media uploads (audio, video, and livestream).
     *
     * Handles deduplication, validation, and dispatches the file to the
     * appropriate processing pipeline based on its MediaType.
     *
     * @param  string  $type  The media type string (audio, video, livestream)
     * @param  UploadedFile  $file  The uploaded media file
     * @param  string|null  $clientFileDate  Optional date provided by the client
     * @param  array{auto_trim?: bool, video_processing_mode?: string, processing_metadata?: array<string, mixed>, dedup_key?: string, skip_file_hash?: bool, processing_intent?: string, process_again?: bool, replace_sermon?: bool}  $options  Processing configuration; process_again starts a new run for a file that already has one, and replace_sermon is a person's choice to replace the sermon its service has
     * @param  SermonService|null  $serviceOverride  Operator-selected service; when set, overrides automatic detection
     * @param  string|null  $serviceDateOverride  Server-derived service date; when set, overrides inferred recording dates
     * @return ProcessingResult The result of the initiation attempt
     *
     * @throws UniqueConstraintViolationException If a duplicate race occurs
     * @throws InvalidFileException If the file fails initial validation
     * @throws BindingResolutionException If the livestream service cannot be resolved
     * @throws \Exception For underlying service or storage failures
     */
    public function process(
        string $type,
        UploadedFile $file,
        ?string $clientFileDate = null,
        array $options = [],
        ?SermonService $serviceOverride = null,
        ?string $serviceDateOverride = null,
    ): ProcessingResult {
        Log::info('Unified media processing started', $this->sanitizeArrayForLog([
            'type' => $type,
            'filename' => $file->getClientOriginalName(),
            'size' => $file->getSize(),
            'client_file_date' => $clientFileDate,
        ]));

        $mediaType = MediaType::tryFrom($type);

        if ($mediaType === null) {
            return ProcessingResult::failure(
                processingId: 'invalid-'.Str::uuid(),
                message: "Unsupported media type: {$type}",
                errorCode: 'UNSUPPORTED_TYPE'
            );
        }

        if (
            $mediaType === MediaType::Video
            && VideoProcessingOptions::requestsAutoTrim($options)
            && ! (bool) config('media-processing.video_auto_trim.enabled', true)
        ) {
            return ProcessingResult::failure(
                processingId: 'disabled-'.Str::uuid(),
                message: 'Auto-trim video uploads are currently disabled.',
                errorCode: 'AUTO_TRIM_DISABLED'
            );
        }

        $processingMetadata = [...($options['processing_metadata'] ?? []), ...$this->replacementQuestion($options)];
        $fileHash = $this->shouldSkipHistoricFileHash($mediaType, $options)
            ? null
            : $this->computeFileHash($file);
        $videoMode = VideoProcessingOptions::resolveMode($options);
        $ownerUserId = $this->authenticatedOwnerUserId();
        $intent = ProcessingIntent::tryFrom((string) ($options['processing_intent'] ?? ''));
        $dedupKey = is_string($options['dedup_key'] ?? null)
            ? $options['dedup_key']
            : ($fileHash !== null ? $this->buildDedupKey($fileHash, $mediaType, $videoMode, $ownerUserId, $intent) : null);

        $duplicate = $this->findActiveDuplicate($dedupKey) ?? $this->findEarlierRun($fileHash, $options);

        if ($duplicate !== null) {
            return $duplicate;
        }

        try {
            return match ($mediaType) {
                // A whole service recorded as sound takes the service intake, cut by the service chain.
                MediaType::Audio => $intent === ProcessingIntent::WholeService
                    ? $this->livestreamService()->startProcessing(
                        $file,
                        $clientFileDate,
                        $fileHash,
                        $dedupKey,
                        $serviceOverride,
                        $serviceDateOverride,
                        $processingMetadata,
                        MediaType::Audio,
                    )
                    : $this->processAudio($file, $clientFileDate, $fileHash, $dedupKey, $this->replacementQuestion($options), $serviceOverride, $serviceDateOverride),
                MediaType::Video => $this->processDirectVideo($file, $clientFileDate, $fileHash, $options, $dedupKey, $serviceOverride, $serviceDateOverride),
                MediaType::Livestream => $this->livestreamService()->startProcessing(
                    $file,
                    $clientFileDate,
                    $fileHash,
                    $dedupKey,
                    $serviceOverride,
                    $serviceDateOverride,
                    $processingMetadata,
                ),
            };
        } catch (UniqueConstraintViolationException) {
            return $this->reuseRacedDuplicate($dedupKey);
        }
    }

    /**
     * Start a whole service recorded as sound in more than one part, given in
     * playing order.
     *
     * The run's identity is its ordered membership: the same parts in the same
     * order are the same request, in another order another service. Its file
     * hash is that membership hash, never one part's.
     *
     * @param  list<UploadedFile>  $parts  in playing order
     * @param  array{processing_metadata?: array<string, mixed>, dedup_key?: string, process_again?: bool}  $options
     *
     * @throws \Exception For underlying assembly, service or storage failures
     */
    public function processServiceParts(
        array $parts,
        ?string $clientFileDate = null,
        array $options = [],
        ?SermonService $serviceOverride = null,
        ?string $serviceDateOverride = null,
    ): ProcessingResult {
        $processingMetadata = [...($options['processing_metadata'] ?? []), ...$this->replacementQuestion($options)];
        $partHashes = [];

        foreach ($parts as $part) {
            $hash = $this->computeFileHash($part);

            if ($hash === null) {
                throw new InvalidFileException(['A part of the service could not be read.']);
            }

            $partHashes[] = $hash;
        }

        $membershipHash = MediaProcessingLog::serviceMembershipHash($partHashes);
        // A historic dispatch names its own job key, the durable lock on its manifest item.
        $dedupKey = is_string($options['dedup_key'] ?? null) ? $options['dedup_key'] : $this->buildDedupKey(
            $membershipHash,
            MediaType::Audio,
            VideoProcessingOptions::resolveMode([]),
            $this->authenticatedOwnerUserId(),
            ProcessingIntent::WholeService,
        );

        $duplicate = $this->findActiveDuplicate($dedupKey) ?? $this->findEarlierRun($membershipHash, $options);

        if ($duplicate !== null) {
            return $duplicate;
        }

        try {
            return $this->livestreamService()->startPartsProcessing(
                $parts,
                $partHashes,
                $membershipHash,
                $clientFileDate,
                $dedupKey,
                $serviceOverride,
                $serviceDateOverride,
                $processingMetadata,
            );
        } catch (UniqueConstraintViolationException) {
            return $this->reuseRacedDuplicate($dedupKey);
        }
    }

    /**
     * Start a service whose recording was uploaded in parts, already inspected and in the order they were
     * recorded. Its identity is that ordered membership, as in {@see self::processServiceParts()}, which joins
     * inside the request; here joining is the run's first queued step.
     *
     * @param  array{processing_intent?: string, process_again?: bool, replace_sermon?: bool}  $options
     *
     * @throws \Exception For underlying storage or dispatch failures
     */
    public function processRecordedParts(
        MediaType $type,
        RecordedParts $parts,
        ?string $clientFileDate = null,
        array $options = [],
        ?SermonService $serviceOverride = null,
        ?string $serviceDateOverride = null,
    ): ProcessingResult {
        $membershipHash = MediaProcessingLog::serviceMembershipHash(array_map(static fn (RecordedPart $part): string => $part->sha256, $parts->parts));
        $dedupKey = $this->buildDedupKey(
            $membershipHash,
            $type,
            VideoProcessingOptions::resolveMode($options),
            $this->authenticatedOwnerUserId(),
            ProcessingIntent::WholeService,
        );

        $duplicate = $this->findActiveDuplicate($dedupKey) ?? $this->findEarlierRun($membershipHash, $options);

        if ($duplicate !== null) {
            return $duplicate;
        }

        try {
            return $this->livestreamService()->startRecordedParts(
                $parts,
                $membershipHash,
                $type,
                $clientFileDate,
                $dedupKey,
                $serviceOverride,
                $serviceDateOverride,
                $this->replacementQuestion($options),
            );
        } catch (UniqueConstraintViolationException) {
            return $this->reuseRacedDuplicate($dedupKey);
        }
    }

    /**
     * Retrieve the current processing status for a given ID.
     *
     * @param  string  $processingId  The unique processing identifier
     * @return StandardProcessingResponse The current state snapshot
     */
    public function getStatus(string $processingId): StandardProcessingResponse
    {
        return $this->getMediaProcessingStatus->get($processingId);
    }

    /**
     * Retrieve status along with recent processing logs.
     *
     * @param  string  $processingId  The unique processing identifier
     * @param  bool  $includeLogs  Whether to include the log collection
     * @param  int  $logLimit  Maximum number of recent log entries to return
     * @return StandardProcessingResponse The status with attached logs
     */
    public function getStatusWithLogs(string $processingId, bool $includeLogs = false, int $logLimit = 20): StandardProcessingResponse
    {
        if (! $includeLogs) {
            return $this->getStatus($processingId);
        }

        return $this->getMediaProcessingStatus->getWithLogs($processingId, $logLimit);
    }

    /**
     * Attempt to cancel an active processing run.
     *
     * @param  string  $processingId  The unique processing identifier
     * @return array{success: bool, message: string} Whether cancellation was successful
     */
    public function cancel(string $processingId): array
    {
        $log = $this->getMediaProcessingStatus->find($processingId);

        if (! $log) {
            return ['success' => false, 'message' => 'Processing ID not found'];
        }

        $result = $this->processingRunOrchestrator->cancel($log);

        return [
            'success' => $result,
            'message' => $result ? 'Processing cancelled successfully' : 'Failed to cancel processing',
        ];
    }

    /**
     * Attempt to restart a failed or cancelled processing run.
     *
     * @param  string  $processingId  The unique processing identifier
     * @return ProcessingResult The result of the retry initiation
     *
     * @throws \Throwable
     */
    public function retry(string $processingId): ProcessingResult
    {
        $log = $this->getMediaProcessingStatus->find($processingId);

        if (! $log) {
            return ProcessingResult::failure(
                processingId: $processingId,
                message: 'Processing ID not found for retry',
                errorCode: 'NOT_FOUND'
            );
        }

        return $this->processingRunOrchestrator->retry($log);
    }

    /**
     * Verify if the processor can manage a given processing ID.
     *
     * Useful for pre-flight checks before attempting status or cancel actions.
     *
     * @param  string  $processingId  The unique processing identifier
     * @return bool True if the record exists and is accessible
     */
    public function canHandle(string $processingId): bool
    {
        return $this->getMediaProcessingStatus->canHandle($processingId);
    }

    /**
     * Resolve the livestream service lazily. Constructor-injecting it would
     * force every UnifiedMediaProcessor resolution (including status checks
     * that never touch livestream) to eagerly build the livestream service
     * graph — which is wasteful and breaks targeted-binding tests that
     * assert livestream is not touched on read paths.
     *
     * @throws BindingResolutionException
     */
    private function livestreamService(): LivestreamSegmentationService
    {
        return app(LivestreamSegmentationService::class);
    }

    /**
     * Process an audio file through the complete automation pipeline.
     * Uses ProcessingInitiator for shared log-creation boundary (same as video/livestream).
     *
     * @param  array<string, array{replace: true|null}>  $replacementQuestion
     *
     * @throws UniqueConstraintViolationException If a duplicate race occurs
     * @throws InvalidFileException If the file fails initial validation
     * @throws \Exception For underlying service or storage failures
     */
    private function processAudio(UploadedFile $file, ?string $clientFileDate, ?string $fileHash, ?string $dedupKey, array $replacementQuestion, ?SermonService $serviceOverride = null, ?string $serviceDateOverride = null): ProcessingResult
    {
        try {
            Log::info('Starting audio processing', $this->sanitizeArrayForLog([
                'original_filename' => $file->getClientOriginalName(),
                'file_size' => $file->getSize(),
                'mime_type' => $file->getMimeType(),
                'client_file_date' => $clientFileDate,
            ]));

            $this->mediaValidation->validateUploadedFile(MediaType::Audio, $file);

            $metadata = SermonMetadata::fromUploadedFile($file);
            $storedFilePath = $this->storeAudioFile($file, $metadata);

            $id3Metadata = $this->metadataService->extractId3Metadata($file);

            $additionalLogData = [
                'source_file_path' => $storedFilePath,
                'file_hash' => $fileHash,
                'dedup_key' => $dedupKey,
                'processing_metadata' => $replacementQuestion,
            ];
            $preExtractedMetadata = ['id3_metadata' => $id3Metadata];

            $processingLog = $this->processingInitiator->initiateProcessing(
                $file,
                MediaType::Audio,
                $clientFileDate,
                $additionalLogData,
                preExtractedMetadata: $preExtractedMetadata,
                serviceOverride: $serviceOverride,
                serviceDateOverride: $serviceDateOverride,
            );

            Log::info('Audio file stored, processing log created', $this->sanitizeArrayForLog([
                'processing_id' => $processingLog->processing_id,
                'stored_path' => $storedFilePath,
                'id3_metadata' => json_encode($id3Metadata) ?: '',
            ]));

            $this->processingRunOrchestrator->start($processingLog);

            Log::info('Audio processing jobs dispatched', $this->sanitizeArrayForLog([
                'processing_id' => $processingLog->processing_id,
            ]));

            return ProcessingResult::success(
                processingId: $processingLog->processing_id,
                message: 'Audio processing initiated successfully',
                statusUrl: route('api.media.processing.status', ['processingId' => $processingLog->processing_id])
            );

        } catch (UniqueConstraintViolationException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('Failed to initiate audio processing', $this->sanitizeArrayForLog([
                'original_filename' => $file->getClientOriginalName(),
                'error' => $e->getMessage(),
                'trace' => $this->sanitizeStackTrace($e->getTraceAsString()),
            ]));

            return ProcessingResult::failure(
                processingId: 'failed-'.Str::uuid(),
                message: 'Failed to initiate audio processing: '.$this->safeInitiationMessage($e, 'audio'),
                errorCode: 'AUDIO_PROCESSING_INITIATION_FAILED'
            );
        }
    }

    /**
     * @throws \RuntimeException
     */
    private function storeAudioFile(UploadedFile $file, SermonMetadata $metadata): string
    {
        $disk = config('media-processing.storage.sermon_disk', 'public');
        $basePath = config('media-processing.storage.paths.audio', 'sermons');

        $directory = $basePath.'/'.$metadata->date->format('Y/m');

        $extension = $file->getClientOriginalExtension();
        $filename = Str::uuid().'.'.$extension;

        $path = $file->storeAs($directory, $filename, $disk);

        if (! $path) {
            throw new \RuntimeException('Failed to store audio file');
        }

        return $path;
    }

    private function computeFileHash(UploadedFile $file): ?string
    {
        $realPath = $file->getRealPath();

        if ($realPath === false) {
            return null;
        }

        $hash = hash_file('sha256', $realPath);

        return $hash !== false ? $hash : null;
    }

    /**
     * Historic dispatches already carry a frozen manifest identity and use an operation-scoped
     * staging root. Only the importer may request the optimisation, and only while that exact
     * staging context is active with approved source metadata attached.
     *
     * @param  array<string, mixed>  $options
     */
    private function shouldSkipHistoricFileHash(MediaType $mediaType, array $options): bool
    {
        if ($mediaType !== MediaType::Livestream || ($options['skip_file_hash'] ?? false) !== true) {
            return false;
        }

        $dedupKey = $options['dedup_key'] ?? null;
        $processingMetadata = $options['processing_metadata'] ?? null;
        $historicImport = is_array($processingMetadata)
            ? ($processingMetadata['historic_import'] ?? null)
            : null;

        if (! is_string($dedupKey) || $dedupKey === '' || ! is_array($historicImport)) {
            return false;
        }

        $operationId = $historicImport['operation_id'] ?? null;
        $manifestItemKey = $historicImport['manifest_item_key'] ?? null;
        $stagingContext = $historicImport['staging_context'] ?? null;
        $sources = $historicImport['sources'] ?? null;

        if (
            ! is_string($operationId)
            || $operationId === ''
            || ! is_string($manifestItemKey)
            || $manifestItemKey === ''
            || ($historicImport['job_key'] ?? null) !== $dedupKey
            || ($historicImport['sha256_basis'] ?? null) !== 'approved_manifest_not_reverified_at_dispatch'
            || ! is_array($stagingContext)
            || ! is_array($sources)
            || ! array_is_list($sources)
            || $sources === []
        ) {
            return false;
        }

        foreach ($sources as $source) {
            if (
                ! is_array($source)
                || ! is_string($source['path'] ?? null)
                || $source['path'] === ''
                || str_starts_with($source['path'], '/')
                || str_contains($source['path'], '\\')
                || in_array('..', explode('/', $source['path']), true)
                || ! is_int($source['size'] ?? null)
                || $source['size'] < 0
                || ! is_string($source['sha256'] ?? null)
                || preg_match('/\A[0-9a-f]{64}\z/', $source['sha256']) !== 1
            ) {
                return false;
            }
        }

        $activeContext = $this->stagingContextRegistry->activeContext();

        return $activeContext !== null
            && $activeContext->toArray() === $stagingContext;
    }

    private function buildDedupKey(string $fileHash, MediaType $mediaType, string $videoMode, ?int $ownerUserId, ?ProcessingIntent $intent = null): string
    {
        return MediaProcessingLog::makeDedupKey($fileHash, $mediaType, $videoMode, $ownerUserId, $intent);
    }

    private function authenticatedOwnerUserId(): ?int
    {
        $userId = Auth::id();

        if (is_int($userId)) {
            return $userId;
        }

        if (is_string($userId) && ctype_digit($userId)) {
            return (int) $userId;
        }

        return null;
    }

    /**
     * What makes the run stop if its service already has a sermon from another recording, unless a person has
     * chosen to replace it. Only the upload page can say so: the API accepts no `replace_sermon`, since a script
     * sends its requests too. A caller that names its own job key decides for itself.
     *
     * @param  array<string, mixed>  $options
     * @return array<string, array{replace: true|null}>
     */
    private function replacementQuestion(array $options): array
    {
        return is_string($options['dedup_key'] ?? null)
            ? []
            : [PublicSermonProtection::KEY => ['replace' => ($options['replace_sermon'] ?? false) === true ? true : null]];
    }

    private function findActiveDuplicate(?string $dedupKey): ?ProcessingResult
    {
        if ($dedupKey === null) {
            return null;
        }

        $existingLog = MediaProcessingLog::query()
            ->where('dedup_key', $dedupKey)
            ->first();

        if ($existingLog === null) {
            return null;
        }

        Log::info('Duplicate upload detected, reusing existing processing run', $this->sanitizeArrayForLog([
            'dedup_key' => $dedupKey,
            'existing_processing_id' => $existingLog->processing_id,
            'processing_type' => $existingLog->processing_type->value,
        ]));

        return $this->existingRun($existingLog);
    }

    /**
     * The latest run that has, or is getting, a result for this very file, whoever sent it and as whatever kind.
     *
     * Only a run that failed or was cancelled leaves its file free to be sent again; one waiting for a person
     * has done its paid work. A run from before fingerprints were kept cannot be found. A historic dispatch is
     * never stopped here: it names its own job key, and its manifest decides what runs again.
     *
     * @param  array<string, mixed>  $options
     */
    private function findEarlierRun(?string $fileHash, array $options): ?ProcessingResult
    {
        if ($fileHash === null || ($options['process_again'] ?? false) === true || is_string($options['dedup_key'] ?? null)) {
            return null;
        }

        $earlierRun = MediaProcessingLog::query()
            ->where('file_hash', $fileHash)
            ->where(fn (Builder $query): Builder => $query
                ->whereNotIn('status', [ProcessingStatus::Failed, ProcessingStatus::Cancelled])
                ->orWhere(fn (Builder $query): Builder => $query
                    ->where('status', ProcessingStatus::Failed)
                    ->where('current_step', ProcessingStep::ManualReviewRequired)))
            ->latest('id')
            ->first();

        if ($earlierRun === null) {
            return null;
        }

        Log::info('File already has a processing run, not starting another', $this->sanitizeArrayForLog([
            'existing_processing_id' => $earlierRun->processing_id,
            'existing_status' => $earlierRun->status->value,
        ]));

        return $this->existingRun($earlierRun);
    }

    private function existingRun(MediaProcessingLog $run): ProcessingResult
    {
        return ProcessingResult::existingRun(
            processingId: $run->processing_id,
            message: 'Duplicate upload detected. Returning existing processing run.',
            statusUrl: route('api.media.processing.status', ['processingId' => $run->processing_id])
        );
    }

    private function reuseRacedDuplicate(?string $dedupKey): ProcessingResult
    {
        if ($dedupKey !== null) {
            $racedLog = MediaProcessingLog::query()->where('dedup_key', $dedupKey)->first();

            if ($racedLog !== null) {
                Log::info('Concurrent duplicate resolved via constraint violation, reusing raced run', $this->sanitizeArrayForLog([
                    'dedup_key' => $dedupKey,
                    'existing_processing_id' => $racedLog->processing_id,
                ]));

                return $this->existingRun($racedLog);
            }
        }

        return ProcessingResult::failure(
            processingId: 'race-'.Str::uuid(),
            message: 'An internal error occurred while initiating processing.',
            errorCode: 'PROCESSING_INITIATION_FAILED'
        );
    }

    /**
     * Process video by extracting audio and joining existing sermon processing.
     * Uses ProcessingInitiator for shared metadata extraction and log creation.
     *
     * @param  array<string, mixed>  $options
     *
     * @throws UniqueConstraintViolationException If a duplicate race occurs
     * @throws InvalidFileException If the file fails initial validation
     * @throws \Exception For underlying service or storage failures
     */
    private function processDirectVideo(
        UploadedFile $file,
        ?string $clientFileDate,
        ?string $fileHash,
        array $options = [],
        ?string $dedupKey = null,
        ?SermonService $serviceOverride = null,
        ?string $serviceDateOverride = null,
    ): ProcessingResult {
        try {
            // Store video file temporarily before processing (preserves file timestamps for metadata extraction)
            $tempPath = $file->store('temp/video-processing');

            if ($tempPath === false) {
                throw new \RuntimeException('Failed to store video file temporarily');
            }

            $videoProcessingMode = VideoProcessingOptions::resolveMode($options);

            $additionalLogData = [
                'source_file_path' => $tempPath,
                'file_hash' => $fileHash,
                'dedup_key' => $dedupKey,
                'processing_metadata' => [
                    ...$this->replacementQuestion($options),
                    'video_processing_mode' => $videoProcessingMode,
                    'trim_requested' => $videoProcessingMode === MediaProcessingLog::VIDEO_PROCESSING_MODE_AUTO_TRIM,
                ],
            ];

            $processingLog = $this->processingInitiator->initiateProcessing(
                $file,
                MediaType::Video,
                $clientFileDate,
                $additionalLogData,
                serviceOverride: $serviceOverride,
                serviceDateOverride: $serviceDateOverride,
            );

            $this->processingRunOrchestrator->start($processingLog);

            return ProcessingResult::success(
                processingId: $processingLog->processing_id,
                message: 'Video processing initiated successfully',
                statusUrl: route('api.media.processing.status', ['processingId' => $processingLog->processing_id])
            );

        } catch (UniqueConstraintViolationException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('Failed to initiate video processing', $this->sanitizeArrayForLog([
                'original_filename' => $file->getClientOriginalName(),
                'error' => $e->getMessage(),
                'trace' => $this->sanitizeStackTrace($e->getTraceAsString()),
            ]));

            return ProcessingResult::failure(
                processingId: 'failed-'.Str::uuid(),
                message: 'Failed to initiate video processing: '.$this->safeInitiationMessage($e, 'video'),
                errorCode: 'VIDEO_PROCESSING_FAILED'
            );
        }
    }

    private function safeInitiationMessage(\Throwable $exception, string $type): string
    {
        if ($exception instanceof ProvidesSafeMessage) {
            return $exception->getSafeMessage();
        }

        return "An internal error occurred while initiating {$type} processing.";
    }
}
