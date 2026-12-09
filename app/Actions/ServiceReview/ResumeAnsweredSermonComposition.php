<?php

declare(strict_types=1);

namespace App\Actions\ServiceReview;

use App\Enums\ServiceSectionType;
use App\Models\ServiceSection;
use App\Services\HistoricMedia\HistoricStagingContextRegistry;
use App\Services\Processing\MediaProcessingRunTransitionService;
use App\Services\Processing\ProcessingRunOrchestrator;
use App\Services\Sermon\SermonExtractionPlanResolver;

/**
 * Carries on a run held for its sermon composition once the operator has answered it.
 *
 * Extraction parks a run as `sermon_composition_review` when the sermon's parts or the speech
 * around it need a person. The operator answers on the service page by saving the sermon's parts,
 * then confirms the sermon. Before this action the confirmation cleared the section and left the
 * run held, so the answer only took effect when a command re-ran extraction (plan §4.8, F3).
 * Confirming the sermon now resumes the run when its composition, recomputed from current evidence,
 * no longer needs review; extraction re-reads the answer and holds the run again if it no longer fits.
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

    /** Whether the confirmation resumed the sermon's run. */
    public function execute(ServiceSection $section, int $userId): bool
    {
        if ($section->section_type !== ServiceSectionType::Sermon) {
            return false;
        }

        $run = $section->processingLog;

        if (! $run->requiresManualSermonReview()
            || ($run->manualReviewMetadata()['reason_code'] ?? null) !== self::REASON) {
            return false;
        }

        $context = $run->historicStagingContext();
        $compose = fn (): array => $this->resolver->compose($run->refresh());
        $composition = $context === null ? $compose() : $this->stagingContexts->within($context, $compose);

        if (($composition['requires_review'] ?? true) !== false) {
            return false;
        }

        $this->transitions->confirmManualReview($run->refresh(), $userId);
        $this->orchestrator->resumeAfterManualReview($run->refresh());

        return true;
    }
}
