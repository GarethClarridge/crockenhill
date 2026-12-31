<?php

declare(strict_types=1);

namespace App\Actions;

use App\Contracts\RotaEntry;
use App\Exceptions\RotaEntryChangedElsewhere;
use App\Models\RotaChange;
use App\Models\RotaServiceOrder;
use App\Models\RotaServicePlan;
use App\Models\RotaSunday;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Saves one part of the Sunday rota and records what changed.
 *
 * The row is locked and its version compared with the one the person opened, so two people editing
 * the same service cannot silently overwrite each other.
 */
class SaveRotaEntry
{
    /**
     * @template TEntry of RotaServicePlan|RotaSunday|RotaServiceOrder
     *
     * @param  TEntry  $entry
     * @param  array<string, mixed>  $attributes
     * @return bool Whether anything changed
     *
     * @throws RotaEntryChangedElsewhere
     */
    public function execute(RotaServicePlan|RotaSunday|RotaServiceOrder $entry, int $openedVersion, array $attributes, User $user): bool
    {
        return DB::transaction(function () use ($entry, $openedVersion, $attributes, $user): bool {
            /** @var RotaServicePlan|RotaSunday|RotaServiceOrder $current */
            $current = $entry->newQuery()->whereKey($entry->getKey())->lockForUpdate()->firstOrFail();

            if ($current->version !== $openedVersion) {
                throw new RotaEntryChangedElsewhere;
            }

            $before = $current->summary();
            $blankBefore = $current->meaningsOfBlank();
            $current->fill($attributes);

            if (! $current->isDirty()) {
                return false;
            }

            $current->version++;
            $current->save();
            $current->unsetRelations();

            RotaChange::query()->create([
                ...$current->changeKeys(),
                'user_id' => $user->id,
                'user_name' => $user->name,
                'changes' => $this->changes($before, $blankBefore, $current),
            ]);

            return true;
        });
    }

    /**
     * @param  array<string, string|null>  $before
     * @param  array<string, string>  $blankBefore
     * @return list<array{field: string, from: string|null, to: string|null}>
     */
    private function changes(array $before, array $blankBefore, RotaEntry $entry): array
    {
        $changes = [];
        $blankAfter = $entry->meaningsOfBlank();

        foreach ($entry->summary() as $field => $to) {
            if ($before[$field] !== $to) {
                $changes[] = [
                    'field' => $field,
                    'from' => $before[$field] ?? $blankBefore[$field] ?? null,
                    'to' => $to ?? $blankAfter[$field] ?? null,
                ];
            }
        }

        return $changes;
    }
}
