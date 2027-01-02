<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Contracts\ServiceStructureInterface;
use App\Data\ChurchServiceTranscript;
use App\Data\ServiceStructure;
use App\Enums\ChurchServiceItemSource;
use App\Enums\ProcessingStep;
use App\Enums\ServiceSectionType;
use App\Exceptions\UnplacedContentHoldException;
use App\Mail\ManualReviewRequired;
use App\Models\ChurchService;
use App\Models\MediaProcessingLog;
use App\Models\ServiceSection;
use App\Services\ChurchService\ChurchServiceReviewSynchronizer;
use App\Services\ChurchService\ContentHoldRechecker;
use App\Services\ChurchService\ServiceSectionSyncService;
use App\Services\ChurchService\Structure\CutAwareEnsembleComposer;
use App\Services\ChurchService\Structure\EnsembleComposition;
use App\Services\ChurchService\Structure\EnsembleReviewGate;
use App\Services\ChurchService\Structure\ServiceStructureDrawExecutor;
use App\Services\ChurchService\Structure\ServiceStructureEnsembleInput;
use App\Services\ChurchService\Structure\ServiceStructureEnsembleReplay;
use App\Services\ChurchService\Structure\ServiceStructureEnsembleRunner;
use App\Services\ChurchService\Structure\ServiceStructureValidator;
use App\Services\ChurchService\Structure\SilenceSnapService;
use App\Services\ChurchService\Structure\SoundStage;
use App\Services\ChurchService\Structure\SplitSermonParts;
use App\Services\ChurchService\Structure\ValidationResult;
use App\Services\HistoricMedia\HistoricProcessingThroughput;
use App\Services\HistoricMedia\HistoricStagingContextRegistry;
use App\Services\Media\Audio\TranscriptRepetitionRepair;
use App\Services\Media\Audio\UntranscribedSpeechRecovery;
use App\Services\Processing\MediaProcessingIdentityResolver;
use App\Services\Processing\ProcessingNotificationRouter;
use App\Services\Sermon\SermonCandidateConfidenceService;
use App\Support\ChurchServiceProcessingTimeline;
use App\Support\SermonAutoExtractionPolicy;
use App\Support\ServiceSectionConfidence;
use App\Support\StringKeyedArray;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Collects four independent detector readings of one banked snapshot, then
 * composes typed, timed sections deterministically. A hard validation failure
 * routes the run to the existing manual segment-confirmation flow.
 *
 * A reconcile re-run (dispatched by ReconcileServiceSections when OoS items
 * arrive after the run completed) re-detects against the stored transcript
 * artifact with the new items, but never re-opens the completed run: run
 * status is left untouched, and a hard validation failure keeps the existing
 * sections authoritative instead of routing to manual review.
 *
 * A recompose request ({@see self::RECOMPOSE_KEY}) makes no draw: the run's latest banked
 * draws are composed again under the current rules and every answer on the run, and the
 * result goes through the same validation, sync and review as a fresh ensemble. What the
 * operator reviewed is then what is cut, and adopting a rule costs no new draws or questions.
 */
class DetectServiceStructure extends ProcessingJob implements ShouldQueue
{
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    /**
     * Where a request to recompose the latest banked draws waits for this job, naming the attempt.
     * It is a durable instruction rather than a job argument so a retry recomposes again instead of
     * paying for new draws, and it is withdrawn once the job settles either way.
     */
    public const RECOMPOSE_KEY = 'service_structure_recompose';

    public int $tries = 3;

    public int $timeout = 900;

    public function __construct(
        private MediaProcessingLog $processingLog,
        public readonly bool $reconcile = false,
    ) {}

    /**
     * Seconds to wait before each retry.
     *
     * This stage bills a provider. Without a backoff the queue retries at once,
     * so a rate limit or a 5xx burns all three attempts in seconds — and pays
     * for each one that reached the model before failing. The delays match
     * {@see ProcessTranscriptWithAI::backoff()}, the pipeline's other
     * paid stage.
     *
     * @return array<int, int>
     */
    public function backoff(): array
    {
        return [120, 300, 600];
    }

    /**
     * @return array<int, object>
     */
    public function middleware(): array
    {
        return [
            (new WithoutOverlapping('detect-service-structure-'.$this->processingLog->id))
                ->releaseAfter(30)
                ->expireAfter($this->timeout + 120),
        ];
    }

