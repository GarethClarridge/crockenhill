<?php

declare(strict_types=1);

namespace App\Livewire\Admin;

use App\Actions\RetryFailedRecording;
use App\Data\ProcessingResult;
use App\Data\RecordedParts;
use App\Data\VideoProcessingOptions;
use App\Enums\MediaType;
use App\Enums\ProcessingIntent;
use App\Enums\ProcessingStep;
use App\Enums\SermonService;
use App\Enums\UploadState;
use App\Exceptions\RecordingPartsException;
use App\Livewire\Traits\WithAdminAuthorization;
use App\Models\ChurchService;
use App\Models\MediaProcessingLog;
use App\Models\User;
use App\Queries\ChurchServiceProcessingRunQuery;
use App\Services\Import\ImportIngressGate;
use App\Services\Media\RecordedPartInspector;
use App\Services\Processing\MediaProcessingRunTransitionService;
use App\Services\Processing\MediaValidationService;
use App\Services\Processing\UnifiedMediaProcessor;
use App\Services\Sermon\PublicSermonProtection;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithFileUploads;

class MediaUpload extends Component
{
    use WithAdminAuthorization, WithFileUploads;

    public string $mediaType = '';

    public mixed $mediaFile = null;

    public ?string $fileModifiedDate = null;

    public ?string $originalFileName = null;

    public bool $autoTrimVideo = false;

    /** An audio upload of a whole service, not just its sermon (audio-only plan §4.6). */
    public bool $wholeService = false;

    /** The camera or recorder stopped and started, so the service is in more than one file. */
    public bool $inParts = false;

    /**
     * The files held while their order is checked, as {@see RecordedParts::toArray()}.
     *
     * @var array<string, mixed>|null
     */
    #[Locked]
    public ?array $heldParts = null;

    /** The person has said that the parts are in the order shown, which nothing else settles. */
    public bool $orderConfirmed = false;

    public string $serviceOverride = '';

    #[Url(except: null)]
    public ?int $churchServiceId = null;

    /**
     * Per-request memo for the contextual service. `false` means "not yet
     * resolved"; `null` means "resolved, but no matching service" — Livewire
     * re-instantiates the component each request, so this resets naturally.
     */
    private ChurchService|false|null $contextChurchService = false;

    public ?string $processingId = null;

    public ?string $tempFilePath = null;

    /** The run that already has this file, while the page asks what to do about it. */
    #[Locked]
    public ?string $existingProcessingId = null;

    public UploadState $status = UploadState::Idle;

    public string $currentStep = '';

    public int $progressPercentage = 0;

    public ?string $statusMessageOverride = null;

    /**
     * True once a submission has actually been turned away by the §15.2 window,
     * as opposed to the operator simply arriving while it is open. The two
     * deserve different sentences: one lost a click, the other did not.
     */
    public bool $importIngressRefused = false;

    /** @var array<string, string> */
    protected array $rules = [
        'mediaType' => 'required|in:audio,video,livestream',
        'mediaFile' => 'required|file',
        'serviceOverride' => 'required|in:morning,evening',
    ];

    private UnifiedMediaProcessor $processor;

    protected MediaValidationService $validation;

    protected ChurchServiceProcessingRunQuery $runQuery;

    protected ImportIngressGate $importIngress;

    public function boot(
        UnifiedMediaProcessor $processor,
        MediaValidationService $validation,
        ChurchServiceProcessingRunQuery $runQuery,
        ImportIngressGate $importIngress,
    ): void {
        $this->processor = $processor;
        $this->validation = $validation;
        $this->runQuery = $runQuery;
        $this->importIngress = $importIngress;
    }

    /**
     * §15.2. `RefuseBlockedImportIngress` guards the API upload route, but this
     * screen never travels it — it calls `UnifiedMediaProcessor` directly — so
     * without this the admin uploader would keep admitting work through a
     * blocked window.
     *
     * The guard cannot live in the processor: the historic importer is also one
     * of its callers, and blocking ingress exists precisely so *that* work can
     * run. The seam is where new outside work is admitted, which is here.
     */
    public function getImportIngressBlockedProperty(): bool
    {
        return $this->importIngress->isBlocked();
    }

