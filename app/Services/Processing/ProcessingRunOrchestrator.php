<?php

declare(strict_types=1);

namespace App\Services\Processing;

use App\Actions\RedetectForCorpusRerun;
use App\Console\Commands\CleanupOrphanedTempFiles;
use App\Contracts\ProvidesSafeMessage;
use App\Data\HistoricStagingContext;
use App\Data\ProcessingResult;
use App\Enums\HistoricImportOperationState;
use App\Enums\ProcessingStatus;
use App\Enums\ProcessingStep;
use App\Enums\StructureRedetectionGrounds;
use App\Jobs\CleanupTemporaryFiles;
use App\Jobs\ExtractSermon;
use App\Jobs\JoinRecordedParts;
use App\Jobs\PromoteHistoricAssets;
use App\Jobs\StoreSermonVideo;
use App\Models\HistoricImportOperation;
use App\Models\MediaProcessingLog;
use App\Services\ChurchService\Structure\EnsembleReviewGate;
use App\Services\HistoricMedia\HistoricPassInFlightProbe;
use App\Services\HistoricMedia\HistoricProcessingThroughput;
use App\Services\HistoricMedia\HistoricStagingContextRegistry;
use App\Services\Sermon\PublicSermonProtection;
use Carbon\CarbonInterface;
use Illuminate\Bus\Batch;
use Illuminate\Contracts\Queue\Factory as QueueFactory;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * Central dispatcher and state manager for media processing runs.
 *
 * Orchestrates the execution of media processing pipelines by dispatching
 * job chains or batches to their appropriate queues based on the media type.
 * Handles the logic for starting fresh runs, resuming after manual review,
 * retrying failed/cancelled runs, and user-initiated cancellations.
 *
 * @phpstan-import-type RetryPlan from ProcessingPhaseRegistry
 */
class ProcessingRunOrchestrator
{
    /** @var list<string> */
    private const HistoricTailSteps = [
        'notification_sent',
        'notification_skipped',
        'notification_failed',
        'notification_failed_permanently',
        'promoting_historic_assets',
        'cleanup',
    ];

    private const DefaultHistoricTailRecoveryStaleAfterSeconds = 3600;

    public function __construct(
        private readonly ProcessingPipelineBuilder $pipelineBuilder,
        private readonly ProcessingPhaseRegistry $phaseRegistry,
        private readonly ProcessingPhaseResetService $phaseResetService,
        private readonly MediaProcessingRunTransitionService $processingRunTransitions,
        private readonly HistoricProcessingThroughput $historicProcessingThroughput,
        private readonly HistoricStagingContextRegistry $stagingContextRegistry,
    ) {}

    /**
     * Start a new media processing run.
     *
     * Dispatches the appropriate job pipeline based on the log's profile.
     * Audio and direct video runs use linear chains, while livestream runs
     * start with a parallel processing phase before chaining. A run the queue
     * refuses is marked failed before the failure is rethrown.
     *
     * @param  MediaProcessingLog  $processingLog  The log record for the run to start
     *
     * @throws \InvalidArgumentException If the processing pipeline profile is unrecognized
     * @throws \Throwable If dispatching the job chain or batch fails
     */
    /**
     * @param  bool  $resuming  True when this dispatch is resuming a failed run rather
     *                          than starting one. Only a resume may adopt the artifacts a
     *                          previous attempt left behind; a fresh run has none, and a
     *                          deliberate re-run is asking for the work to be redone.
     * @return bool False when the run was held or cancelled, so nothing was queued
     */
    public function start(MediaProcessingLog $processingLog, bool $resuming = false): bool
    {
        if (app(PublicSermonProtection::class)->hold($processingLog)) {
            return false;
        }

        try {
            if ($processingLog->awaitsJoiningOfParts()) {
                // Joining starts the run again, and what follows then has one recording to read.
                return $this->dispatchChain(
                    [new JoinRecordedParts($processingLog)],
                    $this->livestreamQueue(),
                    $processingLog,
                    ProcessingRunFailureHandler::PROFILE_LIVESTREAM,
                );
            }

            return match ($processingLog->processingPipelineProfile()) {
                'audio' => $this->dispatchChain(
                    $this->pipelineBuilder->buildAudioPipeline($processingLog),
                    $this->audioQueue(),
                    $processingLog,
                    ProcessingRunFailureHandler::PROFILE_AUDIO
                ),
                'video' => $this->dispatchChain(
                    $this->pipelineBuilder->buildDirectVideoPipeline($processingLog),
                    $this->videoQueue(),
                    $processingLog,
                    ProcessingRunFailureHandler::PROFILE_VIDEO
                ),
                'video_auto_trim' => $this->dispatchChain(
                    $this->pipelineBuilder->buildAutoTrimVideoPipeline($processingLog),
                    $this->videoQueue(),
                    $processingLog,
                    ProcessingRunFailureHandler::PROFILE_VIDEO_AUTO_TRIM
                ),
                'livestream', 'service_audio' => $this->dispatchLivestreamStart(
                    $processingLog,
                    $this->pipelineBuilder->buildLivestreamParallelJobs($processingLog, $resuming),
                    $this->pipelineBuilder->buildLivestreamChainJobs($processingLog, $resuming),
                ),
                default => throw new \InvalidArgumentException(
                    'Unknown processing pipeline profile: '.$processingLog->processingPipelineProfile()
                ),
            };
        } catch (\Throwable $exception) {
            $this->failRunThatWasNotQueued($processingLog);

            throw $exception;
        }
    }

    /**
     * Start a livestream run from the top, but stop before detection: the corpus re-run's
     * Tier A round (plan §4.0).
     *
     * Transcription runs afresh, as in {@see self::start()}, and the chain ends once the new text
     * is recorded ({@see ProcessingPipelineBuilder::buildLivestreamTranscriptionOnlyChainJobs()}).
     * A Tier B round detects it and {@see self::reExtract()} cuts the media, both on the frozen
     * commit.
     */
    public function startTranscriptionRound(MediaProcessingLog $processingLog): void
    {
        if (! in_array($processingLog->processingPipelineProfile(), ['livestream', 'service_audio'], true)) {
            throw new \InvalidArgumentException('Only a livestream run can start a transcription round.');
        }

        $this->dispatchLivestreamStart(
            $processingLog,
            $this->pipelineBuilder->buildLivestreamTranscriptionOnlyParallelJobs($processingLog),
            $this->pipelineBuilder->buildLivestreamTranscriptionOnlyChainJobs($processingLog),
        );
    }