    public function handle(
        ServiceStructureInterface $detector,
        SilenceSnapService $snapService,
        ServiceStructureValidator $validator,
        ServiceSectionSyncService $syncService,
        SermonCandidateConfidenceService $sermonConfidenceService,
        UntranscribedSpeechRecovery $untranscribedSpeechRecovery,
        TranscriptRepetitionRepair $transcriptRepetitionRepair,
        EnsembleReviewGate $ensembleReviewGate,
        ContentHoldRechecker $contentHoldRechecker,
        ProcessingNotificationRouter $processingNotificationRouter,
        SoundStage $soundStage,
        HistoricStagingContextRegistry $historicStagingContextRegistry,
        ServiceStructureEnsembleInput $serviceStructureEnsembleInput,
        CutAwareEnsembleComposer $cutAwareEnsembleComposer,
        ServiceStructureEnsembleReplay $serviceStructureEnsembleReplay,
        SplitSermonParts $splitSermonParts,
        ChurchServiceReviewSynchronizer $churchServiceReviewSynchronizer,
        HistoricProcessingThroughput $historicProcessingThroughput,
        MediaProcessingIdentityResolver $mediaProcessingIdentityResolver,
    ): void {
        if ($this->refreshAndCheckCancellation($this->processingLog, $this->job ?? null, $this->attempts())) {
            return;
        }

        if (! $this->processingLog->usesSegmentationPipeline()) {
            $this->logStepSkipped(
                ChurchServiceProcessingTimeline::DETECT_SERVICE_STRUCTURE,
                'Structure detection only runs for segmentation pipelines'
            );

            return;
        }

        // A reconcile re-run happens after the run completed; re-marking it as
        // processing would strand it (nothing downstream completes it again).
        if (! $this->reconcile) {
            $this->markProcessingRunAsProcessing($this->processingLog, ProcessingStep::DetectServiceStructure->value);
        }

        $this->logStepStart(ChurchServiceProcessingTimeline::DETECT_SERVICE_STRUCTURE);

        // A draw reads the transcript, so speech it has no line for is decoded first, then any
        // looping stretch, whatever wrote it, so no draw reads a loop as words. A recompose draws
        // nothing, and its banked draws must keep the text they were drawn on.
        if ($this->reconcile || $this->recomposeRequest() === null) {
            $untranscribedSpeechRecovery->recover($this->processingLog);
            $this->processingLog->refresh();
            $transcriptRepetitionRepair->repair($this->processingLog);
            $this->processingLog->refresh();
        }

        $this->detectAndSync(
            $detector,
            $snapService,
            $validator,
            $syncService,
            $sermonConfidenceService,
            $ensembleReviewGate,
            $contentHoldRechecker,
            $processingNotificationRouter,
            $soundStage,
            $historicStagingContextRegistry,
            $serviceStructureEnsembleInput,
            $cutAwareEnsembleComposer,
            $serviceStructureEnsembleReplay,
            $splitSermonParts,
            $churchServiceReviewSynchronizer,
            $historicProcessingThroughput,
            $mediaProcessingIdentityResolver,
        );
        $this->withdrawRecomposeRequest();
    }

    protected function onJobFailure(\Throwable $exception): void
    {
        // A request left behind would turn the run's next fresh detection into a recompose.
        $this->withdrawRecomposeRequest();
        $this->initializeStepLogging($this->processingLog->processing_id);
        $this->logStepFailed(
            ChurchServiceProcessingTimeline::DETECT_SERVICE_STRUCTURE,
            $exception->getMessage()
        );
    }

