<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\ServiceSectionType;
use App\Models\ServiceSection;
use App\Services\Processing\MediaProcessingRunTransitionService;
use App\Services\Processing\ProcessingRunOrchestrator;

/**
 * The operator's acceptance of a re-cut held as much shorter than the published recording.
 *
 * Extraction parks such a run before submission ({@see FlagSermonRecutShortening}), so the
 * published file is still what visitors hear. Confirming the sermon section is the acceptance:
 * it is recorded on the run, bound to the incumbent's hash and the re-cut's spans and length, and the run
 * resumes. Its re-extraction then passes the check for that comparison only, and submission
 * switches the sermon to the staged cut. A different incumbent or a different cut is held again.
 */
class AcceptSermonRecutShortening
{
    public function __construct(
        private readonly MediaProcessingRunTransitionService $transitions,
        private readonly ProcessingRunOrchestrator $orchestrator,
    ) {}

    /**
     * Whether the section's confirmation accepted a held re-cut and resumed its run.
     *
     * @param  list<string>  $reviewFlags  the section's flags before the confirmation cleared them
     */
    public function execute(ServiceSection $section, array $reviewFlags, int $userId): bool
    {
        if ($section->section_type !== ServiceSectionType::Sermon || ! in_array(FlagSermonRecutShortening::FLAG, $reviewFlags, true)) {
            return false;
        }

        $run = $section->processingLog;

        if (! $run->requiresManualSermonReview()
            || ($run->manualReviewMetadata()['reason_code'] ?? null) !== FlagSermonRecutShortening::FLAG) {
            return false;
        }

        $assessment = data_get($run->processing_metadata?->toArray(), 'recut_shortening');

        if (! is_array($assessment) || ($assessment['held'] ?? false) !== true) {
            return false;
        }

        $run->writeProcessingMetadata(static function (array $metadata) use ($assessment, $userId): array {
            $metadata[FlagSermonRecutShortening::ACCEPTANCE_KEY] = [
                'incumbent_sermon_id' => $assessment['incumbent_sermon_id'] ?? null,
                'incumbent_sha256' => $assessment['incumbent_sha256'] ?? null,
                'old_duration_seconds' => $assessment['old_duration_seconds'] ?? null,
                'new_duration_seconds' => $assessment['new_duration_seconds'] ?? null,
                'new_spans_sha256' => $assessment['new_spans_sha256'] ?? null,
                'accepted_by_user_id' => $userId,
                'accepted_at' => now()->toIso8601String(),
            ];

            return $metadata;
        });

        if (! $this->transitions->confirmManualReview($run->refresh(), $userId)) {
            return false;
        }
        $this->orchestrator->resumeAfterManualReview($run);

        return true;
    }
}