    public function getImportIngressOperationProperty(): ?string
    {
        return $this->importIngress->active()?->operation_id;
    }

    public function mount(): void
    {
        $this->applyChurchServiceContext();
    }

    public function updatedMediaType(): void
    {
        $this->authorizeAdmin();
        $this->mediaFile = null;

        if ($this->mediaType !== MediaType::Video->value) {
            $this->autoTrimVideo = false;
        }

        if ($this->mediaType !== MediaType::Audio->value) {
            $this->wholeService = false;
        }

        $this->clearPartsIfNotOffered();

        $this->serviceOverride = $this->contextChurchService()?->service->value
            ?? $this->defaultServiceForType($this->mediaType);
        $this->resetErrorBag('mediaFile');
    }

    public function updatedWholeService(): void
    {
        $this->authorizeAdmin();
        $this->clearPartsIfNotOffered();
    }

    /** One file and several are held differently, so a choice made one way cannot be read the other. */
    public function updatedInParts(): void
    {
        $this->authorizeAdmin();
        $this->mediaFile = null;
        $this->resetErrorBag();
        $this->clearPartsIfNotOffered();
    }

    public function updatedMediaFile(): void
    {
        $this->authorizeAdmin();

        if (! $this->mediaFile) {
            return;
        }

        $this->status = UploadState::Uploading;
        $this->statusMessageOverride = null;
    }

    public function uploadComplete(): void
    {
        $this->authorizeAdmin();

        if ($this->refuseWhileImportIngressBlocked()) {
            return;
        }

        if ($this->status !== UploadState::Uploading && $this->status->isTerminal()) {
            return;
        }

        if ($this->processingId !== null || $this->tempFilePath !== null || $this->heldParts !== null || $this->status === UploadState::Processing) {
            return;
        }

        if (! $this->mediaFile) {
            $this->handleUploadError('File upload completed but file is missing');

            return;
        }

        try {
            $this->applyChurchServiceContext();
            $this->validate($this->getDynamicRules(), $this->getDynamicMessages());

            if ($this->inParts) {
                $this->holdParts();

                return;
            }

            $this->originalFileName = $this->mediaFile->getClientOriginalName();
            $this->status = UploadState::Processing;
            $this->currentStep = 'Preparing for processing...';
            $this->progressPercentage = 5;
            $this->statusMessageOverride = null;

            $this->tempFilePath = $this->mediaFile->store('temp/livewire-upload', 'local');
            $this->startProcessing();
        } catch (ValidationException $exception) {
            $this->handleUploadError('Validation failed: '.$exception->getMessage());
            $this->setErrorBag($exception->validator->getMessageBag());
        } catch (RecordingPartsException $exception) {
            $this->handleUploadError($exception->getMessage());
        } catch (\Throwable $exception) {
            Log::error('Media processing preparation failed', [
                'error' => $exception->getMessage(),
                'media_type' => $this->mediaType,
                'user_id' => Auth::id(),
            ]);

            $this->handleUploadError('An unexpected error occurred: '.$exception->getMessage());
        }
    }

    public function cancelUpload(): void
    {
        $this->authorizeAdmin();

        if ($this->processingId !== null || $this->tempFilePath !== null || $this->heldParts !== null || $this->status === UploadState::Processing) {
            return;
        }

        $this->status = UploadState::Idle;
        $this->mediaFile = null;
        $this->statusMessageOverride = null;
    }

    public function startProcessing(): void
    {
        $this->authorizeAdmin();
        $this->submitHeldFile();
    }

    /**
     * The person has been told that this file has been processed, and wants it processed anyway.
     */
    public function processAgain(): void
    {
        $this->authorizeAdmin();

        if ($this->status !== UploadState::AlreadyProcessed || ($this->tempFilePath === null && $this->heldParts === null)) {
            return;
        }

        if ($this->tempFilePath !== null && ! Storage::disk('local')->exists($this->tempFilePath)) {
            $this->resetProcessingState();
            $this->handleUploadError('The file is no longer on the server. Please choose it again.');

            return;
        }

        if ($this->refuseWhileImportIngressBlocked()) {
            $this->discardHeldFile();

            return;
        }

        $this->existingProcessingId = null;
        $this->heldParts === null ? $this->submitHeldFile(processAgain: true) : $this->submitHeldParts(processAgain: true);
    }

