<?php

declare(strict_types=1);

namespace App\Services\ChurchService;

use App\Actions\IngestChurchServiceSourceRevision;
use App\Actions\WithdrawRetiredRunEvidence;
use App\Data\ServiceSermonAbsence;
use App\Data\ServiceStructure;
use App\Enums\ChurchServiceItemSource;
use App\Enums\SermonService;
use App\Models\ChurchService;
use App\Models\ChurchServiceItem;
use App\Models\MediaProcessingLog;
use App\Models\ServiceSection;
use App\Services\ChurchService\SourceAdapters\LivestreamSourceAdapter;
use App\Services\Processing\MediaProcessingIdentityResolver;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class LivestreamChurchServiceProjectionService
{
    public function __construct(
        private readonly MediaProcessingIdentityResolver $identityResolver,
        private readonly LivestreamSectionToServiceItemMapper $mapper,
        private readonly ChurchServiceCanonicalStateService $canonicalStateService,
        private readonly ChurchServiceCanonicalUpdateService $canonicalUpdateService,
        private readonly ChurchServiceReviewSynchronizer $reviewSynchronizer,
        private readonly ProcessingRunSupersessionService $supersessionService,
        private readonly IngestChurchServiceSourceRevision $ingestSourceRevision,
        private readonly LivestreamSourceAdapter $sourceAdapter,
        private readonly WithdrawRetiredRunEvidence $withdrawRetiredRunEvidence,
    ) {}

    /**
     * Project a run's detected structure onto its canonical service.
     *
     * The pipeline projects twice. The first pass runs before song matching, so
     * its anchors rest on automated title text alone and it routinely produces
     * duplicates that the refining pass then collapses. Those are working
     * guesses, not findings — recording a review verdict from them would set
     * needs_review permanently, and no later pass can clear it. So only the
     * refining pass records a verdict: the provisional pass suppresses the review
     * state finalisation would otherwise derive from its canonical changes.
     *
     * @return array{projected: bool, reason: string, church_service_id: int|null, items_projected: int}
     */
    public function project(MediaProcessingLog $processingLog, bool $refining = true): array
    {
        // A queued pass can predate retirement. A supersession ranking alone is
        // reversible after song matching, so only an explicit retirement is final.
        $current = $processingLog->fresh();
        if ($current?->retirementRecord() !== null) {
            return $this->skipped('Run is retired', $current->church_service_id);
        }

        // An operator excluded this run, which may have removed its service. A
        // retry or re-detection must not bring that service back.
        if ($current?->isExcluded() || $processingLog->isExcluded()) {
            $reason = $current?->exclusionReason() ?? $processingLog->exclusionReason();

            return $this->skipped("Run is excluded ({$reason})");
        }

        $identity = $this->identityResolver->resolve($processingLog);

        if ($identity === null) {
            return $this->skipped('Unable to resolve service identity from processing log');
        }

        $sections = $this->loadClassifiedSections($processingLog);

        if ($sections->isEmpty()) {
            return $this->skipped('No classified sections available for projection');
        }

        $churchService = $this->findMatchingService($identity['date'], $identity['service']);

        $itemPayloads = $this->mapper->map($sections, $processingLog->processing_id);
        $structureContent = $this->structureContent($processingLog);

        if ($itemPayloads === []) {
            // Nothing is projectable, but the sections may still carry review
            // state (an all-OTHER or all-low-confidence run is the run most in
            // need of a reviewer) — link and roll up before skipping.
            if ($churchService !== null) {
                if ($churchService->reviewed_canonical_revision === null) {
                    $this->persistStructureContent($churchService, $structureContent);
                }

                $this->linkProcessingLogToService($processingLog, $churchService);
                $this->persistDetectedOccasion($churchService, $processingLog);
                $this->reviewSynchronizer->openReviewFromSections($churchService, $sections);
            }

            return $this->skipped('No projectable sections after filtering', $churchService?->id);
        }

        return $this->projectItems($processingLog, $sections, $itemPayloads, $churchService, $identity, $structureContent, $refining);
    }

    /**
     * @param  Collection<int, ServiceSection>  $sections
     * @param  list<array<string, mixed>>  $itemPayloads
     * @param  array{date: string, service: SermonService}  $identity
     * @param  array{summary: string|null, notices: list<array{title: string, details: string|null}>, chapter_markers: list<array{title: string, start_time: float, end_time: float}>}|null  $structureContent
     * @return array{projected: bool, reason: string, church_service_id: int|null, items_projected: int}
     */
    private function projectItems(
        MediaProcessingLog $processingLog,
        Collection $sections,
        array $itemPayloads,
        ?ChurchService $churchService,
        array $identity,
        ?array $structureContent,
        bool $refining = true,
    ): array {
        $isNewService = $churchService === null;
        $beforeSnapshot = $this->canonicalStateService->snapshot($churchService);

        /** @var array{church_service: ChurchService, needs_review: bool, staged: bool} $result */
        $result = DB::transaction(function () use ($processingLog, $sections, $itemPayloads, $churchService, $identity, $isNewService, $structureContent): array {
            $projectionMetadata = [
                'projected_at' => now()->toIso8601String(),
                'confidence_summary' => $this->buildConfidenceSummary($itemPayloads),
            ];

            $contentFields = $structureContent ?? [];

            if ($isNewService) {
                $churchService = ChurchService::query()->create([
                    'date' => $identity['date'],
                    'service' => $identity['service']->value,
                    'source' => ChurchServiceItemSource::Livestream->value,
                    'needs_review' => false,
                    'import_metadata' => [
                        'livestream_projection' => $projectionMetadata,
                    ],
                    ...$contentFields,
                ]);
            } else {
                /** @var ChurchService $churchService */
                $serviceUpdates = [
                    'import_metadata' => array_replace_recursive(
                        $churchService->import_metadata?->toArray() ?? [],
                        [
                            'livestream_projection' => $projectionMetadata,
                        ]
                    ),
                ];

                if ($churchService->reviewed_canonical_revision === null) {
                    $serviceUpdates = array_merge($serviceUpdates, $contentFields);
                }

                $churchService->forceFill($serviceUpdates)->saveQuietly();
            }

            $this->linkProcessingLogToService($processingLog, $churchService);
            $this->persistDetectedOccasion($churchService, $processingLog);

            /**
             * The run's evidence is the only write. The projector rebuilds the item list from every
             * source the service has, so each row it writes carries the evidence it came from. The
             * item sync that used to rewrite the same rows afterwards dropped that evidence, which
             * is why every livestream pass left rows the ingest guard then read as legacy content
             * (remove the old item sync plan, 2026-12-10).
             *
             * A reviewed service, or evidence that disagrees with what the service holds, stages
             * a proposal instead and leaves the rows as they are.
             */
            $ingestion = $this->ingestSourceRevision->execute(
                $churchService,
                $this->sourceAdapter->adapt($processingLog, $itemPayloads, $structureContent),
                // finalize() announces the list change once, measured across the whole projection.
                dispatchEvents: false,
            );
            // This run replaces any retired run on the service, so their evidence leaves it (1130).
            $this->withdrawRetiredRunEvidence->forService($churchService);

            if ($ingestion->staged) {
                return [
                    'church_service' => $churchService->fresh() ?? $churchService,
                    'needs_review' => true,
                    'staged' => true,
                ];
            }

            $freshService = $churchService->fresh() ?? $churchService;

            // Link sections to their projected items inside the transaction so that a
            // process crash between commit and linking can never leave items without
            // section links — a retry will re-project and re-link atomically.
            $this->linkSectionsToItems($sections, $freshService);

            // Compute review state only from the payloads that were actually projected.
            // Sections filtered out by the mapper (e.g. OTHER type, sub-threshold confidence)
            // should not influence needs_review on the service.
            $needsReview = $this->computeNeedsReviewFromPayloads($itemPayloads);

            if ($needsReview) {
                $freshService->forceFill(['needs_review' => true])->saveQuietly();
            }

            return [
                'church_service' => $freshService,
                'needs_review' => $needsReview,
                'staged' => false,
            ];
        });

        $churchService = $result['church_service'];
        $needsReview = $result['needs_review'];

        if (! $result['staged']) {
            $churchService = $this->canonicalUpdateService->finalize(
                $churchService,
                $beforeSnapshot,
                ChurchServiceItemSource::Livestream,
                recordReviewState: $refining,
            );
        }

        $itemCount = $churchService->items()->count();

        Log::info('Livestream service structure projected', [
            'processing_id' => $processingLog->processing_id,
            'church_service_id' => $churchService->id,
            'is_new_service' => $isNewService,
            'items_projected' => $itemCount,
            'needs_review' => $needsReview,
            'review_reason_counts' => $this->reviewReasonCounts($sections),
        ]);

        return [
            'projected' => ! $result['staged'],
            'reason' => $result['staged']
                ? 'Staged livestream evidence for review without changing the service'
                : ($isNewService ? 'Created new service from livestream projection' : 'Refreshed existing livestream-only service'),
            'church_service_id' => $churchService->id,
            'items_projected' => $itemCount,
        ];
    }

    /**
     * @return Collection<int, ServiceSection>
     */
    private function loadClassifiedSections(MediaProcessingLog $processingLog): Collection
    {
        return ServiceSection::query()
            ->where('media_processing_log_id', $processingLog->id)
            ->orderBy('section_order')
            ->orderBy('id')
            ->get();
    }

    private function findMatchingService(string $date, SermonService $service): ?ChurchService
    {
        return ChurchService::query()
            ->whereDate('date', $date)
            ->where('service', $service->value)
            ->first();
    }

    /**
     * @param  Collection<int, ServiceSection>  $sections
     */
    private function linkSectionsToItems(Collection $sections, ChurchService $churchService): void
    {
        $items = $churchService->items()
            ->orderBy('position')
            ->get();

        /** @var array<int, ChurchServiceItem> $sectionIdToItem */
        $sectionIdToItem = [];

        foreach ($items as $item) {
            if (is_int($item->livestream_service_section_id)) {
                $sectionIdToItem[$item->livestream_service_section_id] = $item;
            }
        }

        foreach ($sections as $section) {
            $matchedItem = $sectionIdToItem[$section->id] ?? null;

            if ($matchedItem instanceof ChurchServiceItem) {
                $section->forceFill([
                    'church_service_item_id' => $matchedItem->id,
                ])->saveQuietly();
            }
        }
    }

    /**
     * Build a confidence summary for the service-level projection metadata.
     *
     * Counts items by confidence bucket so operators can quickly assess projection
     * quality without querying individual items.
     *
     * @param  list<array<string, mixed>>  $itemPayloads
     * @return array{high: int, medium: int, low: int, unknown: int, manual_review: int}
     */
    private function buildConfidenceSummary(array $itemPayloads): array
    {
        $summary = ['high' => 0, 'medium' => 0, 'low' => 0, 'unknown' => 0, 'manual_review' => 0];

        foreach ($itemPayloads as $payload) {
            $projection = is_array($payload['metadata']['livestream_projection'] ?? null)
                ? $payload['metadata']['livestream_projection']
                : [];

            $level = $projection['confidence_level'] ?? 'unknown';

            if (array_key_exists($level, $summary)) {
                $summary[$level]++;
            } else {
                $summary['unknown']++;
            }
        }

        return $summary;
    }

    /**
     * Compute whether the projected service needs review based only on the item
     * payloads that were actually projected — not all classified sections.
     *
     * Sections excluded by the mapper (e.g. OTHER type, below confidence threshold)
     * were never materialised as items and should not influence this flag.
     *
     * @param  list<array<string, mixed>>  $itemPayloads
     */
    private function computeNeedsReviewFromPayloads(array $itemPayloads): bool
    {
        foreach ($itemPayloads as $payload) {
            $projection = is_array($payload['metadata']['livestream_projection'] ?? null)
                ? $payload['metadata']['livestream_projection']
                : [];

            if ($projection['needs_manual_review'] ?? false) {
                return true;
            }

            $confidenceLevel = $projection['confidence_level'] ?? 'unknown';

            if (in_array($confidenceLevel, ['low', 'unknown'], true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  Collection<int, ServiceSection>  $sections
     * @return array<string, int>
     */
    private function reviewReasonCounts(Collection $sections): array
    {
        $counts = [];

        foreach ($sections as $section) {
            $metadata = $section->metadata?->toArray() ?? [];
            $flags = is_array($metadata['review_flags'] ?? null) ? $metadata['review_flags'] : [];

            foreach (array_filter($flags, 'is_string') as $flag) {
                $counts[$flag] = ($counts[$flag] ?? 0) + 1;
            }

            if ($section->needs_manual_review && $flags === []) {
                $reason = is_string($metadata['review_reason'] ?? null)
                    ? $metadata['review_reason']
                    : 'unspecified_manual_review';
                $counts[$reason] = ($counts[$reason] ?? 0) + 1;
            }
        }

        ksort($counts);

        return $counts;
    }

    /**
     * Read the content fields produced by the accepted LLM structure. A
     * missing structure payload means this projection came from an older run
     * and should not erase any content already stored on the service.
     *
     * @return array{summary: string|null, notices: list<array{title: string, details: string|null}>, chapter_markers: list<array{title: string, start_time: float, end_time: float}>}|null
     */
    private function structureContent(MediaProcessingLog $processingLog): ?array
    {
        $structurePayload = $processingLog->processing_metadata?->toArray()['service_structure'] ?? null;

        if (! is_array($structurePayload)) {
            return null;
        }

        $structure = ServiceStructure::fromArray($structurePayload);

        return [
            'summary' => $structure->summary,
            'notices' => $structure->notices,
            'chapter_markers' => $structure->chapterMarkers,
        ];
    }

    /**
     * Enrich an existing canonical service without replacing its non-livestream
     * item list. This keeps LLM content available when item projection is
     * intentionally skipped for an OoS-backed service.
     *
     * @param  array{summary: string|null, notices: list<array{title: string, details: string|null}>, chapter_markers: list<array{title: string, start_time: float, end_time: float}>}|null  $structureContent
     */
    private function persistStructureContent(?ChurchService $churchService, ?array $structureContent): void
    {
        if ($churchService === null || $structureContent === null) {
            return;
        }

        $churchService->forceFill($structureContent)->saveQuietly();
    }

    /**
     * Carry a detected service occasion onto the service it belongs to.
     *
     * Deliberately not part of the structure content fields: those are rewritten
     * wholesale on every projection, and an occasion an operator has confirmed
     * must survive a re-detection that no longer proposes one. The proposal is
     * written; the confirmation is never touched, and a confirmed service is
     * left entirely alone (D2, 2026-09-03).
     */
    private function persistDetectedOccasion(ChurchService $churchService, MediaProcessingLog $processingLog): void
    {
        if ($churchService->occasion_confirmed_at !== null) {
            return;
        }

        $absence = $processingLog->assertedSermonAbsence();

        if (! $absence instanceof ServiceSermonAbsence) {
            return;
        }

        $churchService->forceFill(['occasion' => $absence->occasion])->saveQuietly();
    }

    private function linkProcessingLogToService(MediaProcessingLog $processingLog, ChurchService $churchService): void
    {
        if ($processingLog->church_service_id !== $churchService->id) {
            $processingLog->forceFill([
                'church_service_id' => $churchService->id,
            ])->saveQuietly();
        }

        // A run has just attached to this service; if it now shares the service
        // with an earlier run (a duplicate upload), keep only the best one's
        // structure and supersede the rest so surfaces show no overlap.
        $this->supersessionService->reconcile($churchService);
    }

    /**
     * @return array{projected: bool, reason: string, church_service_id: int|null, items_projected: int}
     */
    private function skipped(string $reason, ?int $churchServiceId = null): array
    {
        Log::info('Livestream projection skipped', [
            'reason' => $reason,
            'church_service_id' => $churchServiceId,
        ]);

        return [
            'projected' => false,
            'reason' => $reason,
            'church_service_id' => $churchServiceId,
            'items_projected' => 0,
        ];
    }
}
