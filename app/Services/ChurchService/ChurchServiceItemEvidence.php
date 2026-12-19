<?php

declare(strict_types=1);

namespace App\Services\ChurchService;

use App\Models\ChurchServiceItem;
use App\Models\ChurchServiceSourceRecord;
use Illuminate\Support\Collection;

/**
 * The source assertions behind a canonical item, read from its `source_assertion_hashes`
 * (`revision_hash:assertion_key`). Each source revision is its own record, so a re-imported
 * email carries the same assertion under a new revision hash; the label names the source,
 * its key and the assertion, which stay the same across revisions.
 */
class ChurchServiceItemEvidence
{
    /** @return Collection<string, ChurchServiceSourceRecord> keyed by revision hash */
    public static function recordsFor(int $churchServiceId): Collection
    {
        return ChurchServiceSourceRecord::query()
            ->with('assertions')
            ->where('church_service_id', $churchServiceId)
            ->get()
            ->keyBy('revision_hash');
    }

    /**
     * Null when the item has no evidence or cites a record that is not on the service.
     *
     * @param  Collection<string, ChurchServiceSourceRecord>  $records
     * @return list<array{record: ChurchServiceSourceRecord, key: string, label: string}>|null
     */
    public static function of(ChurchServiceItem $item, Collection $records): ?array
    {
        $hashes = $item->metadata['source_assertion_hashes'] ?? null;
        if (! is_array($hashes) || $hashes === []) {
            return null;
        }

        $evidence = [];
        foreach ($hashes as $hash) {
            [$revision, $key] = is_string($hash) && str_contains($hash, ':') ? explode(':', $hash, 2) : [null, null];
            $record = is_string($revision) ? $records->get($revision) : null;
            if (! $record instanceof ChurchServiceSourceRecord || ! is_string($key)) {
                return null;
            }

            $evidence[] = ['record' => $record, 'key' => $key, 'label' => $record->source->value.'|'.$record->source_key.'|'.$key];
        }

        return $evidence;
    }

    /**
     * @param  Collection<string, ChurchServiceSourceRecord>  $records
     * @return list<string>|null
     */
    public static function labels(ChurchServiceItem $item, Collection $records): ?array
    {
        $evidence = self::of($item, $records);

        return $evidence === null ? null : array_column($evidence, 'label');
    }
}