    /**
     * Resume a processing run that was paused for manual sermon segment confirmation.
     *
     * Only applicable to 'livestream' and 'video_auto_trim' profiles which
     * utilize the segmentation-based pipeline.
     *
     * @param  MediaProcessingLog  $processingLog  The log record awaiting resumption
     *
     * @throws \InvalidArgumentException If manual review is not supported for this profile
     *                                   A chain the queue refuses puts the run's hold back before the failure is rethrown: the caller
     *                                   has already released the hold, and a released run with no chain is otherwise never resumed by
     *                                   the same answer again (service review backlog plan, December 10 journey 1).
     * @throws \Throwable If dispatching the resumed job chain fails
     */
    public function resumeAfterManualReview(MediaProcessingLog $processingLog): void
    {
        $stagingContext = $processingLog->historicStagingContext();

        try {
            if ($stagingContext instanceof HistoricStagingContext) {
                $this->stagingContextRegistry->within($stagingContext, fn () => $this->dispatchPostReviewChain($processingLog));

                return;
            }

            $this->dispatchPostReviewChain($processingLog);
        } catch (\Throwable $exception) {
            $this->processingRunTransitions->reinstateManualReview($processingLog);

            throw $exception;
        }
    }

    /**
     * The chain is serialised with the staging context active at dispatch, so a historic run resumed
     * from outside its batch must enter that context first or its workers look for the run's
     * retained source under the plain temp root.
     */
    private function dispatchPostReviewChain(MediaProcessingLog $processingLog): void
    {
        match ($processingLog->processingPipelineProfile()) {
            'livestream', 'service_audio' => $this->dispatchChain(
                $this->pipelineBuilder->buildLivestreamPostReviewChainJobs($processingLog),
                $this->livestreamQueue(),
                $processingLog,
                ProcessingRunFailureHandler::PROFILE_LIVESTREAM
            ),
            'video_auto_trim' => $this->dispatchChain(
                $this->pipelineBuilder->buildAutoTrimVideoPostReviewChainJobs($processingLog),
                $this->videoQueue(),
                $processingLog,
                ProcessingRunFailureHandler::PROFILE_VIDEO_AUTO_TRIM
            ),
            default => throw new \InvalidArgumentException('Manual sermon review is only available for segmentation-style processing runs.'),
        };
    }

    /**
     * Finish a run that makes no sermon of its own, because its service genuinely held none or
     * because a better recording of the same service already holds it.
     *
     * The run's sections are real and its song and talk clips are still prepared. Dispatching this
     * tail through the same machinery as every other chain keeps the historic per-stage queue
     * routing and the failure handler intact, which a bare `dispatch()` would lose.
     *
     * Where the detector asserted the absence, the service is still held unconfirmed: the run keeps
     * its source until an operator approves the occasion, and nothing about the absence reaches a
     * public surface before then (D1, 2026-09-03).
     */
    public function concludeWithoutOwnSermon(MediaProcessingLog $processingLog): void
    {
        $this->dispatchChain(
            $this->pipelineBuilder->buildServiceWithoutOwnSermonChainJobs($processingLog),
            $this->queueForPipeline($processingLog->processingPipelineProfile()),
            $processingLog,
            $this->failureProfileForPipeline($processingLog->processingPipelineProfile()),
        );
    }

    /**
     * Attempt to retry a failed or cancelled processing run.
     *
     * Consults the PhaseRegistry to determine a surgical retry plan (either
     * resuming from a specific job offset, targeted reset, or full restart)
     * based on the run's last successful state.
     *
     * @param  MediaProcessingLog  $processingLog  The failed or cancelled log
     * @return ProcessingResult The outcome of the retry initiation attempt
     *
     * @throws \Throwable For unexpected orchestration failures
     */
    public function retry(MediaProcessingLog $processingLog): ProcessingResult
    {
        // Two requests at once would each find the run failed and each start a chain for it.
        $lock = Cache::lock('processing-retry:'.$processingLog->processing_id, 120);

        if (! $lock->get()) {
            return ProcessingResult::failure(
                processingId: $processingLog->processing_id,
                message: 'Another retry of this run is being started.',
                errorCode: 'RETRY_IN_PROGRESS'
            );
        }

        try {
            $processingLog->refresh();

            return $this->withRecordedStagingContext(
                $processingLog,
                fn (): ProcessingResult => $this->runRetry($processingLog),
            );
        } catch (\Throwable $exception) {
            Log::error('Failed to retry processing run', [
                'processing_id' => $processingLog->processing_id,
                'error' => $exception->getMessage(),
                'trace' => $exception->getTraceAsString(),
            ]);

            $this->failRunThatWasNotQueued($processingLog);

            $message = $exception instanceof ProvidesSafeMessage
                ? $exception->getSafeMessage()
                : 'An internal error occurred while attempting to retry processing.';

            return ProcessingResult::failure(
                processingId: $processingLog->processing_id,
                message: "Failed to retry processing: {$message}",
                errorCode: 'RETRY_FAILED'
            );
        } finally {
            $lock->release();
        }
    }