    public function movePart(int $index, int $by): void
    {
        $this->authorizeAdmin();

        if ($this->status !== UploadState::CheckingParts || ! in_array($by, [-1, 1], true)) {
            return;
        }

        $this->heldParts = $this->heldParts()?->withMoved($index, $by)->toArray();
        $this->orderConfirmed = false;
        $this->resetErrorBag('orderConfirmed');
    }

    /**
     * The person has seen the parts in the order they will be joined in.
     */
    public function joinParts(): void
    {
        $this->authorizeAdmin();
        $parts = $this->heldParts();

        if ($this->status !== UploadState::CheckingParts || $parts === null) {
            return;
        }

        if ($this->refuseWhileImportIngressBlocked()) {
            $this->discardHeldFile();

            return;
        }

        $this->resetErrorBag('orderConfirmed');

        if ($parts->order === null) {
            if (! $this->orderConfirmed) {
                $this->addError('orderConfirmed', 'Put the parts in the order they were recorded, then tick this box.');

                return;
            }

            $this->heldParts = $parts->confirmedByOperator()->toArray();
        }

        $this->submitHeldParts();
    }

    /**
     * Keep the parts and read them, so that whatever is wrong with them is said before anything is started.
     *
     * @throws RecordingPartsException
     */
    private function holdParts(): void
    {
        $files = [];

        try {
            foreach ((array) $this->mediaFile as $upload) {
                $path = (string) $upload->store('temp/livewire-upload', 'local');
                $files[] = ['name' => $upload->getClientOriginalName(), 'path' => $path, 'full_path' => Storage::disk('local')->path($path)];
                // Held once from here: together the parts can be as big as the largest single recording.
                $upload->delete();
            }

            $parts = app(RecordedPartInspector::class)->inspect($files, MediaType::from($this->mediaType));
        } catch (\Throwable $exception) {
            Storage::disk('local')->delete(array_column($files, 'path'));

            throw $exception;
        }

        $this->heldParts = $parts->toArray();
        $this->orderConfirmed = false;
        $this->mediaFile = null;
        $this->status = UploadState::CheckingParts;
        $this->statusMessageOverride = null;
    }

    private function submitHeldParts(bool $processAgain = false): void
    {
        $parts = $this->heldParts();

        if ($parts === null) {
            $this->handleUploadError('Missing processing data');

            return;
        }

        if (! array_all($parts->paths(), static fn (string $path): bool => Storage::disk('local')->exists($path))) {
            $this->resetProcessingState();
            $this->handleUploadError('The files are no longer on the server. Please choose them again.');

            return;
        }

        try {
            $churchService = $this->contextChurchService();

            $this->showResult($this->processor->processRecordedParts(
                MediaType::from($this->mediaType),
                $parts,
                $this->fileModifiedDate,
                [...$this->processingOptions(), ...($processAgain ? ['process_again' => true, 'replace_sermon' => true] : [])],
                $churchService instanceof ChurchService
                    ? $churchService->service
                    : SermonService::tryFrom($this->serviceOverride),
                $churchService?->date->toDateString(),
            ));
        } catch (\Throwable $exception) {
            Log::error('Processing a service in parts failed', [
                'error' => $exception->getMessage(),
                'media_type' => $this->mediaType,
                'user_id' => Auth::id(),
            ]);

            $this->status = UploadState::Failed;
            $this->statusMessageOverride = 'Processing failed: '.$exception->getMessage();
        } finally {
            if ($this->status !== UploadState::AlreadyProcessed) {
                Storage::disk('local')->delete($parts->paths());
                $this->heldParts = null;
            }
        }
    }

    private function heldParts(): ?RecordedParts
    {
        return RecordedParts::fromArray($this->heldParts);
    }

    public function getOffersPartsProperty(): bool
    {
        return $this->mediaType === MediaType::Livestream->value
            || ($this->mediaType === MediaType::Audio->value && $this->wholeService);
    }

    private function clearPartsIfNotOffered(): void
    {
        if ($this->inParts && ! $this->getOffersPartsProperty()) {
            $this->inParts = false;
            $this->mediaFile = null;
        }
    }

