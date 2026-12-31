<?php

declare(strict_types=1);

namespace App\Actions;

use App\Contracts\RotaEntry;
use App\Models\RotaChange;
use App\Models\RotaServiceOrder;
use App\Models\RotaServicePlan;
use App\Models\RotaSunday;
use App\Models\User;

/**
 * Writes one part of the Sunday rota and its history. The caller holds the row's lock and has checked
 * its version: use {@see SaveRotaEntry} for one entry, or {@see ApplyRotaBatch} for several.
 */
class WriteRotaEntry
{
    /**
     * @param  array<string, mixed>  $attributes
     * @return RotaChange|null Null when nothing changed
     */
    public function execute(RotaServicePlan|RotaSunday|RotaServiceOrder $locked, array $attributes, User $user): ?RotaChange
    {
        $before = $locked->summary();
        $blankBefore = $locked->meaningsOfBlank();
        $locked->fill($attributes);

        if (! $locked->isDirty()) {
            return null;
        }

        $locked->version++;
        $locked->save();
        $locked->unsetRelations();

        return RotaChange::query()->create([
            ...$locked->changeKeys(),
            'user_id' => $user->id,
            'user_name' => $user->name,
            'changes' => $this->changes($before, $blankBefore, $locked),
        ]);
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