    /**
     * The gate decides — sync on pass, manual review on hard failure.
     */
    private function detectAndSync(
        ServiceStructureInterface $detector,
        SilenceSnapService $snapService,
        ServiceStructureValidator $validator,
        ServiceSectionSyncService $syncService,
        SermonCandidateConfidenceService $sermonConfidenceService,
        EnsembleReviewGate $gate,
        ContentHoldRechecker $contentHoldRechecker,
        ProcessingNotificationRouter $processingNotificationRouter,
        SoundStage $soundStage,
        HistoricStagingContextRegistry $historicStagingContextRegistry,
        ServiceStructureEnsembleInput $serviceStructureEnsembleInput,
        CutAwareEnsembleComposer $cutAwareEnsembleComposer,
        ServiceStructureEnsembleReplay $serviceStructureEnsembleReplay,
        SplitSermonParts $splitSermonParts,
        ChurchServiceReviewSynchronizer $churchServiceReviewSynchronizer,
        HistoricProcessingThroughput $historicProcessingThroughput,
        MediaProcessingIdentityResolver $mediaProcessingIdentityResolver,
    ): void {
        $sectionRevision = $this->sectionRevision();
        [$result, $transcript, $ensemble, $input] = $this->detectWithEnsemble(
            $detector,
            $snapService,
            $validator,
            $soundStage,
            $historicStagingContextRegistry,
            $serviceStructureEnsembleInput,
            $cutAwareEnsembleComposer,
            $serviceStructureEnsembleReplay,
            $splitSermonParts,
            $gate,
            $mediaProcessingIdentityResolver,
        );

        if ((! $result->passed() || $ensemble->requiresReview()) && $this->reconcile) {
            // The run completed with validated sections; a failed re-detection
            // must not un-complete it. Keep the existing sections authoritative
            // and record the rejected proposal for diagnosis.
            $this->persistFailedProposal($result, $transcript);

            $reasonMessage = 'Reconcile ensemble needs review; existing sections retained: '.$result->failureSummary();
            $this->logStepSkipped(ChurchServiceProcessingTimeline::DETECT_SERVICE_STRUCTURE, $reasonMessage);

            Log::warning('Service structure reconcile re-detection failed validation; existing sections retained', [
                'processing_id' => $this->processingLog->processing_id,
                'failure_codes' => $result->failureCodes(),
            ]);

            return;
        }

        if (! $result->passed()) {
            $reasonMessage = 'Detected service structure failed validation: '.$result->failureSummary();
            $evaluation = $sermonConfidenceService->evaluateForProcessingLog($this->processingLog);

            $this->persistFailedProposal($result, $transcript);

            $this->markProcessingRunForManualReview(
                $this->processingLog,
                'llm_structure_validation_failed',
                $reasonMessage,
                $evaluation['speech_segments']
            );

            $this->notifyManualReviewRequired($reasonMessage, $evaluation['speech_segments'], $processingNotificationRouter);

            // Stop the remaining chained jobs; the operator resumes via the
            // existing segment-confirmation flow (post-review chain).
            $this->chained = [];

            $this->logStepFailed(ChurchServiceProcessingTimeline::DETECT_SERVICE_STRUCTURE, $reasonMessage);

            Log::warning('Service structure detection routed to manual review', [
                'processing_id' => $this->processingLog->processing_id,
                'failure_codes' => $result->failureCodes(),
            ]);

            return;
        }

        $classified = $result->structure->toClassifiedSections($this->processingLog, $transcript);
        $projection = $gate->projectionProvenance($this->processingLog->processing_metadata?->toArray() ?? []);

        try {
            // The draws take minutes. Whatever changed meanwhile — a cancellation, an operator's
            // section edit, a new input — is checked under the run's row lock in the same
            // transaction as the write, so nothing can land between the check and the sync.
            $refusal = DB::transaction(function () use ($input, $sectionRevision, $syncService, $classified, $gate, $projection, $result): ?string {
                $locked = MediaProcessingLog::query()->lockForUpdate()->findOrFail($this->processingLog->id);

                if ($locked->isCancelled()) {
                    return 'cancelled';
                }

                if ($this->sectionRevision() !== $sectionRevision) {
                    return 'sections_changed';
                }

                if ($projection === null || $gate->projectionProvenance($locked->processing_metadata?->toArray() ?? []) !== $projection) {
                    throw new \RuntimeException('Ensemble composition or rulings changed before section projection; recompose again.');
                }

                $this->assertEnsembleInputCurrent($input, $gate);
                $syncService->sync($this->processingLog, $classified);
                $locked->writeProcessingMetadata(static function (array $metadata) use ($projection, $result): array {
                    $metadata['service_structure'] = $result->structure->toArray();
                    $metadata['service_structure_projection'] = $projection;

                    return $metadata;
                });

                return null;
            });
        } catch (UnplacedContentHoldException $exception) {
            $this->refuseUnplacedContentHold($exception, $result, $classified, $processingNotificationRouter);

            return;
        }

        if ($refusal === 'cancelled') {
            $this->chained = [];
            $this->logStepSkipped(ChurchServiceProcessingTimeline::DETECT_SERVICE_STRUCTURE, 'Run was cancelled while the structure draws were running; nothing written.');

            return;
        }

        if ($refusal === 'sections_changed') {
            $this->refuseConcurrentSectionChange($result, $transcript, $sermonConfidenceService, $processingNotificationRouter);

            return;
        }

        $this->processingLog->refresh();

        // Holds have just followed their content; a check that exists in code now
        // re-tests the content against the transcript this detection read.
        $contentHoldRechecker->recheck($this->processingLog);

        // Questions remain on their affected sections. Extraction gates each output separately.
        if ($this->reconcile) {
            $this->openServiceReviewFromSyncedSections($churchServiceReviewSynchronizer, $mediaProcessingIdentityResolver);
            $this->matchSongsAgain($historicProcessingThroughput);
        }

        $this->writeBackSermonBounds($classified);

        $this->logStepComplete(
            ChurchServiceProcessingTimeline::DETECT_SERVICE_STRUCTURE,
            sprintf('Persisted %d LLM-detected section(s)', count($classified))
        );
    }

