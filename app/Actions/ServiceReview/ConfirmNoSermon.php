<?php

declare(strict_types=1);

namespace App\Actions\ServiceReview;

use App\Data\ServiceSermonAbsence;
use App\Enums\ServiceSectionType;
use App\Models\ChurchService;
use App\Models\MediaProcessingLog;
use App\Services\Processing\MediaProcessingRunTransitionService;
use App\Services\Processing\ProcessingRunOrchestrator;
use InvalidArgumentException;

/**
 * The operator's answer to a sermon composition held because there is no sermon: a recording whose sermon is missing
 * (canary 516 and 518, 11-28) or was never given. The structure model can only propose absence, and where it did not,
 * the run stayed held with nothing to answer. Recorded as the detector's assertion is (D1), so extraction concludes the
 * run without a sermon, and as already confirmed, since the operator is saying it.
 */
class ConfirmNoSermon
{
    public function __construct(
        private readonly MediaProcessingRunTransitionService $transitions,
        private readonly ProcessingRunOrchestrator $orchestrator,
    ) {}

    /** A held composition with no sermon section: one with a sermon section is answered by choosing its parts. */
    public function offeredFor(MediaProcessingLog $run): bool
    {
        return $run->requiresManualSermonReview()
            && ($run->manualReviewMetadata()['reason_code'] ?? null) === 'sermon_composition_review'
            && ! $run->serviceSections()->where('section_type', ServiceSectionType::Sermon)->exists();
    }

    public function execute(MediaProcessingLog $run, string $explanation, int $userId): void
    {
        $explanation = trim($explanation);

        if ($explanation === '') {
            throw new InvalidArgumentException('Explain what happened instead of a sermon.');
        }
        if (! $this->offeredFor($run)) {
            throw new InvalidArgumentException('This run is not held for a missing sermon.');
        }

        $run->writeProcessingMetadata(static function (array $metadata) use ($explanation): array {
            $metadata['service_structure']['sermon_absence'] = (new ServiceSermonAbsence(null, $explanation))->toArray();

            return $metadata;
        });

        // The occasion label is confirmed only where none is proposed, so this never publishes one unseen.
        $service = $run->churchService;
        if ($service instanceof ChurchService && $service->occasion === null && $service->occasion_confirmed_at === null) {
            $service->forceFill(['occasion_confirmed_at' => now()])->saveQuietly();
        }

        if ($this->transitions->confirmManualReview($run->refresh(), $userId)) {
            $this->orchestrator->resumeAfterManualReview($run);
        }
    }
}
