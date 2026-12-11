<?php

declare(strict_types=1);

namespace App\Services\ChurchService;

use App\Data\ChurchServiceProjection;
use App\Models\ChurchService;
use App\Models\ChurchServiceItem;
use Illuminate\Database\Eloquent\Collection;

/**
 * What applying a projection would change on a service, in words an operator can check: rows
 * added, rows removed, the title, type, song, section or order of the rows it keeps, and the
 * service's summary, notices and chapter markers, which the persister rewrites whenever the
 * projection's hash differs from the stored one.
 * Read-only; the one-shot settlement commands hold a service whose list would change.
 */
class ProjectionRowChanges
{
    public function __construct(private readonly ChurchServiceProjectionPersister $persister) {}

    /**
     * @param  Collection<int, ChurchServiceItem>  $items
     * @return array{changes: list<string>, added: list<string>, removed: list<string>}
     */
    public function describe(ChurchService $churchService, Collection $items, ChurchServiceProjection $projection): array
    {
        $claims = $this->persister->claims($items, $projection->items);
        $claimedIds = collect($claims)->map(fn (ChurchServiceItem $item): int => $item->id)->all();

        return [
            'changes' => [
                ...$this->serviceContentChanges($churchService, $projection),
                ...$this->contentChanges($items, $claims, $projection->items),
            ],
            'added' => array_values(collect($projection->items)
                ->reject(fn (array $item, int $index): bool => isset($claims[$index]))
                ->map(fn (array $item): string => "{$item['title']} [{$item['source']}]")
                ->all()),
            'removed' => array_values($items
                ->reject(fn (ChurchServiceItem $item): bool => in_array($item->id, $claimedIds, true))
                ->map(fn (ChurchServiceItem $item): string => $this->label($item))
                ->all()),
        ];
    }

    /**
     * @param  array{changes: list<string>, added: list<string>, removed: list<string>}  $described
     */
    public static function changesAnything(array $described): bool
    {
        return $described['changes'] !== [] || $described['added'] !== [] || $described['removed'] !== [];
    }

    public function label(ChurchServiceItem $item): string
    {
        return "{$item->title} [{$item->source?->value}]";
    }

    /**
     * Stored evidence can be older than a row: the removed sync wrote song matches made after a
     * run's last projection straight onto the row (service 1110's "Rejoice"), and only the next
     * projection of that run records them.
     *
     * @param  Collection<int, ChurchServiceItem>  $items
     * @param  array<int, ChurchServiceItem>  $claims
     * @param  list<array<string, mixed>>  $projectedItems
     * @return list<string>
     */
    private function contentChanges(Collection $items, array $claims, array $projectedItems): array
    {
        $changes = [];

        foreach ($claims as $index => $row) {
            $projected = $projectedItems[$index];

            foreach (['title', 'type', 'song_id', 'livestream_service_section_id'] as $field) {
                $before = $row->getAttribute($field);
                $after = $projected[$field] ?? null;

                if ((string) $before !== (string) $after) {
                    $changes[] = "{$this->label($row)} {$field}: ".json_encode($before).' → '.json_encode($after);
                }
            }
        }

        ksort($claims);
        $projectedOrder = collect($claims)->map(fn (ChurchServiceItem $row): int => $row->id)->values()->all();
        $currentOrder = $items->sortBy('position')->pluck('id')
            ->filter(fn (int $id): bool => in_array($id, $projectedOrder, true))->values()->all();

        if ($projectedOrder !== $currentOrder) {
            $changes[] = 'The order of the rows changes.';
        }

        return $changes;
    }

    /**
     * The persister leaves service content alone while the stored hash matches the projection's.
     *
     * @return list<string>
     */
    private function serviceContentChanges(ChurchService $churchService, ChurchServiceProjection $projection): array
    {
        if ($churchService->canonical_hash === $projection->hash) {
            return [];
        }

        $changes = [];

        foreach (['summary' => 'summary', 'notices' => 'notices', 'chapter_markers' => 'chapter markers'] as $field => $label) {
            $before = $churchService->getAttribute($field);
            $after = $projection->serviceContent[$field] ?? null;

            if (json_encode($before) !== json_encode($after)) {
                $changes[] = "Service {$label}: ".json_encode($before).' → '.json_encode($after);
            }
        }

        return $changes;
    }
}