    /**
     * @return array{0: ValidationResult, 1: ChurchServiceTranscript, 2: EnsembleComposition, 3: array<string, mixed>}
     */
    private function detectWithEnsemble(
        ServiceStructureInterface $detector,
        SilenceSnapService $snapService,
        ServiceStructureValidator $validator,
        SoundStage $soundStage,
        HistoricStagingContextRegistry $historicStagingContextRegistry,
        ServiceStructureEnsembleInput $serviceStructureEnsembleInput,
        CutAwareEnsembleComposer $cutAwareEnsembleComposer,
        ServiceStructureEnsembleReplay $serviceStructureEnsembleReplay,
        SplitSermonParts $splitSermonParts,
        EnsembleReviewGate $ensembleReviewGate,
        MediaProcessingIdentityResolver $mediaProcessingIdentityResolver,
    ): array {
        $runner = new ServiceStructureEnsembleRunner(
            new ServiceStructureDrawExecutor($detector, $snapService, $soundStage, $validator),
            $historicStagingContextRegistry,
        );
        $recompose = $this->reconcile ? null : $this->recomposeRequest();

        if ($recompose !== null) {
            return $this->recomposeBankedAttempt($recompose, $runner, $validator, $ensembleReviewGate, $serviceStructureEnsembleReplay);
        }

        [
            'input' => $input,
            'transcript' => $transcript,
            'context' => $context,
        ] = $serviceStructureEnsembleInput->build($this->processingLog, $this->resolveChurchService($mediaProcessingIdentityResolver));

        $run = $runner->run($this->processingLog, $input);
        $this->assertEnsembleInputCurrent($input, $ensembleReviewGate);
        $composition = $cutAwareEnsembleComposer->compose($run['draws'], $transcript, $this->processingLog, gatherEvidence: true);
        $replayed = null;
        $answers = $this->ensembleRulings();

        if ($answers !== []) {
            $replayed = $serviceStructureEnsembleReplay->replay($run['evidence'], $answers, $this->processingLog, gatherEvidence: true);
            $composition = $this->replayedComposition($replayed, $composition->refused, $composition->validVotes);
        }

        $result = $composition->refused
            ? new ValidationResult(
                $composition->structure,
                [['code' => 'insufficient_ensemble_votes', 'message' => 'Fewer than two validated ensemble draws.']],
            )
            : $validator->validate($splitSermonParts->join($composition->structure), $context);

        $runner->recordComposition($this->processingLog, $this->attemptId($run['evidence']['attempt_id'] ?? null), [
            'structure' => $composition->structure->toArray(),
            'validation_passed' => $result->passed(),
            'failure_codes' => $result->failureCodes(),
            'degraded' => $composition->degraded,
            'degraded_reviewed' => $composition->degradedReviewed,
            'disputes' => $composition->disputes,
            'majority_decisions' => $composition->majorityDecisions,
            'provenance' => $composition->provenance,
            'applied_rulings' => $replayed['applied_rulings'] ?? [],
            'stale_rulings' => $replayed['stale_rulings'] ?? [],
            'conflicting_rulings' => $replayed['conflicting_rulings'] ?? [],
        ]);
        $this->processingLog->refresh();

        return [$result, $transcript, $composition, $input];
    }

    /**
     * Compose the run's latest banked draws again, with no provider call, under the current rules
     * and every answer on the run. Refuses rather than draws when the request names an attempt
     * that is no longer the latest or the banked input no longer matches the run: the answers
     * were given on those draws and that input.
     *
     * @param  array{attempt_id: string}  $request
     * @return array{0: ValidationResult, 1: ChurchServiceTranscript, 2: EnsembleComposition, 3: array<string, mixed>}
     */
    private function recomposeBankedAttempt(
        array $request,
        ServiceStructureEnsembleRunner $runner,
        ServiceStructureValidator $validator,
        EnsembleReviewGate $ensembleReviewGate,
        ServiceStructureEnsembleReplay $replay,
    ): array {
        $this->processingLog->refresh();
        $bank = $this->processingLog->processing_metadata?->raw['service_structure_ensemble'] ?? null;
        $evidence = is_array($bank) && $bank !== [] ? end($bank) : null;

        if (! is_array($evidence) || ($evidence['attempt_id'] ?? null) !== $request['attempt_id']) {
            throw new \RuntimeException('The ensemble attempt asked to be recomposed is no longer this run\'s latest; re-detect the run instead.');
        }

        if (! $ensembleReviewGate->inputIsCurrent($this->processingLog, $evidence)) {
            throw new \RuntimeException('The banked ensemble input no longer matches this run; re-detect the run instead.');
        }

        $input = $replay->snapshot($evidence);
        $context = $input['validation_context'] ?? null;

        if (! is_array($context)) {
            throw new \RuntimeException('The banked ensemble input has no validation context.');
        }

        $replayed = $replay->replay($evidence, $this->ensembleRulings(), $this->processingLog, gatherEvidence: true);
        $composition = $this->replayedComposition($replayed, $replayed['refused'] ?? null, $replayed['valid_votes'] ?? null);
        $result = $composition->refused
            ? new ValidationResult(
                $composition->structure,
                [['code' => 'insufficient_ensemble_votes', 'message' => 'Fewer than two validated ensemble draws.']],
            )
            : $validator->validate($composition->structure, ServiceStructureDrawExecutor::contextFromSnapshot(StringKeyedArray::from($context)));

        $runner->recordComposition($this->processingLog, $request['attempt_id'], [
            'structure' => $composition->structure->toArray(),
            'validation_passed' => $result->passed(),
            'failure_codes' => $result->failureCodes(),
            'degraded' => $composition->degraded,
            'degraded_reviewed' => $composition->degradedReviewed,
            'disputes' => $composition->disputes,
            'majority_decisions' => $composition->majorityDecisions,
            'provenance' => $composition->provenance,
            'applied_rulings' => $replayed['applied_rulings'] ?? [],
            'stale_rulings' => $replayed['stale_rulings'] ?? [],
            'conflicting_rulings' => $replayed['conflicting_rulings'] ?? [],
            'recomposed_at' => now()->toIso8601String(),
        ]);
        $this->processingLog->refresh();

        Log::info('Recomposed banked service structure draws without a provider call', [
            'processing_id' => $this->processingLog->processing_id,
            'attempt_id' => $request['attempt_id'],
            'open_questions' => count($composition->disputes),
        ]);

        return [$result, ChurchServiceTranscript::fromArray($input['transcript'] ?? null), $composition, $input];
    }

