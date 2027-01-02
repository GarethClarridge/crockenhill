<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Actions\HoldSectionForContentReview;
use App\Actions\Publication\ReplacePublishedTalk;
use App\Console\Commands\DemoteHeldPublicationsCommand;
use App\Contracts\SectionPublicationHandler;
use App\Data\HistoricStagingContext;
use App\Data\ServiceSectionMetadata;
use App\Enums\MediaOutputKind;
use App\Enums\ProcessingStatus;
use App\Enums\ProcessingStep;
use App\Enums\ServiceSectionPublicationStatus;
use App\Enums\ServiceSectionType;
use App\Exceptions\OutputEdgeTimingsMissing;
use App\Exceptions\OutputPlanInvalid;
use App\Exceptions\OutputSpanCrossesHeldSection;
use App\Exceptions\ProcessingException;
use App\Models\HistoricImportNestedJob;
use App\Models\MediaProcessingLog;
use App\Models\ServiceSection;
use App\Services\ChurchService\CueSafeExtractionPlan;
use App\Services\ChurchService\PublicationPlanValidator;
use App\Services\ChurchService\SectionPublication\SectionPublicationHandlerFactory;
use App\Services\ChurchService\SectionPublication\SongPublicationHandler;
use App\Services\ChurchService\SectionPublication\TalkPublicationHandler;
use App\Services\ChurchService\SectionPublication\TalkSpeechChange;
use App\Services\ChurchService\ServiceSectionPublicationTransitionService;
use App\Services\ChurchService\Structure\ServiceStructureValidator;
use App\Services\ChurchService\TalkReadingPairing;
use App\Services\HistoricMedia\HistoricProcessingThroughput;
use App\Services\HistoricMedia\HistoricStagingContextRegistry;
use App\Services\Media\Audio\AudioTreatmentSettings;
use App\Services\Media\Audio\ServiceTranscriptReader;
use App\Services\Media\RecordedVideoOutput;
use App\Services\Media\Video\VideoExtractionService;
use App\Services\Processing\ProcessingRunFailureHandler;
use App\Services\Processing\ProcessingRunOrchestrator;
use App\Services\Processing\RequiredMediaOutputs;
use App\Services\Processing\StorageAdapterHelper;
use App\Support\ChurchServiceProcessingTimeline;
use App\Support\MediaAssetPath;
use App\Support\MediaProcessingVersion;
use App\Support\PublicationCandidate;
use App\Support\StringKeyedArray;
use App\Traits\DetectsStorageType;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

/**
 * Prepare each of a run's sections for publication review.
 *
 * **This job promotes; it never demotes.** Each of the three branches below that
 * meets an already-`published` section leaves it published, even when the handler
 * now finds it ineligible or the section has since been held for review. That is
 * deliberate, not an oversight (P8-Q16 gap 1): every re-extraction passes through
 * here — the 30 runs of the P8-Q13a repair among them — and demoting from inside
 * the pipeline would let a routine re-cut withdraw public content with nobody
 * deciding to.
 *
 * Reconciling those sections is
 * {@see DemoteHeldPublicationsCommand}'s job, which reports
 * before it writes and names every section it would take out of view.
 */
class PrepareSectionPublicationCandidates extends ProcessingJob implements ShouldQueue
{
    use DetectsStorageType;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 3;

    public int $timeout = 1800;

    /**
     * The run's automatic publications, run next in its chain so that every later step finds what they
     * publish and a publication that fails is the run's failure. Queued apart, a talk published after
     * its run promoted and stayed on staging (runs 956 and 964, 2026-12-06).
     *
     * @var list<AutoPublishServiceSection>
     */
    private array $chainedPublications = [];

    /**
     * Sections cut again even though their planned cut has not moved: a change to how sound is treated
     * leaves the plan as it was, so nothing else would replace a clip made before it.
     *
     * @var list<int>
     */
    public array $recutSectionIds = [];

    public function __construct(
        public MediaProcessingLog $processingLog,
        public bool $standalone = false,
    ) {}

    /**
     * Register and dispatch preparation started by a review-panel recut. The
     * normal pipeline supplies the cleanup successor through its chain; this
     * path must create that lifecycle explicitly because it has no chain.
     *
     * A recut is dispatched from a web request, where no historic staging
     * context is active, so the queue payload would carry none and the worker
     * would resolve `source_file_path` against the plain disk root instead of
     * the batch root the run was staged under. Dispatch inside the run's own
     * recorded context so the payload carries it, exactly as
     * {@see ProcessingRunOrchestrator} does for a retry.
     *
     * @param  list<int>  $recutSectionIds  sections to cut again even if their cut has not moved
     */
    public static function dispatchStandalone(MediaProcessingLog $processingLog, array $recutSectionIds = []): void
    {
        if (! self::registerHistoricNestedJob($processingLog)) {
            return;
        }

        $stagingContext = $processingLog->historicStagingContext();

        if (! $stagingContext instanceof HistoricStagingContext) {
            self::dispatchPrepared($processingLog, $recutSectionIds);

            return;
        }

        app(HistoricStagingContextRegistry::class)->within(
            $stagingContext,
            static fn (): null => self::dispatchPrepared($processingLog, $recutSectionIds),
        );
    }