    private function showResult(ProcessingResult $result): void
    {
        if ($result->existingRun) {
            $this->existingProcessingId = $result->processingId;

            if (! $this->isStillRunning($result->processingId)) {
                $this->status = UploadState::AlreadyProcessed;

                return;
            }
        }

        $this->processingId = $result->processingId;

        if ($result->success) {
            $this->status = UploadState::Processing;
            $this->currentStep = 'Processing started';
            $this->progressPercentage = 10;
            $this->statusMessageOverride = 'Upload complete. Processing has started.';
        } else {
            $this->status = UploadState::Failed;
            $this->statusMessageOverride = $result->message;
        }
    }

    private function submitHeldFile(bool $processAgain = false): void
    {
        if ($this->refuseWhileImportIngressBlocked()) {
            return;
        }

        if (! $this->tempFilePath) {
            $this->handleUploadError('Missing processing data');

            return;
        }

        $fullTempPath = Storage::disk('local')->path($this->tempFilePath);

        try {
            $originalFile = new UploadedFile(
                $fullTempPath,
                $this->originalFileName ?? basename($fullTempPath),
                mime_content_type($fullTempPath) ?: 'application/octet-stream',
                null,
                true,
            );

            $churchService = $this->contextChurchService();

            $this->showResult($this->processor->process(
                $this->mediaType,
                $originalFile,
                $this->fileModifiedDate,
                [...$this->processingOptions(), ...($processAgain ? ['process_again' => true, 'replace_sermon' => true] : [])],
                $churchService instanceof ChurchService
                    ? $churchService->service
                    : SermonService::tryFrom($this->serviceOverride),
                $churchService?->date->toDateString(),
            ));
        } catch (\Throwable $exception) {
            Log::error('Media processing failed', [
                'processing_id' => $this->processingId,
                'error' => $exception->getMessage(),
                'media_type' => $this->mediaType,
                'user_id' => Auth::id(),
            ]);

            if ($this->processingId !== null) {
                $log = MediaProcessingLog::query()
                    ->where('processing_id', $this->processingId)
                    ->first();

                if ($log instanceof MediaProcessingLog) {
                    app(MediaProcessingRunTransitionService::class)
                        ->markAsFailed($log, 'Processing failed: '.$exception->getMessage());
                }
            }

            $this->status = UploadState::Failed;
            $this->statusMessageOverride = 'Processing failed: '.$exception->getMessage();
        } finally {
            if ($this->status !== UploadState::AlreadyProcessed && file_exists($fullTempPath)) {
                try {
                    unlink($fullTempPath);
                } catch (\Throwable $exception) {
                    Log::error('Failed to clean up Livewire temp file', [
                        'path' => $fullTempPath,
                        'error' => $exception->getMessage(),
                    ]);
                }
            }
        }
    }

    public function retryUpload(): void
    {
        $this->authorizeAdmin();

        if (in_array($this->status, [UploadState::AlreadyProcessed, UploadState::CheckingParts], true)) {
            $this->discardHeldFile();
        }

        $this->resetProcessingState();
        $this->resetUploadState();
    }

    private function discardHeldFile(): void
    {
        if ($this->tempFilePath !== null) {
            Storage::disk('local')->delete($this->tempFilePath);
        }

        Storage::disk('local')->delete($this->heldParts()?->paths() ?? []);

        $this->tempFilePath = null;
        $this->heldParts = null;
        $this->existingProcessingId = null;
    }

    private function isStillRunning(string $processingId): bool
    {
        $log = $this->findAccessibleProcessingLog($processingId);

        return $log !== null && UploadState::fromProcessingStatus($log->status) === UploadState::Processing;
    }

    public function cancelProcessing(): void
    {
        $this->authorizeAdmin();

        if (! $this->processingId) {
            return;
        }

        try {
            $result = $this->processor->cancel($this->processingId);

            if ($result['success']) {
                $this->status = UploadState::Cancelled;
                $this->currentStep = 'Processing cancelled';
                $this->progressPercentage = 0;
                $this->statusMessageOverride = 'Processing was cancelled by user.';
            } else {
                $this->handleProcessingError($result['message']);
            }
        } catch (\Throwable $exception) {
            Log::error('Failed to cancel processing', [
                'processing_id' => $this->processingId,
                'error' => $exception->getMessage(),
            ]);
        }
    }