    /** @return array{attempt_id: string}|null */
    private function recomposeRequest(): ?array
    {
        $request = $this->processingLog->fresh()?->processing_metadata?->raw[self::RECOMPOSE_KEY] ?? null;

        if ($request === null) {
            return null;
        }

        if (! is_array($request) || ! is_string($request['attempt_id'] ?? null) || $request['attempt_id'] === '') {
            throw new \RuntimeException('Service structure recompose request is malformed.');
        }

        return ['attempt_id' => $request['attempt_id']];
    }

    private function withdrawRecomposeRequest(): void
    {
        if (($this->processingLog->fresh()?->processing_metadata?->raw[self::RECOMPOSE_KEY] ?? null) === null) {
            return;
        }

        $this->processingLog->writeProcessingMetadata(static function (array $metadata): array {
            unset($metadata[self::RECOMPOSE_KEY]);

            return $metadata;
        });
        $this->processingLog->refresh();
    }

    private function attemptId(mixed $attemptId): string
    {
        if (! is_string($attemptId)) {
            throw new \RuntimeException('Service structure ensemble attempt has no identifier.');
        }

        return $attemptId;
    }

    /** @param  array<string, mixed>  $replayed */
    private function replayedComposition(array $replayed, mixed $refused, mixed $validVotes): EnsembleComposition
    {
        $structure = $replayed['structure'] ?? null;
        $degraded = $replayed['degraded'] ?? null;
        $degradedReviewed = $replayed['degraded_reviewed'] ?? null;

        if (! is_array($structure) || ! is_bool($degraded) || ! is_bool($degradedReviewed)
            || ! is_bool($refused) || ! is_int($validVotes)) {
            throw new \RuntimeException('Service structure ensemble replay is malformed.');
        }

        return new EnsembleComposition(
            ServiceStructure::fromArray(StringKeyedArray::from($structure)),
            $this->replayedRows($replayed['disputes'] ?? null),
            $this->replayedRows($replayed['provenance'] ?? null),
            $degraded,
            $refused,
            $validVotes,
            $degradedReviewed,
            $this->replayedRows($replayed['majority_decisions'] ?? null),
        );
    }

    /** @return list<array<string, mixed>> */
    private function replayedRows(mixed $rows): array
    {
        if (! is_array($rows)) {
            throw new \RuntimeException('Service structure ensemble replay is malformed.');
        }

        return array_values(array_map(static function (mixed $row): array {
            if (! is_array($row)) {
                throw new \RuntimeException('Service structure ensemble replay is malformed.');
            }

            return StringKeyedArray::from($row);
        }, $rows));
    }

    /** @return list<array<string, mixed>> */
    private function ensembleRulings(): array
    {
        $rulings = $this->processingLog->fresh()?->processing_metadata?->raw['service_structure_ensemble_rulings'] ?? [];

        if (! is_array($rulings) || ! array_is_list($rulings)) {
            throw new \RuntimeException('Service structure ensemble ruling history is malformed.');
        }

        $answers = [];

        foreach ($rulings as $ruling) {
            if (! is_array($ruling)) {
                throw new \RuntimeException('Service structure ensemble ruling history is malformed.');
            }

            $answers[] = StringKeyedArray::from($ruling);
        }

        return $answers;
    }

    /**
     * A fingerprint of every stored section row for this run, taken before the draws and
     * compared before writing, so an operator's edit made while the draws ran is not overwritten.
     */
    private function sectionRevision(): string
    {
        $rows = ServiceSection::query()
            ->where('media_processing_log_id', $this->processingLog->id)
            ->orderBy('id')
            ->toBase()
            ->get();

        return hash('sha256', json_encode($rows, JSON_THROW_ON_ERROR));
    }

