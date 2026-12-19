<?php

declare(strict_types=1);

namespace App\Services\ChurchService;

use App\Actions\IngestChurchServiceSourceRevision;
use App\Data\ChurchServiceProjection;
use App\Enums\ChurchServiceCanonicalFinalization;
use App\Enums\ChurchServiceProposalStatus;
use App\Enums\ChurchServiceSource;
use App\Events\ChurchServiceCanonicalListChanged;
use App\Models\ChurchService;
use App\Models\ChurchServiceItem;
use App\Models\ServiceSection;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

class ChurchServiceProjectionPersister
{
    public function __construct(
        private readonly ChurchServiceCanonicalStateService $canonicalStateService,
        private readonly ServiceReviewRecheck $reviewRecheck,
        private readonly ReplacedItemSectionLinks $sectionLinks,
    ) {}

    /**
     * On the live path the stored canonical hash is a sound proxy for row state,
     * because only this class writes canonical items. Re-projection of an existing
     * corpus cannot assume that: a row may have drifted from the projection that
     * produced its hash, and then the hash matches while the rows do not. Callers
     * that have already compared the rows themselves pass $force to rebuild anyway.
     */
    public function apply(
        ChurchService $churchService,
        ChurchServiceProjection $projection,
        ?string $incomingSource = null,
        bool $dispatchEvents = true,
        bool $force = false,
    ): ChurchService {
        return DB::transaction(function () use ($churchService, $projection, $incomingSource, $dispatchEvents, $force): ChurchService {
            $lockedService = ChurchService::query()
                ->whereKey($churchService->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $finalization = $projection->sourceSummary === ChurchServiceSource::Manual->value
                ? ChurchServiceCanonicalFinalization::Manual
                : ChurchServiceCanonicalFinalization::Automatic;
            $policyVersion = $projection->policyFingerprint['version'];

            $state = [
                'canonical_finalization' => $finalization,
                'projection_policy_version' => (int) $policyVersion,
            ];

            /*
             * Retracting the review flag is only honest once nothing is still waiting for a
             * person. A class rule that dispositions one of a service's proposals reaches here
             * with the others still pending, and clearing the flag then drops those proposals
             * out of the attention inbox with no route back to them.
             *
             * Only the projection's own reason is withdrawn. A flagged section, a structure merge
             * or the import confidence band is a separate question, so the flag is recomputed from
             * whatever of those still stands (service review backlog plan, slice 3, 2026-12-10).
             */
            if (
                $finalization === ChurchServiceCanonicalFinalization::Automatic
                && ServiceReviewRecheck::isProjectionOwned($lockedService->review_reason)
                && ! $lockedService->mergeProposals()
                    ->where('status', ChurchServiceProposalStatus::Pending)
                    ->exists()
            ) {
                $state['needs_review'] = $this->reviewRecheck->remainingReasons($lockedService) !== [];
                $state['review_reason'] = null;
            }

            if (! $force && $lockedService->canonical_hash === $projection->hash) {
                // An unchanged list still withdraws an answered reason: a flag the old item sync
                // left on rows the projection already matches has no other way to clear.
                if (
                    $lockedService->canonical_finalization !== $finalization
                    || $lockedService->projection_policy_version !== (int) $policyVersion
                    || array_key_exists('review_reason', $state)
                ) {
                    $lockedService->forceFill($state)->saveQuietly();
                }

                return $lockedService;
            }

            $beforeSnapshot = $this->canonicalStateService->snapshot($lockedService);
            $claims = $this->claims($lockedService->items()->get(), $projection->items);
            $retainedIds = [];

            /*
             * Re-detection can delete a section after the run recorded its observations.
             * The foreign key then sets the item link to null. Keep the original assertion
             * intact, but only restore links that still exist when we write the list.
             */
            $sectionIds = array_filter(array_column($projection->items, 'livestream_service_section_id'));
            $liveSections = $sectionIds === [] ? [] : ServiceSection::query()
                ->whereKey($sectionIds)
                ->sharedLock()
                ->pluck('id', 'id')
                ->all();

            foreach ($projection->items as $index => $item) {
                $existing = $claims[$index] ?? null;
                $sectionId = $item['livestream_service_section_id'] ?? null;
                if ($sectionId !== null && ! isset($liveSections[$sectionId])) {
                    $item['livestream_service_section_id'] = null;
                    unset($item['metadata']['livestream_service_section_id']);
                }

                $values = [
                    ...$item,
                    'position' => 100000 + (int) $item['position'],
                ];

                if ($existing === null) {
                    $existing = $lockedService->items()->create($values);
                } else {
                    $existing->forceFill($values)->saveQuietly();
                }

                $retainedIds[] = $existing->getKey();
            }

            $lockedService->items()
                ->whereNotIn('id', $retainedIds)
                ->delete();
            $this->sectionLinks->move($lockedService->id);

            foreach ($projection->items as $item) {
                $lockedService->items()
                    ->where('canonical_identity', $item['canonical_identity'])
                    ->update(['position' => $item['position']]);
            }

            $lockedService->forceFill([
                'summary' => $projection->serviceContent['summary'],
                'notices' => $projection->serviceContent['notices'],
                'chapter_markers' => $projection->serviceContent['chapter_markers'],
                'source_summary' => $projection->sourceSummary,
                'source' => $projection->sourceSummary,
                'canonical_revision' => $lockedService->canonical_revision + 1,
                'canonical_hash' => $projection->hash,
                ...$state,
            ])->saveQuietly();

            $freshService = $lockedService->fresh(['items']) ?? $lockedService;
            $changes = $this->canonicalListChanges($this->canonicalStateService->diff(
                $beforeSnapshot,
                $this->canonicalStateService->snapshot($freshService),
            ));

            if ($changes !== [] && $dispatchEvents) {
                event(new ChurchServiceCanonicalListChanged(
                    $freshService->id,
                    $incomingSource ?? $projection->sourceSummary,
                    $changes,
                ));
            }

            return $freshService;
        });
    }

    /**
     * Which existing row each projected item would be written into, keyed by the projected item's
     * index. A projected item with no entry creates a row; a row no entry names is deleted.
     *
     * Read-only, so the ingest guard can ask which rows a projection would keep before it applies
     * one ({@see IngestChurchServiceSourceRevision::unexplainedLegacyItems()}).
     *
     * @param  Collection<int, ChurchServiceItem>  $items
     * @param  array<int, array<string, mixed>>  $projectedItems
     * @return array<int, ChurchServiceItem>
     */
    public function claims(Collection $items, array $projectedItems): array
    {
        $existingItems = $items->keyBy('canonical_identity');
        $unassignedItems = $items->keyBy('id');
        $claims = [];

        /*
         * Strong matches claim first, across every projected item, so a weaker title match on an
         * earlier item cannot take a row a later item owns.
         *
         * Identity claims first, unless the row was built from a different livestream observation
         * than the item: the removed item sync rewrote rows in place without their identities, so
         * service 1105's "Welcome" row carried the identity of its "Opening prayer" (remove the old
         * item sync plan, 2026-12-10). A row built from another observation is not this item's row.
         */
        foreach ($projectedItems as $index => $item) {
            // Only an unclaimed row is a candidate. A row already rebuilt for an
            // earlier projected item must not be claimed again, or the second
            // write silently overwrites the first and the service loses an item.
            $existing = $unassignedItems->get($existingItems->get((string) $item['canonical_identity'])?->getKey());
            $sectionId = $item['livestream_service_section_id'] ?? null;

            if (
                $existing instanceof ChurchServiceItem
                && ($sectionId === null || $existing->livestream_service_section_id === null || $existing->livestream_service_section_id === $sectionId)
            ) {
                $claims[$index] = $existing;
                $unassignedItems->forget($existing->getKey());
            }
        }

        /*
         * A row and an item built from the same livestream observation are one item whatever their
         * titles or types now say: service 529's plan "Notices" was retyped `custom` when its
         * section linked to it, and the archive calls it `images` (service review backlog plan,
         * slice 3, 2026-12-10). The item must also carry evidence from the row's own source. Where
         * the projector keeps a plan reading and the run's differently-named observation apart, the
         * observation-only item would otherwise take the plan's row from the planned item that
         * explains it: the same rehearsal raised 76 extra questions that way.
         */
        foreach ($projectedItems as $index => $item) {
            $sectionId = $item['livestream_service_section_id'] ?? null;

            if (isset($claims[$index]) || $sectionId === null) {
                continue;
            }

            $sources = $item['metadata']['source_assertion_sources'] ?? [];
            $existing = $unassignedItems->first(
                fn (ChurchServiceItem $candidate): bool => $candidate->livestream_service_section_id === $sectionId
                    && in_array($candidate->source?->value, $sources, true),
            );

            if ($existing instanceof ChurchServiceItem) {
                $claims[$index] = $existing;
                $unassignedItems->forget($existing->getKey());
            }
        }

        foreach ($projectedItems as $index => $item) {
            if (isset($claims[$index])) {
                continue;
            }

            $existing = $unassignedItems->first(function (ChurchServiceItem $candidate) use ($item): bool {
                // A shared catalogue song is identity on its own; every weaker
                // signal is a title, and titles only mean the same item when the
                // items are the same kind of thing.
                if ($item['song_id'] !== null && $candidate->song_id === $item['song_id']) {
                    return true;
                }

                if ($candidate->type !== $item['type']) {
                    return false;
                }

                if (
                    is_string($item['openlp_search_title'])
                    && $item['openlp_search_title'] !== ''
                    && $candidate->openlp_search_title === $item['openlp_search_title']
                ) {
                    return true;
                }

                $candidateTitles = array_filter([$candidate->title, $candidate->source_title]);
                $projectedTitles = array_filter([$item['title'], $item['source_title']]);

                return array_intersect($candidateTitles, $projectedTitles) !== [];
            });

            if ($existing instanceof ChurchServiceItem) {
                $claims[$index] = $existing;
                $unassignedItems->forget($existing->getKey());
            }
        }

        return $claims;
    }

    /**
     * Provenance and evidence metadata can change without changing the public
     * canonical list. Consumers of this event reconcile list content, so avoid
     * scheduling them for source-only/manual-audit changes.
     *
     * @param  array<int, array<string, mixed>>  $changes
     * @return array<int, array<string, mixed>>
     */
    private function canonicalListChanges(array $changes): array
    {
        $listChanges = [];

        foreach ($changes as $change) {
            if (($change['type'] ?? null) !== 'updated_item') {
                $listChanges[] = $change;

                continue;
            }

            $fields = array_values(array_filter(
                $change['fields'] ?? [],
                static fn (mixed $field): bool => is_array($field)
                    && ! in_array($field['field'] ?? null, ['source', 'metadata'], true),
            ));

            if ($fields === []) {
                continue;
            }

            $listChanges[] = [...$change, 'fields' => $fields];
        }

        return $listChanges;
    }
}