    /**
     * Recover only the promotion and cleanup tail of an interrupted historic run.
     *
     * This is deliberately separate from {@see self::retry()}: a stale processing
     * row is not a failed run, and retrying it through the phase registry could
     * repeat paid or otherwise irreversible stages. The caller must name the
     * immutable operation that owns the run; both the foreign key and the
     * operation identity recorded in the run metadata are checked before the two
     * idempotent tail jobs are dispatched.
     */
    public function recoverHistoricTail(
        MediaProcessingLog $processingLog,
        HistoricImportOperation $operation,
    ): ProcessingResult {
        return $this->withRecordedStagingContext($processingLog, function () use ($processingLog, $operation): ProcessingResult {
            return DB::transaction(function () use ($processingLog, $operation): ProcessingResult {
                $lockedLog = MediaProcessingLog::query()
                    ->whereKey($processingLog->getKey())
                    ->lockForUpdate()
                    ->first();

                if (! $lockedLog instanceof MediaProcessingLog) {
                    return ProcessingResult::failure(
                        processingId: $processingLog->processing_id,
                        message: 'The processing run disappeared before recovery could be claimed.',
                        errorCode: 'HISTORIC_TAIL_RUN_MISSING',
                    );
                }

                $metadata = $lockedLog->processing_metadata?->toArray() ?? [];
                $claim = $metadata['historic_tail_recovery'] ?? null;
                $validationError = $this->historicTailValidationError(
                    $lockedLog,
                    $operation,
                    checkStaleness: $claim === null,
                    allowFailedRetry: $claim !== null,
                );

                if ($validationError !== null) {
                    return ProcessingResult::failure(
                        processingId: $lockedLog->processing_id,
                        message: $validationError['message'],
                        errorCode: $validationError['code'],
                    );
                }

                if ($claim !== null) {
                    if (! is_array($claim)
                        || ($claim['operation_id'] ?? null) !== $operation->operation_id
                        || ($claim['processing_id'] ?? null) !== $lockedLog->processing_id) {
                        return ProcessingResult::failure(
                            processingId: $lockedLog->processing_id,
                            message: 'The processing run has an invalid or foreign historic tail recovery claim.',
                            errorCode: 'HISTORIC_TAIL_CLAIM_MISMATCH',
                        );
                    }

                    // A claim on a run that is still processing means the chain it
                    // dispatched is genuinely in flight; do not duplicate it.
                    if ($lockedLog->status === ProcessingStatus::Processing) {
                        return ProcessingResult::success(
                            processingId: $lockedLog->processing_id,
                            message: 'Historic promotion and cleanup tail was already claimed; no duplicate chain dispatched.',
                            statusUrl: route('api.media.processing.status', ['processingId' => $lockedLog->processing_id]),
                            details: ['already_claimed' => true],
                        );
                    }

                    // The run failed under its own claim, so that attempt has
                    // settled and nothing is in flight. Re-claiming is what makes
                    // StoreSermonVideo's promise true: it fails a
                    // run precisely so that the tail stays recoverable.
                    $this->processingRunTransitions->markAsReopened(
                        $lockedLog,
                        $lockedLog->current_step,
                    );
                    $lockedLog->refresh();
                }

                $tailClaim = [
                    'operation_id' => $operation->operation_id,
                    'processing_id' => $lockedLog->processing_id,
                    'job_key' => $lockedLog->historicImportJobKey(),
                    'claimed_at' => now()->toISOString(),
                ];
                $lockedLog->writeProcessingMetadata(
                    static fn (array $metadata): array => [...$metadata, 'historic_tail_recovery' => $tailClaim],
                );

                $pipeline = $lockedLog->processingPipelineProfile();
                $this->dispatchChain(
                    [
                        // A run that made no sermon has no video to store, and storage fails a run with none registered.
                        ...($lockedLog->makesNoSermonOfItsOwn() ? [] : [new StoreSermonVideo($lockedLog)]),
                        new PromoteHistoricAssets($lockedLog),
                        new CleanupTemporaryFiles($lockedLog),
                    ],
                    $this->queueForPipeline($pipeline),
                    $lockedLog,
                    $this->failureProfileForPipeline($pipeline),
                );

                return ProcessingResult::success(
                    processingId: $lockedLog->processing_id,
                    message: 'Historic promotion and cleanup tail dispatched.',
                    statusUrl: route('api.media.processing.status', ['processingId' => $lockedLog->processing_id]),
                );
            });
        });
    }

    /**
     * Re-cut a finished run's sermon from the structure it already has.
     *
     * Confirming or correcting a service's structure changes where the sermon
     * starts and ends, so the published audio has to be rebuilt — but the
     * transcript, RMS log and sections are all still right, and re-running
     * detection would spend an LLM call to produce a different answer, since the
     * detector is not deterministic across passes. So this resumes at the
     * extraction phase, exactly as a retry from that phase would.
     *
     * Unlike {@see self::retry()} it accepts a completed run: that is the whole
     * point. It refuses one whose source media has already been cleaned up, which
     * is the common case for a run that finished — see the command for what an
     * operator can do about that.
     */
    /**
     * Re-derive a completed run's service structure from its corrected transcript.
     *
     * Structure detection reads the full-service transcript. A run whose
     * transcript was unobservable in places had its sections drawn over that
     * void — either as a low-confidence placeholder spanning it, or as no
     * section at all — and once recovery restores the speech, those boundaries
     * describe evidence the run no longer holds.
     *
     * Deliberately separate from {@see self::retry()}, for the reason
     * {@see self::recoverHistoricTail()} is: `retry()` refuses anything that is
     * not failed or cancelled, and these runs are *completed*. Widening that
     * guard would let every caller of `retry()` — the admin retry button
     * included — re-open a terminal run. This entry point states the one case
     * where that is intended and checks it here.
     *
     * The run leaves `completed` while the chain runs and is completed again by
     * it. That is the cost of this operation: an interrupted chain leaves a run
     * that was finished in a failed state, so the caller is expected to have
     * recorded what it replaced.
     *
     * Transcription is not repeated — it precedes this phase — so the corrected
     * transcript is exactly what detection reads. Everything after it is:
     * extraction re-cuts the sermon media, and analysis is re-derived.
     *
     * The corpus re-run (plan §4.0) uses the same entry point on different
     * grounds: the transcript is unchanged and the detection code is not.
     */
    public function redetectServiceStructure(
        MediaProcessingLog $processingLog,
        StructureRedetectionGrounds $grounds = StructureRedetectionGrounds::RecoveredTranscript,
    ): ProcessingResult {
        try {
            return $this->withRecordedStagingContext($processingLog, function () use ($processingLog, $grounds): ProcessingResult {
                $error = $this->structureRedetectionValidationError($processingLog, $grounds);

                if ($error !== null) {
                    return ProcessingResult::failure(
                        processingId: $processingLog->processing_id,
                        message: $error['message'],
                        errorCode: $error['code'],
                    );
                }

                $plan = $this->phaseRegistry->structureRedetectionPlanFor($processingLog);

                if ($plan === null) {
                    return ProcessingResult::failure(
                        processingId: $processingLog->processing_id,
                        message: 'This run has no structure detection phase to resume from.',
                        errorCode: 'NO_DETECTION_PHASE'
                    );
                }

                // A corpus re-run round stops before extraction (plan §4.0): it is repeated
                // after every detector fix, and the frozen commit's re-extraction cuts the
                // media once.
                $detectionOnly = $grounds === StructureRedetectionGrounds::CorpusRerun;

                if (! $detectionOnly) {
                    // Extraction follows detection and will re-cut media this run has
                    // already published; without this the store step refuses.
                    $processingLog->markAsReExtraction();
                }

                Log::info('Re-deriving service structure', [
                    'processing_id' => $processingLog->processing_id,
                    'historic_import_operation_id' => $processingLog->historic_import_operation_id,
                    'grounds' => $grounds->value,
                    'detection_only' => $detectionOnly,
                ]);

                return $this->retryWithChainFromPlan($processingLog->fresh() ?? $processingLog, $plan, $detectionOnly);
            });
        } catch (\Throwable $exception) {
            Log::error('Failed to re-derive service structure', [
                'processing_id' => $processingLog->processing_id,
                'error' => $exception->getMessage(),
            ]);

            return ProcessingResult::failure(
                processingId: $processingLog->processing_id,
                message: 'Failed to re-derive service structure: '.$exception->getMessage(),
                errorCode: 'STRUCTURE_REDETECTION_FAILED'
            );
        }
    }