    /**
     * Queue the standalone preparation on the lane that owns this run.
     *
     * @param  list<int>  $recutSectionIds
     */
    private static function dispatchPrepared(MediaProcessingLog $processingLog, array $recutSectionIds): null
    {
        $job = new self($processingLog, true);
        $job->recutSectionIds = $recutSectionIds;
        dispatch($job)->onQueue(app(HistoricProcessingThroughput::class)->queueForRun($processingLog, self::class));

        return null;
    }

    /**
     * Register this standalone preparation as historic nested work before the
     * queue message is visible. A queued/running/retryable row owns the source
     * already; terminal rows are reopened only for a new operator recut.
     *
     * @return bool Whether a new queue message should be dispatched
     */
    public static function registerHistoricNestedJob(MediaProcessingLog $processingLog): bool
    {
        $operationId = $processingLog->historic_import_operation_id;

        if ($operationId === null) {
            return true;
        }

        $jobKey = self::nestedJobKey($processingLog->processing_id);
        $nestedJob = HistoricImportNestedJob::query()->firstOrNew([
            'historic_import_operation_id' => $operationId,
            'job_key' => $jobKey,
        ]);

        if ($nestedJob->exists
            && ($nestedJob->media_processing_log_id !== $processingLog->id
                || $nestedJob->job_type !== self::class)) {
            throw new \RuntimeException(
                'Historic section publication preparation is owned by a different processing run: '
                .$processingLog->processing_id,
            );
        }

        if ($nestedJob->exists && in_array($nestedJob->state, ['queued', 'running', 'retryable'], true)) {
            return false;
        }

        if ($nestedJob->exists && ! in_array($nestedJob->state, ['failed', 'cancelled', 'completed'], true)) {
            throw new \RuntimeException(
                "Historic section publication preparation has an unknown nested state '{$nestedJob->state}' for processing ID: "
                .$processingLog->processing_id,
            );
        }

        $nestedJob->forceFill([
            'media_processing_log_id' => $processingLog->id,
            'job_type' => self::class,
            'state' => 'queued',
            'attempts' => 0,
            'error_fingerprint' => null,
            'dispatched_at' => now(),
            'settled_at' => null,
        ])->save();

        return true;
    }

    public static function nestedJobKey(string $processingId): string
    {
        return 'prepare-section-publication-candidates-'.$processingId;
    }

    /**
     * @return array<int, object>
     */
    public function middleware(): array
    {
        /**
         * The lock has to outlive the job it guards.
         *
         * It expired after 300 seconds against an 1800-second timeout, so any
         * run past five minutes — which extraction of a full service routinely
         * is — left its own lock open and let a second copy start extracting the
         * same sections. The bulk run makes that the normal case rather than the
         * unlucky one.
         */
        return [
            (new WithoutOverlapping('prepare-section-publications-'.$this->processingLog->id))
                ->releaseAfter(60)
                ->expireAfter($this->timeout + 120),
        ];
    }

