<?php

declare(strict_types=1);

namespace App\Services\ChurchService;

use App\Models\ChurchServiceItem;
use App\Models\ChurchServiceSourceRecord;
use App\Models\ServiceSection;
use Illuminate\Support\Collection;

/**
 * A projection soft-deletes the rows it no longer claims, and the foreign key only nulls a
 * section's link on a hard delete. A section linked to a replaced row therefore kept pointing
 * at a deleted item, and only a paid re-detection rewrote it. The 19 December email replay left
 * 171 such links on 41 runs; 75 of them had a successor these two rules name.
 *
 * Move a link only to a row that represents the same thing, and leave every other link as it is:
 * 1. the one live item projected from this very section; otherwise
 * 2. the one live item that inherited all of the deleted item's evidence, is not projected from
 *    another section of the same run and is not already linked from one.
 * Either way the item's section type must equal the section's. Section ids are reused by
 * re-detection, so the type check guards rule 1 as well.
 */
class ReplacedItemSectionLinks
{
    /**
     * @return list<array{section_id: int, run_id: int, from_item_id: int, to_item_id: int}>
     */
    public function move(int $churchServiceId, bool $apply = true): array
    {
        $sections = ServiceSection::query()
            ->whereIn('church_service_item_id', ChurchServiceItem::onlyTrashed()->where('church_service_id', $churchServiceId)->select('id'))
            ->orderBy('id')
            ->get();
        if ($sections->isEmpty()) {
            return [];
        }

        $live = ChurchServiceItem::query()->where('church_service_id', $churchServiceId)->get();
        $records = ChurchServiceItemEvidence::recordsFor($churchServiceId);
        $deleted = ChurchServiceItem::onlyTrashed()->whereKey($sections->pluck('church_service_item_id'))->get()->keyBy('id');
        /** @var array<int, Collection<int, ServiceSection>> $runSections */
        $runSections = [];
        $moves = [];

        foreach ($sections as $section) {
            $runSections[$section->media_processing_log_id] ??= ServiceSection::query()
                ->where('media_processing_log_id', $section->media_processing_log_id)
                ->get(['id', 'church_service_item_id']);
            $successor = $this->successor($section, $deleted->get($section->church_service_item_id), $live, $records, $runSections[$section->media_processing_log_id]);
            if (! $successor instanceof ChurchServiceItem) {
                continue;
            }

            $moves[] = [
                'section_id' => (int) $section->id,
                'run_id' => (int) $section->media_processing_log_id,
                'from_item_id' => (int) $section->church_service_item_id,
                'to_item_id' => (int) $successor->id,
            ];
        }

        if ($apply) {
            foreach ($moves as $move) {
                ServiceSection::query()->whereKey($move['section_id'])->update(['church_service_item_id' => $move['to_item_id']]);
            }
        }

        return $moves;
    }

    /**
     * @param  Collection<int, ChurchServiceItem>  $live
     * @param  Collection<string, ChurchServiceSourceRecord>  $records
     * @param  Collection<int, ServiceSection>  $runSections
     */
    private function successor(ServiceSection $section, ?ChurchServiceItem $deleted, Collection $live, Collection $records, Collection $runSections): ?ChurchServiceItem
    {
        if (! $deleted instanceof ChurchServiceItem) {
            return null;
        }

        $projected = $live->where('livestream_service_section_id', $section->id);
        if ($projected->count() > 1) {
            return null;
        }

        $successor = $projected->first();
        if ($successor === null) {
            $labels = ChurchServiceItemEvidence::labels($deleted, $records);
            if ($labels === null) {
                return null;
            }

            $otherSections = $runSections->where('id', '!==', $section->id);
            $heirs = $live->filter(function (ChurchServiceItem $item) use ($labels, $records, $otherSections): bool {
                $theirs = ChurchServiceItemEvidence::labels($item, $records);

                return $theirs !== null && array_diff($labels, $theirs) === []
                    && ! $otherSections->contains('id', $item->livestream_service_section_id)
                    && ! $otherSections->contains('church_service_item_id', $item->id);
            });
            if ($heirs->count() !== 1) {
                return null;
            }

            $successor = $heirs->first();
        }

        return $successor instanceof ChurchServiceItem && $successor->section_type === $section->section_type ? $successor : null;
    }
}