    private function refuseConcurrentSectionChange(
        ValidationResult $result,
        ChurchServiceTranscript $transcript,
        SermonCandidateConfidenceService $sermonConfidenceService,
        ProcessingNotificationRouter $processingNotificationRouter,
    ): void {
        $reasonMessage = 'Service sections changed while the structure draws were running; the operator\'s changes were kept and the ensemble proposal banked for review.';
        $evaluation = $sermonConfidenceService->evaluateForProcessingLog($this->processingLog);

        $this->persistFailedProposal($result, $transcript);
        $this->markProcessingRunForManualReview(
            $this->processingLog,
            'service_structure_sections_changed',
            $reasonMessage,
            $evaluation['speech_segments'],
        );
        $this->notifyManualReviewRequired($reasonMessage, $evaluation['speech_segments'], $processingNotificationRouter);
        $this->chained = [];
        $this->logStepFailed(ChurchServiceProcessingTimeline::DETECT_SERVICE_STRUCTURE, $reasonMessage);
    }

    /** @param  array<string, mixed>  $input */
    private function assertEnsembleInputCurrent(array $input, EnsembleReviewGate $ensembleReviewGate): void
    {
        $this->processingLog->refresh();
        if (! $ensembleReviewGate->snapshotIsCurrent($this->processingLog, $input)) {
            throw new \RuntimeException('Service structure ensemble input changed while draws were running.');
        }
    }

    /**
     * The sync clears every song match an operator has not reviewed, and a reconcile re-run skips the
     * chain that matches songs again, so its song steps follow here in the chain's order (2026-12-15:
     * 30 of the 48 runs re-detected on 12-11 lost every song match, so their songs could not be re-cut
     * and their song items left the public service pages).
     */
    private function matchSongsAgain(HistoricProcessingThroughput $throughput): void
    {
        $jobs = array_map(static function (MatchSongsFromTranscript|MergeSongContinuations|ExtendSongsOverOwnLyrics|MarkPlayedRecordings $job) use ($throughput): object {
            $queue = $throughput->historicQueueFor($job::class);
            if ($queue !== null) {
                $job->onQueue($queue);
            }

            return $job;
        }, [
            new MatchSongsFromTranscript($this->processingLog, reconcile: true),
            new MergeSongContinuations($this->processingLog),
            new ExtendSongsOverOwnLyrics($this->processingLog),
            new MarkPlayedRecordings($this->processingLog),
        ]);

        Bus::chain($jobs)->dispatch();
    }

    /**
     * ProjectLivestreamServiceStructure does not run on a reconcile re-run, so
     * roll section review state up to the linked service here (additive only —
     * a clean re-detection never closes an open review).
     */
    private function openServiceReviewFromSyncedSections(
        ChurchServiceReviewSynchronizer $churchServiceReviewSynchronizer,
        MediaProcessingIdentityResolver $mediaProcessingIdentityResolver,
    ): void {
        $churchService = $this->resolveChurchService($mediaProcessingIdentityResolver);

        if (! $churchService instanceof ChurchService) {
            return;
        }

        $sections = ServiceSection::query()
            ->where('media_processing_log_id', $this->processingLog->id)
            ->get();

        $churchServiceReviewSynchronizer->openReviewFromSections($churchService, $sections);
    }

    /**
     * Align the run-level sermon fields with the accepted sermon section.
     *
     * sermon_start_time/sermon_end_time are written early by AnalyzeSegments
     * from the longest RMS speech segment — a coarse guess that downstream
     * consumers (SubmitToProcessing, SermonMetadataIntegrationService) and
     * SermonExtractionPlanResolver's baseline fallback read regardless of the
     * validated structure. Once a structure passes the gate, its sermon bounds
     * are authoritative, so the fallback carries them instead of the RMS guess.
     *
     * When the passing structure has no auto-extractable sermon section (none
     * present, or one below the high-confidence threshold), this method returns
     * without touching the fields: the RMS baseline stays in place so
     * SermonExtractionPlanResolver still resolves a plan and ExtractSermon's
     * confidence guard can route the run to manual review rather than throwing.
     *
     * @param  array<int, array<string, mixed>>  $classified
     */
    private function writeBackSermonBounds(array $classified): void
    {
        // A manually confirmed segment outranks every detector; never move it.
        if ($this->processingLog->manuallyConfirmedSegmentId() !== null) {
            return;
        }

        $sermon = collect($classified)->firstWhere('section_type', ServiceSectionType::Sermon->value);

        if ($sermon === null) {
            return;
        }

        // Only promote bounds the resolver would actually auto-extract from.
        // SermonExtractionPlanResolver::findPreferredSection() excludes sections
        // whose review state disqualifies them (per SermonAutoExtractionPolicy)
        // or that sit below the high-confidence threshold, so such a sermon
        // falls through to the baseline path for manual review. Writing its
        // bounds into the baseline anyway would let that fallback auto-extract
        // the very section the resolver rejected.
        if (! $this->sermonSectionEligibleForAutoExtraction($sermon)) {
            return;
        }

        $bounds = [
            'source' => 'llm_structure',
            'written_at' => now()->toIso8601String(),
            'previous_start' => $this->processingLog->sermon_start_time,
            'previous_end' => $this->processingLog->sermon_end_time,
        ];

        $this->processingLog->writeProcessingMetadata(
            static fn (array $metadata): array => [...$metadata, 'sermon_bounds' => $bounds],
            ['sermon_start_time' => $sermon['start_time'], 'sermon_end_time' => $sermon['end_time']],
        );
    }