    public function handle(
        VideoExtractionService $videoExtractor,
        StorageAdapterHelper $storageHelper,
        SectionPublicationHandlerFactory $handlerFactory,
        ServiceSectionPublicationTransitionService $publicationTransitions,
        TalkSpeechChange $talkSpeechChange,
        ServiceTranscriptReader $serviceTranscriptReader,
        TalkReadingPairing $talkReadingPairing,
        ReplacePublishedTalk $replacePublishedTalk,
        HistoricProcessingThroughput $historicProcessingThroughput,
        CueSafeExtractionPlan $cueSafeExtractionPlan,
        RecordedVideoOutput $recordedVideoOutput,
        RequiredMediaOutputs $requiredMediaOutputs,
        PublicationPlanValidator $publicationPlanValidator,
        ProcessingRunFailureHandler $processingRunFailureHandler,
    ): void {
        if (! (bool) config('media-processing.section_publishing.enabled', true)) {
            $this->initializeStepLogging($this->processingLog->processing_id);
            $this->logStepSkipped(ChurchServiceProcessingTimeline::PREPARE_SECTION_PUBLICATION_CANDIDATES, 'Section publishing disabled');
            $this->finishStandalonePreparation($historicProcessingThroughput);

            return;
        }

        if ($this->refreshAndCheckCancellation($this->processingLog)) {
            $this->logStepSkipped(ChurchServiceProcessingTimeline::PREPARE_SECTION_PUBLICATION_CANDIDATES, 'Processing cancelled or log missing');
            $this->cancelStandalonePreparation();

            return;
        }

        if (! $this->processingLog->isWholeServiceRun()) {
            $this->logStepSkipped(ChurchServiceProcessingTimeline::PREPARE_SECTION_PUBLICATION_CANDIDATES, 'Section publication preparation only runs for livestream processing');
            $this->failStandalonePreparation('Section publication preparation requires a livestream processing run.', $processingRunFailureHandler);

            return;
        }

        $this->logStepStart(ChurchServiceProcessingTimeline::PREPARE_SECTION_PUBLICATION_CANDIDATES);
        if ($this->standalone || $this->processingLog->status !== ProcessingStatus::Failed
            || $this->processingLog->processing_metadata?->manualReview?->status !== 'required') {
            $this->markProcessingRunAsProcessing($this->processingLog, ProcessingStep::PreparingSectionPublicationCandidates->value);
        }
        $this->markHistoricNestedJobRunning();

        $retainHours = config()->integer('media-processing.section_publishing.retain_unpublished_hours', 48);

        $sections = ServiceSection::query()
            ->where('media_processing_log_id', $this->processingLog->id)
            ->orderBy('section_order')
            ->orderBy('id')
            ->get();

        if ($sections->isEmpty()) {
            $this->logStepSkipped(ChurchServiceProcessingTimeline::PREPARE_SECTION_PUBLICATION_CANDIDATES, 'No classified sections available for publication review');
            $this->finishStandalonePreparation($historicProcessingThroughput);

            return;
        }

        $pendingApprovalCount = 0;
        $autoPublishCount = 0;

        $waiting = $sections->modelKeys();

        while (($sectionId = array_shift($waiting)) !== null) {
            // Read as its turn comes: the sections ahead of it may have taken an hour to cut.
            $section = ServiceSection::query()->find($sectionId);

            if (! $section instanceof ServiceSection) {
                continue;
            }

            $handler = $handlerFactory->forSection($section);

            if (! $handler instanceof SectionPublicationHandler) {
                $this->withdraw($section, $publicationTransitions);

                continue;
            }

            if ($this->withdrawIfNotCandidate($section, $handler, $publicationTransitions)) {
                continue;
            }

            $plannedAs = $section->mediaSignature();

            // Extract early and run post-extraction hooks (e.g. speaker detection).
            // This must happen before status checks because afterExtraction may
            // enrich the section with data needed for approval review.
            try {
                if (! $this->extractCandidateMediaIfNeeded(
                    $section,
                    $handler,
                    $videoExtractor,
                    $storageHelper,
                    $cueSafeExtractionPlan,
                    $recordedVideoOutput,
                    $requiredMediaOutputs,
                    $publicationPlanValidator,
                    $talkReadingPairing,
                )) {
                    $section->metadata = ServiceSectionMetadata::fromArray([
                        ...($section->metadata?->toArray() ?? []),
                        'publication_candidate_extraction_blocked' => ['reason' => 'source_missing'],
                    ]);
                    $this->saveSectionIfDirty($section);

                    continue;
                }
            } catch (OutputEdgeTimingsMissing $exception) {
                $section->metadata = ServiceSectionMetadata::fromArray([
                    ...($section->metadata?->toArray() ?? []),
                    'publication_candidate_extraction_blocked' => ['reason' => 'edge_word_timings_missing', 'detail' => $exception->getMessage()],
                ]);
                $this->saveSectionIfDirty($section);
                Log::warning('Section extraction blocked by missing edge word timings', ['section_id' => $section->id, 'reason' => $exception->getMessage()]);

                continue;
            } catch (OutputSpanCrossesHeldSection $exception) {
                $section->metadata = ServiceSectionMetadata::fromArray([
                    ...($section->metadata?->toArray() ?? []),
                    'publication_candidate_extraction_blocked' => ['reason' => 'span_crosses_held_section', 'crossed_held_section_ids' => $exception->sectionIds],
                ]);
                $this->saveSectionIfDirty($section);
                Log::warning('Section extraction blocked: its cut reaches held content', ['section_id' => $section->id, 'held_section_ids' => $exception->sectionIds]);

                continue;
            } catch (OutputPlanInvalid $exception) {
                $section->metadata = ServiceSectionMetadata::fromArray([
                    ...($section->metadata?->toArray() ?? []),
                    'publication_candidate_extraction_blocked' => ['reason' => 'cut_plan_invalid', 'plan_violations' => $exception->violations, 'detail' => $exception->getMessage()],
                ]);
                $this->saveSectionIfDirty($section);
                Log::warning('Section extraction blocked: its cut fails validation', ['section_id' => $section->id, 'detail' => $exception->getMessage()]);

                continue;
            }

            // The section is read again once it is cut. Moved or retyped meanwhile, that cut is not
            // its own, so it is planned again; held or refused meanwhile, that is what counts.
            if ($section->mediaSignature() !== $plannedAs) {
                array_unshift($waiting, $sectionId);

                continue;
            }

            if ($this->withdrawIfNotCandidate($section, $handler, $publicationTransitions)) {
                continue;
            }

            $metadata = $section->metadata?->toArray() ?? [];
            unset($metadata['publication_candidate_extraction_blocked']);
            if ($this->isMovedPublishedTalk($section)) {
                $released = data_get($metadata, 'moved_from.extraction');
                $cut = $metadata['publication_candidate_extraction'] ?? null;
                if (! is_array($cut)) {
                    throw new \RuntimeException('A moved talk has no record of its candidate cut.');
                }
                $cut['talk_speech_change'] = $talkSpeechChange->assess(
                    $this->processingLog,
                    is_array($released) ? StringKeyedArray::from($released) : [],
                    StringKeyedArray::from($cut),
                    $serviceTranscriptReader->tryRead($this->processingLog),
                );
                $metadata['publication_candidate_extraction'] = $cut;
            }
            $section->metadata = ServiceSectionMetadata::fromArray($metadata);
            $handler->afterExtraction($section);

            // A talk's output also carries the reading cut with it, and that reading's hold.
            if (HoldSectionForContentReview::isHeld($section->metadata->reviewFlags ?? []) || $talkReadingPairing->heldReading($section) !== null) {
                $section->needs_manual_review = true;
                $this->moveToNotApplicable($section, $publicationTransitions);

                continue;
            }

            if ($section->needs_manual_review) {
                if (
                    $section->publication_status === ServiceSectionPublicationStatus::Published
                    || $section->publication_status === ServiceSectionPublicationStatus::Approved
                    || $section->publication_status === ServiceSectionPublicationStatus::Rejected
                ) {
                    $this->saveSectionIfDirty($section);

                    continue;
                }

                $this->moveToNotApplicable($section, $publicationTransitions);

                continue;
            }

            if ($section->publication_status === ServiceSectionPublicationStatus::Published) {
                if ($handler instanceof SongPublicationHandler || $handler instanceof TalkPublicationHandler) {
                    $handler->refreshPublished($section);
                }
                $this->saveSectionIfDirty($section);

                if ($this->isMovedPublishedTalk($section) && ($candidateId = PublicationCandidate::id($section)) !== null) {
                    $reason = $replacePublishedTalk->execute($this->processingLog->id, $section->id, $candidateId);
                    Log::info('Assessed published talk replacement', [
                        'service_section_id' => $section->id,
                        'candidate_id' => $candidateId,
                        'withheld_because' => $reason,
                    ]);
                }

                continue;
            }

            if (! $handler->requiresApproval($section)) {
                $this->saveSectionIfDirty($section);
                $jobKey = 'auto-publish-section-'.$section->id;

                if ($this->processingLog->historic_import_operation_id !== null) {
                    HistoricImportNestedJob::query()->firstOrCreate(
                        [
                            'historic_import_operation_id' => $this->processingLog->historic_import_operation_id,
                            'job_key' => $jobKey,
                        ],
                        [
                            'media_processing_log_id' => $this->processingLog->id,
                            'job_type' => AutoPublishServiceSection::class,
                            'state' => 'queued',
                            'attempts' => 0,
                            'dispatched_at' => now(),
                        ],
                    );
                }

                $this->chainedPublications[] = (new AutoPublishServiceSection($section->id))
                    ->onQueue($historicProcessingThroughput->queueForRun($this->processingLog, AutoPublishServiceSection::class));
                $autoPublishCount++;

                continue;
            }

            if (
                $section->publication_status !== ServiceSectionPublicationStatus::PendingApproval
                && ! $publicationTransitions->transition($section, ServiceSectionPublicationStatus::PendingApproval)
            ) {
                continue;
            }

            if ($section->unpublished_expires_at === null) {
                $section->unpublished_expires_at = now()->addHours($retainHours);
            }
            $this->saveSectionIfDirty($section);
            $pendingApprovalCount++;
        }

        $this->logStepComplete(
            ChurchServiceProcessingTimeline::PREPARE_SECTION_PUBLICATION_CANDIDATES,
            sprintf('Prepared %d approval candidate(s), queued %d auto-publish job(s)', $pendingApprovalCount, $autoPublishCount)
        );

        if (! $this->standalone) {
            foreach (array_reverse($this->chainedPublications) as $publication) {
                $this->prependToChain($publication);
            }
        }

        $this->finishStandalonePreparation($historicProcessingThroughput);
    }