    /**
     * Why this run may not be re-detected, or null when it may — for a caller
     * that wants to report before dispatching.
     *
     * Runs inside the run's staging context, because the source check does.
     *
     * @return array{code: string, message: string}|null
     */
    public function structureRedetectionRefusal(
        MediaProcessingLog $processingLog,
        StructureRedetectionGrounds $grounds = StructureRedetectionGrounds::RecoveredTranscript,
    ): ?array {
        $context = $processingLog->historicStagingContext();
        $check = fn (): ?array => $this->structureRedetectionValidationError($processingLog, $grounds);

        // Mirrors withRecordedStagingContext(): a run that records no context and
        // claims no batch resolves its keys as configured, and only a run that
        // claims a batch without an active context cannot be resolved at all.
        if (! $context instanceof HistoricStagingContext) {
            if ($processingLog->historicImportJobKey() !== null && ! $this->stagingContextRegistry->isActive()) {
                return [
                    'code' => 'HISTORIC_STAGING_CONTEXT_MISSING',
                    'message' => 'This historic run records no staging context, so its retained artifacts cannot be resolved.',
                ];
            }

            return $check();
        }

        try {
            return $this->stagingContextRegistry->within($context, $check);
        } catch (\Throwable $exception) {
            return ['code' => 'STAGING_CONTEXT_UNAVAILABLE', 'message' => $exception->getMessage()];
        }
    }

    /**
     * Why this run may not be re-detected, or null when it may.
     *
     * Narrow on purpose. On recovered-transcript grounds the transcript-replay
     * stamp is the load-bearing check: it is the evidence that this run's
     * transcript actually changed after its structure was projected, so the set
     * can only ever be runs a recovery replay touched. On corpus re-run grounds
     * the caller proves membership of a snapshotted batch
     * ({@see RedetectForCorpusRerun}). Neither is a general
     * "re-run a completed run" facility.
     *
     * @return array{code: string, message: string}|null
     */
    private function structureRedetectionValidationError(MediaProcessingLog $processingLog, StructureRedetectionGrounds $grounds): ?array
    {
        if ($processingLog->isRetired() || $processingLog->superseded_at !== null) {
            return ['code' => 'RUN_RETIRED', 'message' => 'A retired or superseded run holds no structure worth re-deriving.'];
        }

        /**
         * A failed run belongs here as much as a completed one, and for a
         * plainer reason: there is nothing to re-open. Run #1035 projected its
         * structure from a transcript holding 22 words, then failed downstream
         * at ExtractSermon on "no speech block met the 20-minute threshold" —
         * a verdict inherited from a projection made against almost nothing.
         * Its ordinary retry resumes at the extraction phase and re-reads that
         * same structure, so only re-detection reaches the evidence that
         * changed. What must stay excluded is a run still in flight.
         */
        if (! in_array($processingLog->status, [ProcessingStatus::Completed, ProcessingStatus::Failed], true)) {
            return [
                'code' => 'RUN_NOT_SETTLED',
                'message' => 'Structure re-detection needs a run that has settled; this one is '.$processingLog->status->value.'.',
            ];
        }

        // On corpus re-run grounds the transcript is meant to be unchanged: the
        // detection code is what moved.
        $refusal = $grounds === StructureRedetectionGrounds::RecoveredTranscript
            ? $this->recoveredTranscriptRefusal($processingLog)
            : null;

        if ($refusal !== null) {
            return $refusal;
        }

        $source = $processingLog->source_file_path;

        /**
         * Resolved exactly as {@see ExtractSermon} resolves it, and
         * only ever from inside the run's staging context: the staging guard
         * rewrites `temp_disk` to the staging disk and re-roots that at the
         * batch, so naming a disk here instead of asking the config would report
         * every retained source as lost.
         */
        $tempDisk = (string) config('media-processing.storage.temp_disk', 'local');

        if (! is_string($source) || $source === '' || ! Storage::disk($tempDisk)->exists($source)) {
            return [
                'code' => 'SOURCE_UNAVAILABLE',
                'message' => 'The source recording is gone, so extraction would fail after detection succeeded.',
            ];
        }

        return null;
    }

    /**
     * Why a recovery replay does not justify re-detection, or null when it does.
     *
     * @return array{code: string, message: string}|null
     */
    private function recoveredTranscriptRefusal(MediaProcessingLog $processingLog): ?array
    {
        $replay = $processingLog->transcriptRecoveryReplay();

        if ($replay === null) {
            return [
                'code' => 'TRANSCRIPT_UNCHANGED',
                'message' => 'This run\'s transcript has not changed since its structure was projected.',
            ];
        }

        /**
         * The stamp says a replay ran, not that it found anything. Run #1004 is
         * the case: 4,317 blind seconds, both banked retries empty, nought words
         * before and nought after. Re-detecting reads the same transcript the
         * first projection read and costs two provider calls to reach the same
         * answer.
         *
         * Fail closed, like every guard around it: the stamp must *demonstrate*
         * a gain, so a stamp that carries no counts is refused rather than
         * assumed good.
         */
        if ((int) ($replay['words_after'] ?? 0) <= (int) ($replay['words_before'] ?? 0)) {
            return [
                'code' => 'RECOVERY_ADDED_NOTHING',
                'message' => 'The recovery replay shows no words recovered, so re-detection would read the same evidence.',
            ];
        }

        return null;
    }

