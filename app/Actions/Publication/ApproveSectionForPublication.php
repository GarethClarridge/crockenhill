<?php

declare(strict_types=1);

namespace App\Actions\Publication;

use App\Data\HistoricStagingContext;
use App\Data\ServiceSectionMetadata;
use App\Enums\ServiceSectionPublicationStatus;
use App\Jobs\AutoPublishServiceSection;
use App\Jobs\PublishApprovedServiceSection;
use App\Models\ServiceSection;
use App\Services\ChurchService\ExtractedSectionMediaChecker;
use App\Services\ChurchService\SectionPublication\SectionPublicationHandlerFactory;
use App\Services\ChurchService\SectionPublication\TalkCompleteness;
use App\Services\ChurchService\ServiceSectionPublicationTransitionService;
use App\Services\ChurchService\TalkReadingPairing;
use App\Services\HistoricMedia\HistoricStagingContextRegistry;
use App\Services\Preacher\TalkSpeakerService;
use App\Support\MediaAssetPath;
use App\Support\PublicationCandidate;

class ApproveSectionForPublication
{
    public function __construct(
        private readonly TalkSpeakerService $speakerService,
        private readonly ServiceSectionPublicationTransitionService $publicationTransitions,
        private readonly ExtractedSectionMediaChecker $mediaChecker,
        private readonly SectionPublicationHandlerFactory $handlerFactory,
    ) {}

    /**
     * Approve a section for publication: validates pre-conditions, transitions state,
     * writes audit metadata, and dispatches the publish job.
     *
     * Returns null on success, or an error message string on failure.
     *
     * A caller inside a run's chain publishes in that chain instead, so the run's later steps
     * wait for the publish ({@see AutoPublishServiceSection}); it passes `$queuePublish: false`.
     *
     * @param  array<string, mixed>|null  $auditMetadata
     */
    public function execute(ServiceSection $section, ?array $auditMetadata = null, bool $queuePublish = true): ?string
    {
        $error = $this->approvalBlocker($section);
        if ($error !== null) {
            return $error;
        }

        if (! $this->publicationTransitions->transition($section, ServiceSectionPublicationStatus::Approved)) {
            return 'This section cannot be approved in its current state.';
        }

        $metadata = $section->metadata?->toArray() ?? [];
        $publicationMetadata = is_array($metadata['publication'] ?? null) ? $metadata['publication'] : [];
        $publicationMetadata['approved_signature'] = $section->classificationSignature();
        $publicationMetadata['approved_at'] = now()->toIso8601String();
        unset($publicationMetadata['failure']);

        if ($auditMetadata !== null) {
            $batchApprovals = is_array($publicationMetadata['batch_approvals'] ?? null)
                ? $publicationMetadata['batch_approvals']
                : [];
            $batchApprovals[] = $auditMetadata;
            $publicationMetadata['batch_approvals'] = $batchApprovals;
        }

        $metadata['publication'] = $publicationMetadata;
        $section->metadata = ServiceSectionMetadata::fromArray($metadata);
        $section->extracted_at ??= now();
        $section->save();

        if (! $queuePublish) {
            return null;
        }

        // The job takes its staging context from the queue payload, and an approval is made where
        // none is active: a historic section's clip would land outside its run's batch (1363, 10-22).
        // A pending dispatch queues when it is destroyed, so it must not outlive the closure.
        $dispatch = static function () use ($section): null {
            PublishApprovedServiceSection::dispatch($section->id)
                ->onQueue((string) config('media-processing.queues.livestream', 'livestream-processing'));

            return null;
        };
        $stagingContext = $section->processingLog->historicStagingContext();
        $stagingContext instanceof HistoricStagingContext
            ? app(HistoricStagingContextRegistry::class)->within($stagingContext, $dispatch)
            : $dispatch();

        return null;
    }

    /**
     * Check whether a section has all pre-conditions met for approval.
     * Returns null if the section can be approved, or an error message if not.
     */
    public function approvalBlocker(ServiceSection $section): ?string
    {
        // Publishing would copy its files to the public disk outside the signed release. A sermon disk
        // that only holds media publishes nothing, so review on the processing machine is unaffected.
        if (MediaAssetPath::holdingDisk() === null && $section->processingLog->isImportedFromHistoricBundle()) {
            return 'This recording was imported from the archive. It goes out in a release, so it cannot be approved here.';
        }

        if (! $this->mediaChecker->hasExtractedMedia($section)) {
            return 'Section media is missing. Reclassify and prepare candidates again.';
        }

        if (($invalid = $this->candidateBlocker($section)) !== null) {
            return $invalid;
        }

        if (! $this->speakerService->hasResolvedSpeaker($section)) {
            return 'Choose a speaker for this short talk before approving publication.';
        }

        if (! $section->hasResolvedTalkType()) {
            return 'Choose the talk type before approving publication.';
        }

        if (($reading = app(TalkReadingPairing::class)->heldReading($section)) !== null) {
            return "The reading cut with this talk (section {$reading->id}) is held for content review.";
        }

        return TalkCompleteness::blocker($section);
    }

    /**
     * Why the files on the section are not a candidate that may be approved, with the repair named.
     * Present media does not settle it: a failed re-cut keeps the earlier files.
     */
    private function candidateBlocker(ServiceSection $section): ?string
    {
        $handler = $this->handlerFactory->forSection($section);
        if ($handler === null || PublicationCandidate::invalidReason($section, $handler->audioProfile()) === null) {
            return null;
        }

        $blocked = PublicationCandidate::blockedCut($section);
        if ($blocked === null) {
            $stale = (string) PublicationCandidate::staleReason($section, $handler->audioProfile());

            return "The candidate {$stale}. Prepare candidates again before approving.";
        }

        $failure = str_replace('_', ' ', implode(', ', $blocked['violations'] !== [] ? $blocked['violations'] : [$blocked['reason']]));
        $repair = in_array('edge_unresolved', $blocked['violations'], true) || $blocked['reason'] === 'edge_word_timings_missing'
            ? 'Resolve the edge in the workbench, then prepare candidates again.'
            : 'Settle that in the workbench, then prepare candidates again.';

        return "The latest cut of this section failed validation ({$failure}). {$repair}";
    }
}