    /**
     * Whether the classified sermon section would be eligible for automatic
     * extraction, mirroring SermonExtractionPlanResolver::findPreferredSection():
     * a review state SermonAutoExtractionPolicy permits (ordering flags alone
     * do not disqualify), at or above the high-confidence threshold, and a
     * positive-duration span.
     *
     * @param  array<string, mixed>  $sermon
     */
    private function sermonSectionEligibleForAutoExtraction(array $sermon): bool
    {
        $metadata = is_array($sermon['metadata'] ?? null) ? $sermon['metadata'] : [];
        $reviewFlags = is_array($metadata['review_flags'] ?? null)
            ? array_values(array_filter($metadata['review_flags'], 'is_string'))
            : [];

        if (! SermonAutoExtractionPolicy::reviewStatePermitsAutoExtraction(
            (bool) ($sermon['needs_manual_review'] ?? true),
            $reviewFlags,
        )) {
            return false;
        }

        if ($this->number($sermon['confidence'] ?? null) < ServiceSectionConfidence::HIGH_THRESHOLD) {
            return false;
        }

        return $this->number($sermon['end_time'] ?? null) > $this->number($sermon['start_time'] ?? null);
    }

    private function number(mixed $value): float
    {
        return is_numeric($value) ? (float) $value : 0.0;
    }

    /**
     * Queue the same admin alert the heuristic manual-review path sends, so a
     * primary-mode gate failure never sits awaiting an operator unnoticed.
     *
     * @param  array<int, array{segment_id: int, start_time: float, end_time: float, duration: float}>  $speechSegments
     */
    private function notifyManualReviewRequired(
        string $reason,
        array $speechSegments,
        ProcessingNotificationRouter $processingNotificationRouter,
    ): void {
        if ($processingNotificationRouter->suppressIfHistoric(
            $this->processingLog,
            'manual_review_structure',
            'warning',
            ['reason' => $reason, 'speech_segments' => $speechSegments],
        )) {
            return;
        }

        try {
            Mail::to(config('media-processing.email.admin_email'))
                ->queue(new ManualReviewRequired($this->processingLog->processing_id, $reason, $speechSegments));
        } catch (\Exception $exception) {
            Log::warning('Failed to queue manual review required email, continuing', [
                'processing_id' => $this->processingLog->processing_id,
                'reason' => $reason,
                'email_error' => $exception->getMessage(),
            ]);
        }
    }

    private function resolveChurchService(MediaProcessingIdentityResolver $mediaProcessingIdentityResolver): ?ChurchService
    {
        if ($this->processingLog->church_service_id !== null) {
            return $this->processingLog->churchService()->first();
        }

        $identity = $mediaProcessingIdentityResolver->resolve($this->processingLog);

        if ($identity === null) {
            return null;
        }

        // Made here, before the ensemble snapshots its evidence, for every run: a row that projection
        // introduced afterwards changed the snapshot's `church_service_id` under it, which made the
        // banked evidence stale from birth and the operator's answer refused (review finding 14). It was
        // once only the archive dispatcher that made it, so a weekly upload with no email beforehand met it.
        $churchService = ChurchService::query()->firstOrCreate(
            ['date' => $identity['date'], 'service' => $identity['service']->value],
            ['source' => ChurchServiceItemSource::Livestream->value, 'needs_review' => false],
        );

        $this->processingLog->forceFill([
            'church_service_id' => $churchService->id,
        ])->saveQuietly();

        return $churchService;
    }