    public function reExtract(MediaProcessingLog $processingLog, bool $corpusRerun = false): ProcessingResult
    {
        $projectionRefusal = app(EnsembleReviewGate::class)->projectionRefusal($processingLog);

        if ($projectionRefusal !== null) {
            return ProcessingResult::failure(processingId: $processingLog->processing_id, message: $projectionRefusal, errorCode: 'STRUCTURE_RECOMPOSE_REQUIRED');
        }

        try {
            return $this->withRecordedStagingContext($processingLog, function () use ($processingLog, $corpusRerun): ProcessingResult {
                $plan = $this->phaseRegistry->reExtractionPlanFor($processingLog);

                if ($plan === null) {
                    return ProcessingResult::failure(
                        processingId: $processingLog->processing_id,
                        message: 'This run has no extraction phase to resume from.',
                        errorCode: 'NO_EXTRACTION_PHASE'
                    );
                }

                // The store step refuses to overwrite a published video unless the run
                // says it is deliberately re-cutting one.
                $processingLog->markAsReExtraction($corpusRerun);
                app(PublicSermonProtection::class)->allowOnRequest($processingLog);

                return $this->retryWithChainFromPlan($processingLog, $plan);
            });
        } catch (\Throwable $exception) {
            Log::error('Failed to re-extract sermon', [
                'processing_id' => $processingLog->processing_id,
                'error' => $exception->getMessage(),
            ]);

            $this->failRunThatWasNotQueued($processingLog);

            return ProcessingResult::failure(
                processingId: $processingLog->processing_id,
                message: 'Failed to re-extract sermon: '.$exception->getMessage(),
                errorCode: 'RE_EXTRACTION_FAILED'
            );
        }
    }

    /**
     * Run a callback with the historic staging context the run recorded, so its
     * retained artifacts resolve against the batch root they were written under.
     *
     * @param  \Closure(): ProcessingResult  $callback
     */
    private function withRecordedStagingContext(MediaProcessingLog $processingLog, \Closure $callback): ProcessingResult
    {
        $stagingContext = $processingLog->historicStagingContext();

        if ($stagingContext instanceof HistoricStagingContext) {
            return $this->stagingContextRegistry->within($stagingContext, $callback);
        }

        if ($processingLog->historicImportJobKey() !== null && ! $this->stagingContextRegistry->isActive()) {
            return ProcessingResult::failure(
                processingId: $processingLog->processing_id,
                message: 'This historic run records no staging context, so its retained artifacts cannot be resolved.',
                errorCode: 'HISTORIC_STAGING_CONTEXT_MISSING'
            );
        }

        return $callback();
    }

    /**
     * A run left open with no job anywhere that could move it on.
     *
     * The status alone cannot say this: a run whose worker was killed, or whose first job failed inside
     * the `Queue::before` staging activation, keeps reading `pending` or `processing` for ever, and
     * `isRetryable()` accepts neither, so recovery required hand-forcing the row (2026-09-03).
     * Requiring every processing queue to be empty, the import's included, is deliberately
     * conservative: `size()` counts waiting, delayed and reserved jobs, so a run genuinely mid-flight
     * can never be mistaken for one that stopped, and no staleness threshold has to be guessed.
     *
     * The probe is resolved late rather than injected, for the same reason
     * {@see HistoricProcessingThroughput::historicQueueFor()} resolves its
     * registry late: it depends on the queue factory, and this orchestrator is
     * itself resolved while the queue manager is being built, so constructor
     * injection closes a container cycle that crashes the process outright
     * rather than raising anything catchable.
     */
    private function hasStoppedPartway(MediaProcessingLog $processingLog): bool
    {
        $isOpen = in_array($processingLog->status, [
            ProcessingStatus::Pending,
            ProcessingStatus::Started,
            ProcessingStatus::Processing,
        ], true);

        if (! $isOpen || app(HistoricPassInFlightProbe::class)->inFlightCount() > 0) {
            return false;
        }

        /** @var array<string, string> $queues */
        $queues = config('media-processing.queues');
        $connection = app(QueueFactory::class)->connection();

        return collect($queues)->unique()->every(static fn (string $queue): bool => $connection->size($queue) === 0);
    }

    /**
     * Resolve and dispatch the retry plan. Always runs with the run's historic staging
     * context active when it has one, so artifact keys resolve against the same batch root
     * the original attempt wrote them under.
     */
    private function runRetry(MediaProcessingLog $processingLog): ProcessingResult
    {
        if (! $processingLog->status->isRetryable() && ! $this->hasStoppedPartway($processingLog)) {
            return ProcessingResult::failure(
                processingId: $processingLog->processing_id,
                message: 'Processing is not in failed or cancelled state',
                errorCode: 'PROCESSING_NOT_FAILED'
            );
        }

        if (ProcessingRunAttempt::isStepRunning($processingLog)) {
            return ProcessingResult::failure(
                processingId: $processingLog->processing_id,
                message: 'Nothing has been started: a step of the earlier attempt is still finishing. Try again when it has.',
                errorCode: 'STEP_STILL_RUNNING'
            );
        }

        // A retry never answers whether a public sermon is replaced: a script can ask for one.
        $protection = app(PublicSermonProtection::class);
        $held = PublicSermonProtection::isHeldForChoice($processingLog);
        $restart = $held || $protection->reopen($processingLog);

        if ($protection->awaitingChoice($processingLog)->isNotEmpty()) {
            if (! $held) {
                $this->processingRunTransitions->resetForRetry($processingLog);
                $protection->hold($processingLog);
            }

            return $this->sermonChoiceRequired($processingLog);
        }

        if ($restart) {
            return $this->restartHeldRun($processingLog);
        }

        $protection->resumeFromSermon($processingLog);

        /** @var RetryPlan $retryPlan */
        $retryPlan = $this->phaseRegistry->retryPlanFor($processingLog);

        return match ($retryPlan['action']) {
            'dispatch_chain', 'dispatch_livestream_chain' => $this->retryWithChainFromPlan($processingLog, $retryPlan),
            'restart', 'restart_livestream' => $this->restart($processingLog),
            default => throw new \InvalidArgumentException(
                'Unknown retry plan action: '.get_debug_type($retryPlan['action'])
            ),
        };
    }