    public function retryProcessing(RetryFailedRecording $retryFailedRecording): void
    {
        $this->authorizeAdmin();

        $log = $this->processingId === null ? null : $this->findAccessibleProcessingLog($this->processingId);

        if ($log === null) {
            return;
        }

        $result = $retryFailedRecording->execute($log, (int) Auth::id());

        // The run may now be waiting for an answer, or already going: show it as it stands.
        $this->status = UploadState::Processing;
        $this->checkProcessingStatus();

        if (! $result->success && $this->status === UploadState::Failed) {
            $this->statusMessageOverride = $result->message;
        }
    }

    public function getCanRetryProperty(): bool
    {
        return $this->status === UploadState::Failed
            && $this->processingId !== null
            && $this->findAccessibleProcessingLog($this->processingId)?->canBeRetriedByAdmin() === true;
    }

    public function checkProcessingStatus(): void
    {
        $this->authorizeAdmin();

        if (! $this->processingId || $this->status->isTerminal()) {
            return;
        }

        try {
            $log = $this->findAccessibleProcessingLog($this->processingId);

            if (! $log) {
                return;
            }

            if ($log->status->isFailed() && $log->current_step === 'manual_review_required') {
                $this->status = UploadState::ManualReview;
                $this->currentStep = 'Manual review required';
                $this->progressPercentage = 100;
                $this->statusMessageOverride = null;

                return;
            }

            $this->status = UploadState::fromProcessingStatus($log->status);
            $this->currentStep = $log->current_step ?? $this->currentStep;
            $this->progressPercentage = $this->progressForLog($log);
            $this->statusMessageOverride = null;

            if ($this->status === UploadState::Failed) {
                $this->currentStep = 'Processing failed';
            } elseif ($this->status === UploadState::Cancelled) {
                $this->currentStep = 'Processing cancelled';
                $this->progressPercentage = 0;
            } elseif ($this->status === UploadState::Completed) {
                $this->currentStep = 'Processing completed!';
                $this->progressPercentage = 100;
            }
        } catch (\Throwable $exception) {
            Log::error('Failed to check processing status', [
                'processing_id' => $this->processingId,
                'error' => $exception->getMessage(),
            ]);
        }
    }

    public function handleUploadError(string $message): void
    {
        $this->authorizeAdmin();
        $this->status = UploadState::Failed;
        $this->statusMessageOverride = $message;
        $this->resetUploadState();
    }

    public function getStatusMessageProperty(): ?string
    {
        if ($this->statusMessageOverride !== null) {
            return $this->statusMessageOverride;
        }

        if ($this->status === UploadState::Failed && $this->processingId !== null) {
            $log = $this->findAccessibleProcessingLog($this->processingId);

            return $log instanceof MediaProcessingLog
                ? ($log->operatorFailureMessage() ?? 'Processing failed')
                : 'Processing failed';
        }

        if ($this->status === UploadState::ManualReview && $this->processingId !== null) {
            $log = $this->findAccessibleProcessingLog($this->processingId);

            if ($log instanceof MediaProcessingLog && ! $log->offersSermonSegmentConfirmation() && filled($log->error_message)) {
                return $log->error_message;
            }
        }

        return match ($this->status) {
            UploadState::Idle => null,
            UploadState::Uploading => 'Uploading…',
            UploadState::CheckingParts => 'Check the order of the parts.',
            UploadState::AlreadyProcessed => 'This file has already been processed.',
            UploadState::Processing => 'Processing is still running.',
            UploadState::Completed => 'Processing completed successfully!',
            UploadState::Failed => 'Processing failed',
            UploadState::Cancelled => 'Processing was cancelled.',
            UploadState::ManualReview => 'The sermon candidate could not be identified automatically. Please review the segments and confirm which one is the sermon.',
        };
    }

    public function getReviewLabelProperty(): string
    {
        $log = $this->processingId === null ? null : $this->findAccessibleProcessingLog($this->processingId);

        return $log === null || $log->offersSermonSegmentConfirmation() || ! isset($log->manualReviewMetadata()['reason_code']) ? 'Choose segment' : 'Review it';
    }