    /**
     * Whether the section is not one to publish, having been taken out of publication if so.
     *
     * @phpstan-impure
     */
    private function withdrawIfNotCandidate(
        ServiceSection $section,
        SectionPublicationHandler $handler,
        ServiceSectionPublicationTransitionService $publicationTransitions
    ): bool {
        if (! $handler->isEligible($section)) {
            $this->withdraw($section, $publicationTransitions);

            return true;
        }

        $flags = $section->metadata->reviewFlags ?? [];

        if (in_array(ServiceStructureValidator::FLAG_ENSEMBLE_DISAGREES, $flags, true)
            || ($section->section_type === ServiceSectionType::Sermon && HoldSectionForContentReview::isHeld($flags))) {
            $this->moveToNotApplicable($section, $publicationTransitions);

            return true;
        }

        return false;
    }

    /** Take a section out of publication, unless a person or a publication has already settled it. */
    private function withdraw(ServiceSection $section, ServiceSectionPublicationTransitionService $publicationTransitions): void
    {
        if (! in_array($section->publication_status, [
            ServiceSectionPublicationStatus::Published,
            ServiceSectionPublicationStatus::Approved,
            ServiceSectionPublicationStatus::Rejected,
        ], true)) {
            $this->moveToNotApplicable($section, $publicationTransitions);
        }
    }

