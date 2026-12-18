<?php

declare(strict_types=1);

namespace App\Actions\ServiceReview;

use App\Models\MediaProcessingLog;
use App\Models\ServiceSection;
use App\Services\ChurchService\Structure\EnsembleReviewGate;
use App\Services\HistoricMedia\HistoricStagingContextRegistry;
use App\Services\Processing\MediaProcessingRunTransitionService;
use App\Services\Processing\ProcessingRunOrchestrator;
use App\Services\Sermon\SermonExtractionPlanResolver;
use Throwable;

/**
 * Carries on a run held for its ensemble questions once the operator's answers leave none open.
 *
 * Extraction parks a run as `service_structure_ensemble_review` while the banked structure still
 * disputes something the output depends on. Answering a question records the ruling and, where
 * nothing is cut yet, syncs the sections; before this action the run then stayed held (plan §4.8,
 * F3). It is released only when the sections carry the answers, nothing is cut, and the gate that
 * extraction itself applies, over the plan's own spans, finds nothing left to review.
 *
 * A run with cut media is never released here. Syncing its sections could delete clips, so its
 * answers reach it through `sermons:re-extract --apply-answers` (F4), which checks first.
 */
class ResumeAnsweredEnsembleReview
{
    public const REASON = 'service_structure_ensemble_review';

    public function __construct(
        private readonly SermonExtractionPlanResolver $resolver,
        private readonly EnsembleReviewGate $gate,
        private readonly MediaProcessingRunTransitionService $transitions,
        private readonly ProcessingRunOrchestrator $orchestrator,
        private readonly HistoricStagingContextRegistry $stagingContexts,
    ) {}

    /** Whether the answers released the run. */
    public function execute(MediaProcessingLog $run, int $userId): bool
    {
        $run = $run->refresh();

        if (! $run->requiresManualSermonReview()
            || ($run->manualReviewMetadata()['reason_code'] ?? null) !== self::REASON
            || $this->hasCutMedia($run)
            || $this->gate->projectionRefusal($run) !== null) {
            return false;
        }

        $context = $run->historicStagingContext();
        $stillNeedsReview = function () use ($run): bool {
            try {
                $plan = $this->resolver->resolve($run->refresh(), persist: false);

                return $this->gate->requiresReview($run->refresh(), $plan['segments']);
            } catch (Throwable) {
                return true;
            }
        };

        if (($context === null ? $stillNeedsReview() : $this->stagingContexts->within($context, $stillNeedsReview))) {
            return false;
        }

        if (! $this->transitions->confirmManualReview($run->refresh(), $userId)) {
            return false;
        }
        $this->orchestrator->resumeAfterManualReview($run);

        return true;
    }

    private function hasCutMedia(MediaProcessingLog $run): bool
    {
        return $run->sermon_id !== null
            || ServiceSection::query()
                ->where('media_processing_log_id', $run->id)
                ->where(static fn ($query) => $query
                    ->whereNotNull('extracted_video_path')
                    ->orWhereNotNull('extracted_audio_path')
                    ->orWhereNotNull('published_sermon_id'))
                ->exists();
    }
}
