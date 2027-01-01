<?php

declare(strict_types=1);

namespace App\Actions;

use App\Exceptions\RotaEntryChangedElsewhere;
use App\Models\RotaSeriesItem;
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
    public function __construct(private readonly WriteRotaEntry $write) {}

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

            $before = clone $current;

            if ($this->write->execute($current, $attributes, $user) === null) {
                return false;
            }

            if ($before instanceof RotaServicePlan && $current instanceof RotaServicePlan) {
                $this->keepReplacedItems($before, $current);
            }

            return true;
        });
    }

    /**
     * A series item this edit put something else in place of waits in its series, with the words it had.
     * {@see MoveRotaSeries} does more, once somebody has chosen what.
     */
    private function keepReplacedItems(RotaServicePlan $before, RotaServicePlan $after): void
    {
        foreach ($after->seriesItems()->get() as $item) {
            if (! $item->stillOn($before, $after)) {
                $item->update(RotaSeriesItem::waitingWith($before->material($item->material)));
            }
        }
    }
}