    private function moveToNotApplicable(
        ServiceSection $section,
        ServiceSectionPublicationTransitionService $publicationTransitions
    ): void {
        if ($section->publication_status === ServiceSectionPublicationStatus::Published) {
            return;
        }

        if (! $publicationTransitions->transition($section, ServiceSectionPublicationStatus::NotApplicable)) {
            return;
        }

        $section->unpublished_expires_at = now();
        $this->saveSectionIfDirty($section);
    }

    /**
     * Save what this job changed. The section's notes are one column, so the entries this job changed
     * go onto the row as it stands now, and anything saved since this job read it is kept (#1506).
     */
    private function saveSectionIfDirty(ServiceSection $section): void
    {
        if (! $section->isDirty('metadata')) {
            $section->save();

            return;
        }

        DB::transaction(static function () use ($section): void {
            $stored = ServiceSection::query()->whereKey($section->getKey())->lockForUpdate()->first();
            $original = $section->getOriginal('metadata');
            $read = $original instanceof ServiceSectionMetadata ? $original->toArray() : [];
            $changed = $section->metadata?->toArray() ?? [];
            $merged = $stored?->metadata?->toArray() ?? $changed;

            foreach (array_keys([...$read, ...$changed]) as $key) {
                if (! array_key_exists($key, $changed)) {
                    unset($merged[$key]);
                } elseif (! array_key_exists($key, $read) || $changed[$key] != $read[$key]) {
                    $merged[$key] = $changed[$key];
                }
            }

            $section->metadata = ServiceSectionMetadata::fromArray($merged);
            $section->save();
        });
    }

    private function isMovedPublishedTalk(ServiceSection $section): bool
    {
        return $section->section_type === ServiceSectionType::ShortTalk
            && $section->publication_status === ServiceSectionPublicationStatus::Published
            && $section->published_sermon_id !== null
            && is_array($section->metadata?->raw['moved_from'] ?? null);
    }

