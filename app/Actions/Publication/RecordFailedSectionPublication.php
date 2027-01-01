<?php

declare(strict_types=1);

namespace App\Actions\Publication;

use App\Data\ServiceSectionMetadata;
use App\Enums\ServiceSectionPublicationStatus;
use App\Jobs\AutoPublishServiceSection;
use App\Models\ServiceSection;
use App\Services\ChurchService\ServiceSectionPublicationTransitionService;
use App\Services\Processing\ProcessingRunFailureHandler;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Puts a song or talk that could not be published back to approval, where approving it again retries
 * it, and tells the operator.
 */
class RecordFailedSectionPublication
{
    public function __construct(
        private readonly ServiceSectionPublicationTransitionService $transitions,
        private readonly ProcessingRunFailureHandler $failures,
    ) {}

    public function execute(int $sectionId, \Throwable $exception): void
    {
        Log::error('A song or talk could not be published', [
            'service_section_id' => $sectionId,
            'error' => $exception->getMessage(),
        ]);

        $section = DB::transaction(function () use ($sectionId, $exception): ?ServiceSection {
            $section = ServiceSection::query()->with('processingLog')->lockForUpdate()->find($sectionId);

            // Published or refused meanwhile: there is nothing left to try again.
            if (! $section instanceof ServiceSection || $section->published_sermon_id !== null || ! $this->awaitApproval($section)) {
                return null;
            }

            $metadata = $section->metadata?->toArray() ?? [];
            $metadata['publication']['failure'] = ['message' => $exception->getMessage(), 'failed_at' => now()->toIso8601String()];
            $section->metadata = ServiceSectionMetadata::fromArray($metadata);
            $section->unpublished_expires_at ??= now()->addHours((int) config('media-processing.section_publishing.retain_unpublished_hours', 48));
            $section->save();

            return $section;
        });

        AutoPublishServiceSection::recordOutcome($sectionId, $exception);

        if ($section instanceof ServiceSection) {
            $this->failures->reportUnpublishedSection($section, $exception);
        }
    }

    private function awaitApproval(ServiceSection $section): bool
    {
        return match ($section->publication_status) {
            ServiceSectionPublicationStatus::PendingApproval => true,
            ServiceSectionPublicationStatus::Approved => $this->transitions->revokeApproval($section),
            ServiceSectionPublicationStatus::NotApplicable => $this->transitions->transition($section, ServiceSectionPublicationStatus::PendingApproval),
            default => false,
        };
    }
}
