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
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class LivestreamChurchServiceProjectionService
{
    public function __construct(
        private readonly MediaProcessingIdentityResolver $identityResolver,
        private readonly LivestreamSectionToServiceItemMapper $mapper,
        private readonly ChurchServiceItemSyncService $itemSyncService,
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
     * guesses, not findings — raising merge conflicts from them would set
     * needs_review permanently, and no later pass can clear it. So only the
     * refining pass reports on the quality of the merge, and only it records a
     * verdict: the provisional pass suppresses both the sync's conflicts and the
     * review state finalisation would otherwise derive from its canonical changes.
     *
     * @return array{projected: bool, reason: string, church_service_id: int|null, items_projected: int}
     */
    public function project(MediaProcessingLog $processingLog, bool $refining = true): array
    {
        // An operator excluded this run, which may have removed its service. A
        // retry or re-detection must not bring that service back.
        if ($processingLog->isExcluded()) {
            return $this->skipped("Run is excluded ({$processingLog->exclusionReason()})");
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

        /**
         * `ordering_conflict` is the reason string when the item sync hit the active-position
         * unique constraint, and null otherwise. It is carried out of the transaction rather than
         * returned as a skip from inside it, because the closure and `projectItems()` have
         * different contracts and returning one from the other is what crashed this method.
         *
         * @var array{church_service: ChurchService, sync_result: array{conflicts: array<int, array<string, mixed>>}, needs_review: bool, staged: bool, ordering_conflict: string|null} $result
         */
        $result = DB::transaction(function () use ($processingLog, $sections, $itemPayloads, $churchService, $identity, $isNewService, $structureContent, $refining): array {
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

            if ($churchService->reviewed_canonical_revision !== null) {
                $this->ingestSourceRevision->execute(
                    $churchService,
                    $this->sourceAdapter->adapt($processingLog, $itemPayloads, $structureContent),
                );
                $this->withdrawRetiredRunEvidence->forService($churchService);

                return [
                    'church_service' => $churchService->fresh() ?? $churchService,
                    'sync_result' => [],
                    'needs_review' => true,
                    'staged' => true,
                    'ordering_conflict' => null,
                ];
            }

            /**
             * The source revision is ingested before the items are synchronised.
             *
             * Only the projector writes `source_assertion_hashes`, so every item
             * the sync creates is unevidenced at the moment it is written. With
             * the ingest running second it read those brand-new items as legacy
             * content no source explains and staged a proposal against evidence
             * the same run had just produced — all 24 proposals the historic
             * video pilot raised were this and nothing else.
             *
             * Ingesting first means the guard sees the service as it stood
             * before this run touched it, which is the population it exists to
             * protect, and the evidence is on record before the sync refines it.
             */
            $this->ingestSourceRevision->execute(
                $churchService,
                $this->sourceAdapter->adapt($processingLog, $itemPayloads, $structureContent),
            );
            // This run replaces any retired run on the service, so their evidence leaves it (1130).
            $this->withdrawRetiredRunEvidence->forService($churchService);

            try {
                $syncResult = $this->itemSyncService->sync(
                    $churchService,
                    $itemPayloads,
                    ChurchServiceItemSource::Livestream,
                    ['emit_merge_evidence' => $refining],
                );
            } catch (UniqueConstraintViolationException $exception) {
                if (str_contains($exception->getMessage(), 'church_service_items_active_position_unique')) {
                    Log::warning('Church service item ordering constraint violated during projection', [
                        'processing_id' => $processingLog->processing_id,
                        'church_service_id' => $churchService->id,
                    ]);

                    /**
                     * Return the *closure's* contract, not the method's.
                     *
                     * This previously returned {@see self::skipped()}, whose shape belongs to
                     * `project()`'s caller. Inside the transaction that produced an array with no
                     * `church_service` key, so the graceful skip this branch exists to perform
                     * crashed with `Undefined array key "church_service"` — on every retry, turning
                     * a recoverable skip into a permanently failed job. The conflict is carried out
                     * of the transaction and translated below instead.
                     */
                    return [
                        'church_service' => $churchService,
                        'sync_result' => [],
                        'needs_review' => false,
                        'staged' => false,
                        'ordering_conflict' => 'Service item ordering constraint violated during livestream projection',
                    ];
                }

                throw $exception;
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
                'sync_result' => $syncResult,
                'needs_review' => $needsReview,
                'staged' => false,
                'ordering_conflict' => null,
            ];
        });

        // Translated here rather than inside the transaction, so the skip is reported on the
        // contract `project()`'s caller expects while the committed work stays consistent.
        if ($result['ordering_conflict'] !== null) {
            // The closure's own service, not the outer nullable one: a conflict can only arise
            // once items are being synced, so this is always the service that was written to.
            return $this->skipped($result['ordering_conflict'], $result['church_service']->id);
        }

        $churchService = $result['church_service'];
        $needsReview = $result['needs_review'];

        if (! $result['staged']) {
            $churchService = $this->canonicalUpdateService->finalize(
                $churchService,
                $beforeSnapshot,
                ChurchServiceItemSource::Livestream,
                $result['sync_result'],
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
                ? 'Staged livestream evidence for review without changing the reviewed service'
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