    /** Returns false when the source for a replacement is missing. */
    private function extractCandidateMediaIfNeeded(
        ServiceSection $section,
        SectionPublicationHandler $handler,
        VideoExtractionService $videoExtractor,
        StorageAdapterHelper $storageHelper,
        CueSafeExtractionPlan $cutPlans,
        RecordedVideoOutput $outputs,
        RequiredMediaOutputs $requiredMediaOutputs,
        PublicationPlanValidator $publicationPlanValidator,
        TalkReadingPairing $talkReadingPairing,
    ): bool {
        if ($this->shouldReuseExtractedMedia($section, $handler)) {
            // Provenance written before cuts were recorded has no segments to judge.
            $candidate = $section->metadata?->raw['publication_candidate_extraction'] ?? [];
            $candidate = is_array($candidate) ? StringKeyedArray::from($candidate) : [];
            $recorded = $candidate['segments'] ?? null;
            if (! is_array($recorded)) {
                return true;
            }
            $recorded = PublicationCandidate::canonicalSegments($recorded);
            // The bounds and media version match, but the cut also follows the transcript,
            // edge words and cutting rules (I4): media is reused only for the cut it holds.
            $planned = $cutPlans->forSection($section);
            if (PublicationCandidate::sameMediaPlan($candidate, $planned)) {
                $this->refuseInvalidCut($section, $recorded, $planned['cue_edge_widening'], $planned['unresolved_intervals'] ?? [], $publicationPlanValidator, $talkReadingPairing);

                return true;
            }
        }

        $replacement = $this->isMovedPublishedTalk($section);
        $sourceFilePath = $this->processingLog->source_file_path;
        if (! is_string($sourceFilePath) || $sourceFilePath === '') {
            if ($replacement) {
                return false;
            }

            throw new \RuntimeException('Cannot prepare section candidates: missing source video path');
        }

        $tempDisk = config()->string('media-processing.storage.temp_disk', 'local');
        $isS3TempDisk = $this->isS3Disk($tempDisk);

        if ($isS3TempDisk) {
            if (! Storage::disk($tempDisk)->exists($sourceFilePath)) {
                if ($replacement) {
                    return false;
                }

                throw new \RuntimeException('Cannot prepare section candidates: source video not found on temp disk');
            }

            $localSourcePath = $storageHelper->downloadToTemp(
                $sourceFilePath,
                $tempDisk,
                'local',
                'temp/section-publishing'
            );
        } else {
            $localSourcePath = Storage::disk($tempDisk)->path($sourceFilePath);
            if (! file_exists($localSourcePath)) {
                if ($replacement) {
                    return false;
                }

                throw new \RuntimeException('Cannot prepare section candidates: source video file not found');
            }
        }

        try {
            $provenance = $outputs->provenance($this->processingLog->fresh() ?? $this->processingLog);
            $cutPlan = $cutPlans->forSection($section);
            $this->refuseInvalidCut($section, $cutPlan['segments'], $cutPlan['cue_edge_widening'], $cutPlan['unresolved_intervals'] ?? [], $publicationPlanValidator, $talkReadingPairing);
            $removal = $cutPlan['audio_voice_removal'] ?? null;
            $instrumentsDownloaded = $removal !== null && $storageHelper->isS3CompatibleDisk(Storage::disk($removal['instruments']['disk']));
            $instrumentsPath = $removal === null ? null : ($instrumentsDownloaded
                ? $storageHelper->downloadToTemp($removal['instruments']['path'], $removal['instruments']['disk'], 'local', 'temp/song-end-stems')
                : Storage::disk($removal['instruments']['disk'])->path($removal['instruments']['path']));

            // Candidates carry the sound that will publish (§6.3): listening hears it, and
            // publication promotes the file without treating it again. A service recorded as
            // sound only is cut as the MP3 alone, songs included, and split at its joins.
            $withVideo = $requiredMediaOutputs->requiresMainVideo($this->processingLog);
            $media = $videoExtractor->extractMedia(
                $localSourcePath,
                array_map(static fn (array $segment): array => ['start_time' => (float) $segment['start_time'], 'end_time' => (float) $segment['end_time']], $cutPlan['segments']),
                $handler->audioProfile(),
                $this->processingLog->processing_id.'_section_'.$section->id.'.mp4',
                $cutPlan['audio_fade_out'],
                AudioTreatmentSettings::overridesFor($this->processingLog, $handler->audioProfile()),
                withPublicAudio: $handler->requiresAudioExtraction() || ! $withVideo,
                voiceRemoval: $removal === null ? null
                    : ['from' => $removal['from'], 'instruments_path' => $instrumentsPath, 'instruments_start' => $removal['instruments_start']],
                withVideo: $withVideo,
                sourceMap: $this->processingLog->serviceSourceMap(),
                speechRun: $this->processingLog,
            );
            $tempAudioPath = $media->audioPath;
            $candidateId = (string) Str::uuid();
            $directory = $this->candidateAudioDirectory($section);
            $corpusGeneration = $this->processingLog->corpusRerunOutputGeneration();
            if ($corpusGeneration !== null || $replacement) {
                $directory .= '/'.$candidateId;
            }

            if ($withVideo) {
                $tempVideoPath = $media->requireVideoPath();
                $videoStoragePath = $directory.'/video.mp4';
                $videoReadStream = Storage::disk($tempDisk)->readStream($tempVideoPath);
                if (! is_resource($videoReadStream)) {
                    throw new \RuntimeException('Failed to read extracted section video stream');
                }

                Storage::disk($this->candidateDisk())->put($videoStoragePath, $videoReadStream);
                fclose($videoReadStream);
                $key = ($replacement ? 'talk_replacement_' : 'section_').$section->id;
                $outputs->record($this->processingLog, $key, $this->candidateDisk(), $videoStoragePath, $provenance);
            }

            $publicAudioPath = null;

            if ($handler->requiresAudioExtraction() || ! $withVideo) {
                if ($tempAudioPath === null) {
                    throw new \RuntimeException('Section extraction produced no public audio');
                }
                $publicAudioPath = $videoExtractor->storePublicAudio(
                    $tempAudioPath,
                    $this->processingLog->processing_id.'_section_'.$section->id.'.mp3',
                    $this->candidateDisk(),
                    $directory,
                )['audio_path'];
                $tempAudioPath = null;
            }

            // Cutting took minutes, and the section may have been edited meanwhile: only the clip is this job's.
            $section->refresh();
            $section->extracted_video_path = $withVideo ? $videoStoragePath : null;
            $section->output_media_kind = $withVideo ? MediaOutputKind::Video : MediaOutputKind::Audio;

            if ($publicAudioPath !== null) {
                $section->extracted_audio_path = $publicAudioPath;
            }

            // The candidate was written to the *candidate* disk, so the row has to
            // say so. A section promoted to another disk once keeps naming it
            // otherwise, and every later read — `hasReusableExtractedMedia()`,
            // `HistoricAssetPromotion` — looks where the bytes are not. That is how
            // run 1220 failed a whole re-extraction with "on neither staging nor
            // quarantine" while the replacement sat on staging (P8-Q3's root cause).
            $section->asset_disk = $this->candidateDisk();
            $section->extracted_at = now();
            $section->metadata = ServiceSectionMetadata::fromArray(array_replace(
                $section->metadata?->toArray() ?? [],
                [
                    'publication_candidate_extraction' => [
                        ...$cutPlan,
                        // Publication records which cut it promoted, so a later re-cut is never mistaken for it.
                        'candidate_id' => $candidateId,
                        ...($corpusGeneration === null ? [] : ['corpus_generation' => $corpusGeneration]),
                        'processing_id' => $this->processingLog->processing_id,
                        ...($section->section_type === ServiceSectionType::ShortTalk
                            ? ['source_file_hash' => $this->processingLog->stagedSourceFileHash()] : []),
                        'media_signature' => $section->mediaSignature(),
                        'media_processing' => MediaProcessingVersion::signature(),
                        'audio_treatment' => $media->audio,
                        PublicationCandidate::DIGESTS_KEY => PublicationCandidate::digests($section, $this->candidateDisk()),
                        'extracted_at' => now()->toIso8601String(),
                    ],
                ]
            ));
        } finally {
            if (isset($tempVideoPath)) {
                Storage::disk($tempDisk)->delete($tempVideoPath);
            }
            if (isset($tempAudioPath)) {
                Storage::disk($tempDisk)->delete($tempAudioPath);
            }
            if ($isS3TempDisk) {
                $storageHelper->cleanupTempFile($localSourcePath);
            }
            if (($instrumentsDownloaded ?? false) && isset($instrumentsPath)) {
                $storageHelper->cleanupTempFile($instrumentsPath);
            }
        }

        return true;
    }