    public function getStatusUrlProperty(): ?string
    {
        if ($this->processingId === null || ! in_array($this->status, [UploadState::Completed, UploadState::ManualReview], true)) {
            return null;
        }

        $log = $this->findAccessibleProcessingLog($this->processingId);

        if ($log === null) {
            return null;
        }

        if ($this->status === UploadState::ManualReview) {
            return route('admin.recordings.sermon-segment', $log->processing_id);
        }

        return $this->runQuery->matchedServiceUrl($log);
    }

    /**
     * What the page says about the run that already has the file it was given.
     *
     * @return array{filename: string, uploaded: string|null, service: string|null, waiting: bool, silent: bool, url: string|null}|null
     */
    private function existingRunDetails(): ?array
    {
        $log = $this->status === UploadState::AlreadyProcessed && $this->existingProcessingId !== null
            ? $this->findAccessibleProcessingLog($this->existingProcessingId)
            : null;

        if ($log === null) {
            return null;
        }

        $waiting = $log->status->isFailed();
        $serviceUrl = $this->runQuery->matchedServiceUrl($log);

        return [
            'filename' => $log->original_filename,
            'uploaded' => $log->created_at?->format('j F Y'),
            'service' => $log->extracted_date !== null && $log->extracted_service !== null
                ? $log->extracted_date->format('j F Y').', '.lcfirst($log->extracted_service->label())
                : null,
            'waiting' => $waiting,
            'silent' => $waiting && ($log->manualReviewMetadata()['reason_code'] ?? null) === MediaProcessingLog::EXCLUSION_REASON_SOURCE_AUDIO_SILENT,
            'url' => match (true) {
                $waiting && ($serviceUrl === null || $log->offersSermonSegmentConfirmation() || PublicSermonProtection::isHeldForChoice($log)) => route('admin.recordings.sermon-segment', $log->processing_id),
                $serviceUrl !== null => $serviceUrl,
                $log->sermon !== null => route('admin.sermons.edit', $log->sermon),
                default => null,
            },
        ];
    }

    /**
     * Refuse a submission that arrives during a §15.2 import window.
     *
     * A page open before the window began still holds a live upload path, so the
     * disabled state in the view is the courtesy and this is the enforcement.
     * The refusal mirrors the API's 503: the work was not accepted, the operator
     * still has the file, and the message says to come back.
     */
    private function refuseWhileImportIngressBlocked(): bool
    {
        if (! $this->importIngress->isBlocked()) {
            return false;
        }

        $this->importIngressRefused = true;
        $this->status = UploadState::Idle;
        $this->statusMessageOverride = null;
        $this->resetUploadState();

        return true;
    }

    private function defaultServiceForType(string $mediaType): string
    {
        return $mediaType === MediaType::Livestream->value
            ? SermonService::Morning->value
            : SermonService::Evening->value;
    }

    private function applyChurchServiceContext(): void
    {
        $churchService = $this->contextChurchService();

        if ($churchService instanceof ChurchService) {
            $this->serviceOverride = $churchService->service->value;
        }
    }

    private function contextChurchService(): ?ChurchService
    {
        if ($this->contextChurchService !== false) {
            return $this->contextChurchService;
        }

        if ($this->churchServiceId === null) {
            return $this->contextChurchService = null;
        }

        // find(), not findOrFail(): a stale ?churchServiceId= from a bookmark
        // must degrade to the ordinary uploader, not 404 the whole page.
        return $this->contextChurchService = ChurchService::query()->find($this->churchServiceId);
    }

    private function handleProcessingError(string $message): void
    {
        $this->status = UploadState::Failed;
        $this->statusMessageOverride = $message;
        $this->currentStep = 'Processing failed';
    }

    private function resetUploadState(): void
    {
        $this->mediaFile = null;

        if ($this->mediaType !== MediaType::Video->value) {
            $this->autoTrimVideo = false;
        }

        if ($this->mediaType !== MediaType::Audio->value) {
            $this->wholeService = false;
        }
    }

    private function resetProcessingState(): void
    {
        $this->processingId = null;
        $this->tempFilePath = null;
        $this->heldParts = null;
        $this->orderConfirmed = false;
        $this->existingProcessingId = null;
        $this->status = UploadState::Idle;
        $this->currentStep = '';
        $this->progressPercentage = 0;
        $this->statusMessageOverride = null;
        $this->importIngressRefused = false;
    }

