<?php

declare(strict_types=1);

namespace App\Actions\ServiceReview;

use App\Models\MediaProcessingLog;
use App\Models\ServiceSection;
use App\Services\HistoricMedia\HistoricStagingContextRegistry;
use App\Services\Processing\MediaProcessingRunTransitionService;
use App\Services\Processing\ProcessingRunOrchestrator;
use App\Services\Sermon\SermonExtractionPlanResolver;
use App\Services\Sermon\SermonHoldBlockers;
use InvalidArgumentException;

/**
 * Carries on a run held for its sermon composition once the operator has answered it.
 *
 * Extraction parks a run as `sermon_composition_review` when the sermon's parts or the speech
 * around it need a person, and also when a settled composition's cut still fails a later check (a
 * flagged section it selects, an unresolved edge). Before this action an answer cleared the section
 * and left the run held, so it only took effect when a command re-ran extraction (plan §4.8, F3).
 * An answer now resumes the run when the plan, recomputed from current evidence, would cut;
 * extraction re-reads the answers and holds the run again if they no longer fit.
 */
class ResumeAnsweredSermonComposition
{
    public const REASON = 'sermon_composition_review';

    public function __construct(
        private readonly SermonExtractionPlanResolver $resolver,
        private readonly MediaProcessingRunTransitionService $transitions,
        private readonly ProcessingRunOrchestrator $orchestrator,
        private readonly HistoricStagingContextRegistry $stagingContexts,
    ) {}

    /**
     * Whether confirming the section resumed its run. Any section can be what the cut waits on (a
     * flagged reading, the sermon's own composition), so every confirmation rechecks the whole plan.
     */
    public function execute(ServiceSection $section, int $userId): bool
    {
        return $this->recheck($section->processingLog, $userId);
    }

    /**
     * Recompute the plan extraction would make for a run held as {@see self::REASON} and resume the
     * run once when it would cut; otherwise restate the hold with the checks that still fail. Called
     * after any answer the plan reads: a confirmed section, a sermon edge set by ear, an applied
     * edge answer. A run no longer held is left alone, so a repeated answer dispatches nothing twice.
     */
    public function recheck(MediaProcessingLog $run, int $userId): bool
    {
        if (! $run->requiresManualSermonReview()
            || ($run->manualReviewMetadata()['reason_code'] ?? null) !== self::REASON) {
            return false;
        }

        $context = $run->historicStagingContext();
        // The plan extraction would make, not the composition alone: a settled composition can still
        // fail a later check, and resuming it only parked it again on that check (slice 2, 2026-12-09).
        $resolve = fn (): array => $this->resolver->resolve($run->refresh(), persist: false);
        try {
            $plan = $context === null ? $resolve() : $this->stagingContexts->within($context, $resolve);
        } catch (InvalidArgumentException) {
            return false;
        }

        if (! self::extractionMayProceed($plan)) {
            ['message' => $message, 'blockers' => $blockers] = SermonHoldBlockers::fromPlan($plan['metadata'], count($plan['segments']));
            $this->transitions->restateManualReview($run->refresh(), $message, $blockers);

            return false;
        }

        // Of two answers that both saw the hold, only the one that releases it queues the extraction.
        if (! $this->transitions->confirmManualReview($run->refresh(), $userId)) {
            return false;
        }
        $this->orchestrator->resumeAfterManualReview($run);

        return true;
    }

    /**
     * Whether extraction, run now, would cut. Missing edge word timings are decoded by the extraction
     * itself when the structure needs no review, so they do not keep the run held here.
     *
     * @param  array{segments: list<array<string, float>>, metadata: array<string, mixed>}  $plan
     */
    private static function extractionMayProceed(array $plan): bool
    {
        $metadata = $plan['metadata'];

        if (($metadata['reason'] ?? null) === 'edge_word_timings_missing') {
            return ($metadata['structure_requires_review'] ?? true) === false;
        }

        return ($metadata['requires_review'] ?? true) === false && $plan['segments'] !== [];
    }
}