    /**
     * The cut a candidate executes, judged by the rules a sermon's is (S6): holds are checked
     * against section bounds, and the edges widen afterwards and can reach a held neighbour
     * through a cue they share, or miss the section altogether.
     *
     * @param  list<array{start_time: float, end_time: float}>  $segments
     * @param  list<array<string, mixed>>  $edges  the planned cut's `cue_edge_widening` audit
     * @param  list<array{interval: array{0: float, 1: float}, section_id: int}>  $unresolved  its `unresolved_intervals`
     */
    private function refuseInvalidCut(
        ServiceSection $section,
        array $segments,
        array $edges,
        array $unresolved,
        PublicationPlanValidator $publicationPlanValidator,
        TalkReadingPairing $talkReadingPairing,
    ): void {
        try {
            $violations = $publicationPlanValidator->validate($this->processingLog, $talkReadingPairing->sectionsCut($section), $segments, $edges, $unresolved);
        } catch (InvalidArgumentException $exception) {
            throw new OutputPlanInvalid([], $exception->getMessage());
        }
        foreach ($violations as $violation) {
            if ($violation['kind'] === 'crosses_held_section') {
                throw new OutputSpanCrossesHeldSection($violation['section_ids']);
            }
        }
        if ($violations !== []) {
            throw new OutputPlanInvalid($violations);
        }
    }

    private function candidateDisk(): string
    {
        return MediaAssetPath::disk();
    }

    private function candidateAudioDirectory(ServiceSection $section): string
    {
        return 'section-publications/'.$section->id.'-'.$this->candidateDirectorySlug($section);
    }

    /**
     * Candidate directories used to be a bare `section-publications/{id}` on the
     * local disk. On the sermon disk — public-read and CDN-fronted — a sequential
     * integer would let unpublished review clips be walked by section id, so the
     * directory gains a component an outsider cannot derive.
     *
     * It is keyed on the application key rather than randomised so that it stays
     * stable for a section: a re-extraction overwrites the previous candidate
     * instead of orphaning it on a bucket nothing will ever clean up.
     */
    private function candidateDirectorySlug(ServiceSection $section): string
    {
        return substr(
            hash_hmac('sha256', 'section-publication-candidate:'.$section->id, config()->string('app.key')),
            0,
            16,
        );
    }

    private function shouldReuseExtractedMedia(ServiceSection $section, SectionPublicationHandler $handler): bool
    {
        if (in_array($section->id, $this->recutSectionIds, true) || ! $handler->hasReusableExtractedMedia($section)) {
            return false;
        }

        $metadata = $section->metadata?->toArray() ?? [];
        $provenance = $metadata['publication_candidate_extraction'] ?? null;

        // With no recorded spans a previous refusal can only be cleared by a fresh cut.
        if (! is_array($provenance)
            || (PublicationCandidate::blockedCut($section) !== null && ! is_array($provenance['segments'] ?? null))) {
            return false;
        }

        // A candidate cut under other processing or other audio settings does not sound as
        // publication would: publication no longer treats it again, so it is re-cut.
        // Reused only while the files are still the bytes the candidate was cut to.
        return ($provenance['processing_id'] ?? null) === $this->processingLog->processing_id
            && ($provenance['media_signature'] ?? null) === $section->mediaSignature()
            && MediaProcessingVersion::matches($provenance['media_processing'] ?? null)
            && PublicationCandidate::settingsMatch(data_get($provenance, 'audio_treatment.settings'), $this->processingLog, $handler->audioProfile())
            && PublicationCandidate::bytesMatch($section);
    }

    protected function onJobFailure(Throwable $exception): void
    {
        $this->initializeStepLogging($this->processingLog->processing_id);
        $this->logStepFailed(
            ChurchServiceProcessingTimeline::PREPARE_SECTION_PUBLICATION_CANDIDATES,
            $exception->getMessage()
        );

        if (! $this->standalone) {
            return;
        }

        $processingLog = $this->processingLog->fresh() ?? $this->processingLog;
        $this->markHistoricNestedJobFailed($exception);
        $this->failRun($processingLog, $exception, app(ProcessingRunFailureHandler::class));
    }