    private function sermonChoiceRequired(MediaProcessingLog $processingLog): ProcessingResult
    {
        return ProcessingResult::failure(
            processingId: $processingLog->processing_id,
            message: 'Nothing has been processed. This service already has a sermon from another recording. Choose which recording to use: '
                .route('admin.recordings.sermon-segment', $processingLog->processing_id),
            errorCode: 'SERMON_CHOICE_REQUIRED'
        );
    }

    /**
     * Report a retry by whether its jobs were queued: the run can be cancelled while it is prepared.
     */
    private function retryResult(MediaProcessingLog $processingLog, bool $queued): ProcessingResult
    {
        if (! $queued) {
            return ProcessingResult::failure(
                processingId: $processingLog->processing_id,
                message: 'Nothing has been started: the run was cancelled while the retry was being prepared.',
                errorCode: 'RETRY_NOT_STARTED'
            );
        }

        return ProcessingResult::success(
            processingId: $processingLog->processing_id,
            message: 'Processing retry initiated successfully',
            statusUrl: route('api.media.processing.status', ['processingId' => $processingLog->processing_id])
        );
    }

    /**
     * @return array{code: string, message: string}|null
     */
    private function historicTailValidationError(
        MediaProcessingLog $processingLog,
        HistoricImportOperation $operation,
        bool $checkStaleness = true,
        bool $allowFailedRetry = false,
    ): ?array {
        // A run that failed while holding its own tail claim is the retry case,
        // not a foreign failure: its previous tail attempt has already settled.
        $statusIsRecoverable = $processingLog->status === ProcessingStatus::Processing
            || ($allowFailedRetry && $processingLog->status === ProcessingStatus::Failed);

        if (! $statusIsRecoverable) {
            return [
                'code' => 'HISTORIC_TAIL_NOT_PROCESSING',
                'message' => 'Historic tail recovery requires a run that must still be processing.',
            ];
        }

        if ($processingLog->historic_import_operation_id === null
            || $processingLog->historicImportJobKey() === null) {
            return [
                'code' => 'HISTORIC_TAIL_NOT_HISTORIC',
                'message' => 'The processing run is not a historic run owned by an import operation.',
            ];
        }

        if ($processingLog->historic_import_operation_id !== $operation->id) {
            return [
                'code' => 'HISTORIC_TAIL_OPERATION_MISMATCH',
                'message' => 'The processing run does not belong to the named historic operation.',
            ];
        }

        $recordedOperationId = data_get(
            $processingLog->processing_metadata?->toArray(),
            'historic_import.operation_id',
        );

        if (! is_string($recordedOperationId) || $recordedOperationId !== $operation->operation_id) {
            return [
                'code' => 'HISTORIC_TAIL_METADATA_OPERATION_MISMATCH',
                'message' => 'The processing metadata operation identity does not match the named historic operation.',
            ];
        }

        $stagingContext = $processingLog->historicStagingContext();

        if ($stagingContext instanceof HistoricStagingContext
            && ! $this->stagingContextMatchesOperation($stagingContext, $operation)) {
            return [
                'code' => 'HISTORIC_TAIL_STAGING_CONTEXT_MISMATCH',
                'message' => 'The staging context manifest and plan hashes do not match the named historic operation.',
            ];
        }

        if (in_array($operation->state, [
            HistoricImportOperationState::RoundCloseoutRequired,
            HistoricImportOperationState::Complete,
        ], true)) {
            return [
                'code' => 'HISTORIC_TAIL_OPERATION_CLOSED',
                'message' => 'The named historic operation is closing or already closed.',
            ];
        }

        if ($operation->accepted_deadline?->isPast() === true) {
            return [
                'code' => 'HISTORIC_TAIL_OPERATION_EXPIRED',
                'message' => 'The named historic operation deadline has elapsed.',
            ];
        }

        if ($checkStaleness && ! $this->historicTailIsStale($processingLog)) {
            return [
                'code' => 'HISTORIC_TAIL_NOT_STALE',
                'message' => 'The processing run is not stale; refusing to recover a fresh or live run.',
            ];
        }

        // StoreSermonVideo is the tail's first link and records
        // SermonSubmitted when it fails, so a run failed under its own tail claim
        // sits there rather than at the step it reached. Treating that as off-tail
        // would mean its failure destroyed the state its own recovery needs.
        $tailSteps = $allowFailedRetry
            ? [...self::HistoricTailSteps, ProcessingStep::SermonSubmitted->value]
            : self::HistoricTailSteps;

        if (! in_array($this->canonicalTailStep($processingLog->current_step), $tailSteps, true)) {
            return [
                'code' => 'HISTORIC_TAIL_WRONG_STEP',
                'message' => 'The processing run is not at the promotion/cleanup tail.',
            ];
        }

        return null;
    }

    private function stagingContextMatchesOperation(
        HistoricStagingContext $stagingContext,
        HistoricImportOperation $operation,
    ): bool {
        $manifestHashes = $operation->manifest_hashes;
        $expectedManifestHash = $manifestHashes['historic_video'] ?? $manifestHashes['video'] ?? null;

        if (! is_string($expectedManifestHash) || $expectedManifestHash === '') {
            return false;
        }

        if ($operation->plan_hash === '') {
            return false;
        }

        return hash_equals($expectedManifestHash, $stagingContext->manifestHash)
            && hash_equals($operation->plan_hash, $stagingContext->planHash);
    }

    private function historicTailIsStale(MediaProcessingLog $processingLog): bool
    {
        $lastActivity = collect([$processingLog->started_at, $processingLog->updated_at])
            ->filter(static fn (mixed $timestamp): bool => $timestamp instanceof CarbonInterface)
            ->sortByDesc(static fn (CarbonInterface $timestamp): int => $timestamp->getTimestamp())
            ->first();

        if (! $lastActivity instanceof CarbonInterface) {
            return false;
        }

        $configuredThreshold = config(
            'media-processing.historic_import.tail_recovery_stale_after_seconds',
            self::DefaultHistoricTailRecoveryStaleAfterSeconds,
        );
        $threshold = is_numeric($configuredThreshold) ? (int) $configuredThreshold : 0;

        if ($threshold <= 0) {
            return false;
        }

        return $lastActivity->isBefore(now()->subSeconds($threshold));
    }