    /**
     * A hard validation failure discards nothing: the (often largely correct)
     * proposal is kept in run metadata so the reviewer starts from the
     * detected structure and the run stays scoreable. Persistence problems
     * here must never block the manual-review routing itself.
     */
    /**
     * Stop, without retrying, when the hold guard refused the replacement.
     *
     * The refusal is deterministic: the sections were rejected because an
     * operator's content hold had nothing of its type to land on, and nothing
     * about that changes on a second attempt. Letting the exception escape put
     * the job back on the queue, so run 1314 paid for three detections in
     * thirteen minutes — and each retry was a fresh sample that could have
     * re-created the very span the hold was placed against, satisfying the
     * guard by regenerating the defect. The proposal is recorded first so the
     * refused replacement can be inspected, then the run parks for the operator,
     * who either releases the hold or re-holds it against the new content.
     *
     * @param  array<int, array<string, mixed>>  $classified
     */
    private function refuseUnplacedContentHold(
        UnplacedContentHoldException $exception,
        ValidationResult $result,
        array $classified,
        ProcessingNotificationRouter $processingNotificationRouter,
    ): void {
        $sectionIds = $exception->unplacedSectionIds();

        $this->persistRefusedProposal($exception, $result, $classified);

        if ($this->reconcile) {
            // A completed run keeps its sections: a reconcile re-detection that
            // cannot carry a hold must not re-open it.
            $reasonMessage = 'Reconcile re-detection refused: '.$exception->getMessage();
            $this->logStepSkipped(ChurchServiceProcessingTimeline::DETECT_SERVICE_STRUCTURE, $reasonMessage);

            Log::warning('Service structure reconcile re-detection left a content hold unplaced; existing sections retained', [
                'processing_id' => $this->processingLog->processing_id,
                'unplaced_section_ids' => $sectionIds,
            ]);

            return;
        }

        $this->markProcessingRunForManualReview(
            $this->processingLog,
            'unplaced_content_hold',
            $exception->getMessage()
        );
        $this->processingLog->refresh();

        $this->notifyManualReviewRequired($exception->getMessage(), [], $processingNotificationRouter);

        // No speech segments are offered and the chain stops: confirming a span
        // here would be the same guess the hold already rejected.
        $this->chained = [];

        $this->logStepFailed(ChurchServiceProcessingTimeline::DETECT_SERVICE_STRUCTURE, $exception->getMessage());

        Log::warning('Service structure detection refused: a content hold had no section to carry it', [
            'processing_id' => $this->processingLog->processing_id,
            'unplaced_section_ids' => $sectionIds,
        ]);
    }

    /**
     * Record the replacement the hold guard refused, so it can be inspected.
     *
     * It shares `service_structure_proposal` with a validation-rejected
     * proposal: both describe a revision that was never applied, and the key is
     * already classified as local review state by the portable-inventory
     * serializer, which fails closed on any proposal key nobody has listed.
     * `refused_reason` tells the two apart — this one passed validation.
     *
     * @param  array<int, array<string, mixed>>  $classified
     */
    private function persistRefusedProposal(
        UnplacedContentHoldException $exception,
        ValidationResult $result,
        array $classified,
    ): void {
        try {
            $this->putStructureMetadata('service_structure_proposal', $this->proposalPayload($result, $classified) + [
                'refused_reason' => 'unplaced_content_hold',
                'unplaced_content_hold_section_ids' => $exception->unplacedSectionIds(),
                'unplaced_content_holds' => $exception->unplacedContent,
            ]);
        } catch (\Throwable $throwable) {
            Log::warning('Failed to persist refused service structure proposal, continuing to manual review', [
                'processing_id' => $this->processingLog->processing_id,
                'error' => $throwable->getMessage(),
            ]);
        }
    }

    private function persistFailedProposal(ValidationResult $result, ChurchServiceTranscript $transcript): void
    {
        try {
            $classified = $result->structure->toClassifiedSections(
                $this->processingLog,
                $transcript,
                allowSegmentSynthesis: false,
            );

            $this->putStructureMetadata('service_structure_proposal', $this->proposalPayload($result, $classified));
        } catch (\Throwable $throwable) {
            Log::warning('Failed to persist rejected service structure proposal, continuing to manual review', [
                'processing_id' => $this->processingLog->processing_id,
                'error' => $throwable->getMessage(),
            ]);
        }
    }

    /**
     * @param  array<int, array<string, mixed>>  $classified
     * @return array<string, mixed>
     */
    private function proposalPayload(ValidationResult $result, array $classified): array
    {
        return [
            'generated_at' => now()->toIso8601String(),
            'model' => $result->structure->model,
            'summary' => $result->structure->summary,
            'notices' => $result->structure->notices,
            'chapter_markers' => $result->structure->chapterMarkers,
            'passed_validation' => $result->passed(),
            'hard_failures' => $result->hardFailures,
            'unmatched_oos_item_ids' => $result->unmatchedOosItemIds,
            'sections' => array_map(
                static function (array $section): array {
                    /** @var array<string, mixed> $metadata */
                    $metadata = $section['metadata'] ?? [];

                    return collect($section)->except('metadata')->all()
                        + ['metadata' => collect($metadata)->except('transcript')->all()];
                },
                $classified
            ),
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function putStructureMetadata(string $key, array $payload): void
    {
        $this->processingLog->writeProcessingMetadata(
            static fn (array $metadata): array => [...$metadata, $key => $payload],
        );
    }
}