    private function finishStandalonePreparation(HistoricProcessingThroughput $historicProcessingThroughput): void
    {
        if (! $this->standalone) {
            return;
        }

        $processingLog = $this->processingLog->fresh();

        if (! $processingLog instanceof MediaProcessingLog || $processingLog->isCancelled()) {
            $this->cancelStandalonePreparation();

            return;
        }

        $this->markHistoricNestedJobCompleted();

        $this->dispatchTail($processingLog, $historicProcessingThroughput);
    }

    /**
     * End the run as its chain does: what is ready is published, then promotion, then cleanup, which
     * closes the run. A recut after the chain failed at this step is the run's first chance to promote;
     * on 11-02 ten such repairs closed their runs without it and quarantine kept each main video's
     * previous generation. Promotion is idempotent, so a run promoted before its recut only
     * re-verifies, and it does nothing for a run whose files are already on their permanent disk.
     */
    private function dispatchTail(
        MediaProcessingLog $processingLog,
        HistoricProcessingThroughput $throughput,
    ): void {
        $processingId = $processingLog->processing_id;

        Bus::chain([
            ...$this->chainedPublications,
            (new PromoteHistoricAssets($processingLog))->onQueue($throughput->queueForRun($processingLog, PromoteHistoricAssets::class)),
            (new CleanupTemporaryFiles($processingLog))->onQueue($throughput->queueForRun($processingLog, CleanupTemporaryFiles::class)),
        ])->catch(static function (Throwable $exception) use ($processingId): void {
            app(ProcessingRunFailureHandler::class)->handle(
                $processingId,
                $exception,
                ProcessingRunFailureHandler::PROFILE_LIVESTREAM,
                ProcessingStep::PreparingSectionPublicationCandidates->value,
            );
        })->dispatch();
    }

    private function cancelStandalonePreparation(): void
    {
        if (! $this->standalone) {
            return;
        }

        $nestedJob = $this->historicNestedJob();

        if ($nestedJob instanceof HistoricImportNestedJob && $nestedJob->state !== 'completed') {
            $nestedJob->forceFill([
                'state' => 'cancelled',
                'settled_at' => now(),
            ])->save();
        }
    }

    private function failStandalonePreparation(
        string $message,
        ProcessingRunFailureHandler $processingRunFailureHandler,
    ): void {
        if (! $this->standalone) {
            return;
        }

        $processingLog = $this->processingLog->fresh() ?? $this->processingLog;
        $exception = new ProcessingException($message);
        $this->markHistoricNestedJobFailed($exception);
        $this->failRun($processingLog, $exception, $processingRunFailureHandler);
    }

    /** A standalone preparation has no chain to report its failure, so it does so itself. */
    private function failRun(
        MediaProcessingLog $processingLog,
        Throwable $exception,
        ProcessingRunFailureHandler $processingRunFailureHandler,
    ): void {
        $processingRunFailureHandler->handle(
            $processingLog->processing_id,
            $exception,
            ProcessingRunFailureHandler::PROFILE_LIVESTREAM,
            ProcessingStep::PreparingSectionPublicationCandidates->value,
        );
    }

    /**
     * Only a standalone preparation owns the nested row, and only it settles the row. The chain's
     * step re-marked a finished standalone row running and left it so, and cleanup refused run
     * 1220 for ever on it (2026-10-12).
     */
    private function markHistoricNestedJobRunning(): void
    {
        if (! $this->standalone) {
            return;
        }

        $nestedJob = $this->historicNestedJob();

        if (! $nestedJob instanceof HistoricImportNestedJob) {
            return;
        }

        $nestedJob->forceFill([
            'state' => 'running',
            'attempts' => $nestedJob->attempts + 1,
            'error_fingerprint' => null,
            'settled_at' => null,
        ])->save();
    }

    private function markHistoricNestedJobCompleted(): void
    {
        $nestedJob = $this->historicNestedJob();

        if (! $nestedJob instanceof HistoricImportNestedJob) {
            return;
        }

        $nestedJob->forceFill([
            'state' => 'completed',
            'error_fingerprint' => null,
            'settled_at' => now(),
        ])->save();
    }

    private function markHistoricNestedJobFailed(Throwable $exception): void
    {
        $nestedJob = $this->historicNestedJob();

        if (! $nestedJob instanceof HistoricImportNestedJob) {
            return;
        }

        $nestedJob->forceFill([
            'state' => 'failed',
            'error_fingerprint' => hash('sha256', $exception::class."\0".$exception->getMessage()),
            'settled_at' => now(),
        ])->save();
    }

    private function historicNestedJob(): ?HistoricImportNestedJob
    {
        if ($this->processingLog->historic_import_operation_id === null) {
            return null;
        }

        return HistoricImportNestedJob::query()
            ->where('historic_import_operation_id', $this->processingLog->historic_import_operation_id)
            ->where('media_processing_log_id', $this->processingLog->id)
            ->where('job_key', self::nestedJobKey($this->processingLog->processing_id))
            ->where('job_type', self::class)
            ->first();
    }
}