    private function canonicalTailStep(?string $step): ?string
    {
        return $step === null ? null : ProcessingStep::canonicalize($step);
    }

    private function queueForPipeline(string $pipeline): string
    {
        return match ($pipeline) {
            'video', 'video_auto_trim' => $this->videoQueue(),
            'livestream', 'service_audio' => $this->livestreamQueue(),
            default => $this->audioQueue(),
        };
    }

    private function failureProfileForPipeline(string $pipeline): string
    {
        return match ($pipeline) {
            'video' => ProcessingRunFailureHandler::PROFILE_VIDEO,
            'video_auto_trim' => ProcessingRunFailureHandler::PROFILE_VIDEO_AUTO_TRIM,
            'livestream', 'service_audio' => ProcessingRunFailureHandler::PROFILE_LIVESTREAM,
            default => ProcessingRunFailureHandler::PROFILE_AUDIO,
        };
    }

    /**
     * Terminate an active processing run.
     *
     * Its files are kept, because a cancelled run can be retried and a job may
     * still be reading them; {@see CleanupOrphanedTempFiles} removes them later.
     *
     * @param  MediaProcessingLog  $processingLog  The log record for the run to cancel
     * @return bool True if the cancellation transition was successful
     */
    public function cancel(MediaProcessingLog $processingLog): bool
    {
        if ($processingLog->status === ProcessingStatus::Completed) {
            return false;
        }

        $alreadyCancelled = $processingLog->isCancelled();
        $cancelled = $this->processingRunTransitions->markAsCancelled(
            $processingLog,
            'Processing cancelled by user'
        );

        if (! $alreadyCancelled) {
            app(PublicSermonProtection::class)->giveBack($processingLog, stepMayBeRunning: true);
        }

        return $cancelled;
    }

    /**
     * @param  array<int, object>  $jobs
     * @return bool False when the run was cancelled first, so nothing was queued
     */
    private function dispatchChain(array $jobs, string $queueName, MediaProcessingLog $processingLog, string $failureProfile): bool
    {
        $processingId = $processingLog->processing_id;

        if (! $this->shouldDispatch($processingId)) {
            return false;
        }

        $mainChainId = $this->historicMainChainId($processingLog);
        $chain = Bus::chain($mainChainId === null ? $jobs : $this->assignHistoricQueues($jobs))
            ->catch(function (\Throwable $exception) use ($processingId, $failureProfile): void {
                /**
                 * Late-resolve the failure handler instead of capturing $this so that the
                 * closure remains safely serializable by Laravel's queue infrastructure
                 * (the orchestrator's dependency graph may contain non-serializable
                 * collaborators like swapped-in test doubles).
                 */
                app(ProcessingRunFailureHandler::class)->handle($processingId, $exception, $failureProfile);
            });

        /**
         * A historic chain carries a per-job queue from `assignHistoricQueues`,
         * so naming one queue for the whole chain here would flatten the
         * per-stage routing back into a single pool.
         */
        if ($mainChainId === null) {
            $chain->onQueue($queueName);
        }

        ProcessingRunAttempt::dispatching($processingLog, static fn () => $chain->dispatch());

        $this->recordHistoricQueueDispatch($processingId, $mainChainId, mainChainDispatched: true);

        return true;
    }

    /**
     * @param  non-empty-list<object>  $parallelJobs
     * @param  non-empty-list<object>  $chainJobs
     */
    private function dispatchLivestreamStart(MediaProcessingLog $processingLog, array $parallelJobs, array $chainJobs): bool
    {
        $queueName = $this->livestreamQueue();
        $processingId = $processingLog->processing_id;
        $mainChainId = $this->historicMainChainId($processingLog);

        $pending = Bus::batch($parallelJobs)
            ->then(function (Batch $batch) use ($chainJobs, $queueName, $processingId): void {
                $processingLog = MediaProcessingLog::query()->where('processing_id', $processingId)->first();

                if (! $processingLog instanceof MediaProcessingLog || ! $this->shouldDispatch($processingId)) {
                    return;
                }

                $this->dispatchChain(
                    $chainJobs,
                    $queueName,
                    $processingLog,
                    ProcessingRunFailureHandler::PROFILE_LIVESTREAM,
                );
            })
            ->catch(function (Batch $batch, \Throwable $exception) use ($processingId): void {
                app(ProcessingRunFailureHandler::class)->handle(
                    $processingId,
                    $exception,
                    ProcessingRunFailureHandler::PROFILE_LIVESTREAM
                );
            })
            ->onQueue($mainChainId === null ? $queueName : $this->historicProcessingThroughput->fanOutQueue());
        $batch = ProcessingRunAttempt::dispatching($processingLog, static fn (): Batch => $pending->dispatch());

        if ($mainChainId !== null) {
            $this->recordHistoricQueueDispatch($processingId, $mainChainId, $batch->id);
        }

        return true;
    }

    /**
     * @param  bool  $detectionOnly  end a livestream chain before extraction; the offset counts
     *                               over the same jobs, because the detection-only chain shares
     *                               the full chain's prefix
     */
    private function retryWithChain(MediaProcessingLog $processingLog, string $pipeline, int $jobOffset, bool $detectionOnly = false): ProcessingResult
    {
        $this->processingRunTransitions->resetForRetry($processingLog);

        $freshLog = $processingLog->fresh() ?? $processingLog;

        $jobs = match ($pipeline) {
            'audio' => array_slice($this->pipelineBuilder->buildAudioPipeline($freshLog), $jobOffset),
            'video' => array_slice($this->pipelineBuilder->buildDirectVideoPipeline($freshLog), $jobOffset),
            'video_auto_trim' => array_slice($this->pipelineBuilder->buildAutoTrimVideoPipeline($freshLog), $jobOffset),
            'livestream', 'service_audio' => array_slice($detectionOnly
                ? $this->pipelineBuilder->buildLivestreamDetectionOnlyChainJobs($freshLog, resuming: true)
                : $this->pipelineBuilder->buildLivestreamChainJobs($freshLog, resuming: true), $jobOffset),
            default => [],
        };

        if ($jobs === []) {
            Log::warning('Retry plan resolved to an empty job chain', [
                'processing_id' => $processingLog->processing_id,
                'pipeline' => $pipeline,
                'job_offset' => $jobOffset,
            ]);

            $this->failRunThatWasNotQueued($processingLog);

            return ProcessingResult::failure(
                processingId: $processingLog->processing_id,
                message: 'No retryable work remained for this processing run',
                errorCode: 'EMPTY_RETRY_PLAN'
            );
        }

        return $this->retryResult($processingLog, $this->dispatchChain(
            $jobs,
            $this->queueForPipeline($pipeline),
            $processingLog,
            $this->failureProfileForPipeline($pipeline),
        ));
    }