    /** @return array<string, string> */
    protected function getDynamicRules(): array
    {
        $mediaType = MediaType::tryFrom($this->mediaType);
        $rules = $this->rules;
        $rules['mediaFile'] = $mediaType !== null
            ? $this->validation->rulesForType($mediaType)['file']
            : 'required|file';

        if ($this->inParts) {
            $rules['mediaFile.*'] = $rules['mediaFile'];
            $rules['mediaFile'] = 'required|array|min:2|max:'.RecordedPartInspector::MOST_PARTS;
        }

        return $rules;
    }

    /** @return array<string, string> */
    protected function getDynamicMessages(): array
    {
        $mediaType = MediaType::tryFrom($this->mediaType);
        $maxSize = $mediaType !== null ? $this->validation->maxFileSizeForDisplay($mediaType) : '100MB';
        $extensions = $mediaType !== null
            ? $this->validation->allowedExtensionsForDisplay($mediaType)
            : 'MP3, WAV, M4A, MP4, MOV, AVI, MKV';

        return [
            'mediaType.required' => 'Please select a media type.',
            'mediaType.in' => 'Invalid media type selected.',
            'serviceOverride.required' => 'Please select which service this recording is for.',
            'serviceOverride.in' => 'Invalid service selected.',
            'mediaFile.required' => 'Please select a file to upload.',
            'mediaFile.file' => 'The uploaded item must be a file.',
            'mediaFile.mimes' => "Invalid file type. Supported formats: {$extensions}.",
            'mediaFile.max' => $this->inParts
                ? 'A service can have at most '.RecordedPartInspector::MOST_PARTS.' parts.'
                : "File size cannot exceed {$maxSize}.",
            'mediaFile.min' => 'Choose every part of the service together. Only one file was sent.',
            'mediaFile.*.mimes' => "Invalid file type. Supported formats: {$extensions}.",
            'mediaFile.*.mimetypes' => "Invalid file type. Supported formats: {$extensions}.",
            'mediaFile.*.max' => "File size cannot exceed {$maxSize}.",
        ];
    }

    /** @return array<string, mixed> */
    private function processingOptions(): array
    {
        $options = VideoProcessingOptions::forMediaType($this->mediaType, $this->autoTrimVideo);

        if ($this->wholeService && $this->mediaType === MediaType::Audio->value) {
            $options['processing_intent'] = ProcessingIntent::WholeService->value;
        }

        return $options;
    }

    private function findAccessibleProcessingLog(string $processingId): ?MediaProcessingLog
    {
        return $this->processingLogQuery()->where('processing_id', $processingId)->first();
    }

    /** @return Builder<MediaProcessingLog> */
    private function processingLogQuery(): Builder
    {
        $query = MediaProcessingLog::query();
        $user = Auth::user();

        if ($user instanceof User) {
            $query->visibleTo($user);
        }

        return $query;
    }

    private function progressForLog(MediaProcessingLog $log): int
    {
        if ($log->isComplete()) {
            return 100;
        }

        if ($log->isFailed() || $log->isCancelled()) {
            return 0;
        }

        return ProcessingStep::progressForStep($log->current_step);
    }

    public function render(): View
    {
        $mediaType = MediaType::tryFrom($this->mediaType);

        return view('livewire.media-upload.form', [
            'maxFileSize' => $mediaType ? $this->validation->maxFileSizeForDisplay($mediaType) : null,
            'allowedExtensions' => $mediaType ? $this->validation->allowedExtensionsForDisplay($mediaType) : null,
            'maxFileSizeBytes' => $mediaType ? $this->validation->maxFileSizeBytes($mediaType) : null,
            'acceptAttribute' => $mediaType ? $this->validation->acceptAttribute($mediaType) : '',
            'contextChurchService' => $this->contextChurchService(),
            'existingRun' => $this->existingRunDetails(),
            'parts' => $this->status === UploadState::CheckingParts ? $this->heldParts() : null,
        ])->layout('layouts.admin', [
            'title' => 'Upload recording',
            'heading' => 'Upload recording',
        ]);
    }
}