    /**
     * @param  RetryPlan  $retryPlan
     */
    private function retryWithChainFromPlan(MediaProcessingLog $processingLog, array $retryPlan, bool $detectionOnly = false): ProcessingResult
    {
        $pipeline = $retryPlan['pipeline'] ?? null;
        $jobOffset = $retryPlan['job_offset'] ?? null;

        if (! is_string($pipeline) || ! is_int($jobOffset)) {
            return ProcessingResult::failure(
                processingId: $processingLog->processing_id,
                message: 'Retry plan was incomplete for this processing run',
                errorCode: 'INVALID_RETRY_PLAN'
            );
        }

        $this->phaseResetService->resetForRetry($processingLog, $retryPlan);

        return $this->retryWithChain($processingLog, $pipeline, $jobOffset, $detectionOnly);
    }

    /**
     * Start a run again from the beginning, keeping what an earlier attempt left that can be used.
     * A run held for {@see PublicSermonProtection} has usually done nothing yet, whatever its kind.
     */
    public function restartHeldRun(MediaProcessingLog $processingLog): ProcessingResult
    {
        return $this->restart($processingLog);
    }

    private function restart(MediaProcessingLog $processingLog): ProcessingResult
    {
        $this->processingRunTransitions->resetForRetry($processingLog);
        $processingLog->segments()->delete();

        $run = $processingLog->fresh() ?? $processingLog;
        $queued = $this->start($run, resuming: true);

        return ! $queued && PublicSermonProtection::isHeldForChoice($run->refresh())
            ? $this->sermonChoiceRequired($run)
            : $this->retryResult($processingLog, $queued);
    }

    private function audioQueue(): string
    {
        return (string) config('media-processing.queues.audio', 'audio-processing');
    }

    private function videoQueue(): string
    {
        return (string) config('media-processing.queues.video', config('media-processing.types.video.queue', 'video-processing'));
    }

    private function livestreamQueue(): string
    {
        return (string) config('media-processing.queues.livestream', 'livestream-processing');
    }

    /**
     * Fail a run whose jobs never reached the queue. Left `pending` it would wait for ever: nothing is
     * coming to advance it, it cannot be retried, and it holds the deduplication key of its upload, so
     * sending the file again is answered with the dead run (#1460). A run a job has already moved on
     * keeps the state that job gave it.
     *
     * A historic run is left alone. Its dispatch is recorded on the run after the jobs are queued, so a
     * failure to record it arrives here while they are live. Left `pending` it can still be retried once
     * the queues are empty ({@see self::hasStoppedPartway()}).
     */
    private function failRunThatWasNotQueued(MediaProcessingLog $processingLog): void
    {
        $run = $processingLog->fresh();

        if ($run?->status === ProcessingStatus::Pending && $run->historicImportJobKey() === null) {
            $this->processingRunTransitions->markAsFailed($run, 'The recording could not be queued for processing.');
        }
    }

    private function shouldDispatch(string $processingId): bool
    {
        $processingLog = MediaProcessingLog::query()
            ->where('processing_id', $processingId)
            ->first();

        if (! $processingLog instanceof MediaProcessingLog) {
            return false;
        }

        if ($processingLog->isCancelled()) {
            Log::info('Skipping downstream dispatch for cancelled processing run', [
                'processing_id' => $processingId,
            ]);

            return false;
        }

        return true;
    }

    private function historicMainChainId(MediaProcessingLog $processingLog): ?string
    {
        $metadata = $processingLog->processing_metadata?->toArray() ?? [];
        $jobKey = data_get($metadata, 'historic_import.job_key');

        if (! is_string($jobKey) || $jobKey === '') {
            return null;
        }

        return hash('sha256', "historic-main-chain\0{$jobKey}");
    }

    /**
     * @param  array<int, object>  $jobs
     * @return array<int, object>
     */
    private function assignHistoricQueues(array $jobs): array
    {
        foreach ($jobs as $job) {
            if (! method_exists($job, 'onQueue')) {
                throw new \LogicException('Historic processing job '.get_class($job).' cannot be routed to a calibrated queue.');
            }

            $job->onQueue($this->historicProcessingThroughput->queueFor($job));
        }

        return $jobs;
    }

    /**
     * Record what a historic run was dispatched as, so the readiness auditor can
     * wait for the whole shape of the work rather than just the parent log. The
     * row is re-read rather than written through the caller's instance because
     * the pipeline may have advanced it since.
     */
    private function recordHistoricQueueDispatch(
        string $processingId,
        ?string $mainChainId,
        ?string $fanOutBatchId = null,
        bool $mainChainDispatched = false,
    ): void {
        if ($mainChainId === null && $fanOutBatchId === null) {
            return;
        }

        $processingLog = MediaProcessingLog::query()->where('processing_id', $processingId)->first();

        if (! $processingLog instanceof MediaProcessingLog) {
            return;
        }

        $historicImport = $processingLog->processing_metadata?->toArray()['historic_import'] ?? null;

        if (! is_array($historicImport) || ! is_string($historicImport['job_key'] ?? null)) {
            return;
        }

        $dispatched = [];

        if ($mainChainId !== null) {
            $dispatched['main_chain_id'] = $mainChainId;
        }

        if ($fanOutBatchId !== null) {
            $dispatched['fan_out_batch_id'] = $fanOutBatchId;
        }

        if ($mainChainDispatched) {
            $dispatched['main_chain_dispatched_at'] = now()->toISOString();
        }

        $processingLog->writeProcessingMetadata(static function (array $metadata) use ($dispatched): array {
            $queue = $metadata['historic_import']['queue'] ?? [];
            $metadata['historic_import']['queue'] = [...(is_array($queue) ? $queue : []), ...$dispatched];

            return $metadata;
        });
    }
}
