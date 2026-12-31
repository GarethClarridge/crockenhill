<?php

declare(strict_types=1);

namespace App\Data;

use App\Enums\RotaOperationKind;
use App\Enums\SermonService;
use App\Exceptions\RotaEntryChangedElsewhere;
use App\Models\Preacher;
use App\Models\RotaOperation;
use App\Models\RotaOperationChange;
use App\Models\RotaSeriesItem;
use App\Models\RotaServicePlan;
use App\Queries\RecordedRotaDates;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Arr;

/**
 * What putting a move back as it was would do, worked out from the rows and never saved (#1604).
 *
 * Every service and item goes back to the values the operation found. It can't be done when any of them
 * has been changed since, has passed or was recorded.
 *
 * @phpstan-type UndoneService array{plan: RotaServicePlan, changes: list<array{field: string, from: string|null, to: string|null}>}
 */
final readonly class RotaUndo
{
    public string $signature;

    /**
     * @param  list<UndoneService>  $services  In date order
     * @param  list<string>  $problems  Why it can't be done
     * @param  array<int, array<string, mixed>>  $plans  Values to put back by service plan ID
     * @param  array<int, array<string, mixed>>  $items  By series item ID
     */
    private function __construct(public RotaOperation $operation, public array $services, public array $problems, private array $plans, private array $items)
    {
        $this->signature = hash('sha256', json_encode([
            $operation->id, $problems, $plans, $items,
            array_map(static fn (array $service): array => [$service['plan']->id, $service['plan']->version, $service['changes']], $services),
        ], JSON_THROW_ON_ERROR));
    }

    /** @return list<int> Every service it changed, or whose item it moved */
    public static function planIds(RotaOperation $operation): array
    {
        return array_values($operation->changes
            ->flatMap(static fn (RotaOperationChange $change): array => [$change->rota_service_plan_id, $change->before['rota_service_plan_id'] ?? null, $change->after['rota_service_plan_id'] ?? null])
            ->filter()->unique()->all());
    }

    /**
     * @param  Collection<int, RotaServicePlan>|null  $plans  The services {@see planIds()} lists, when they are already locked. The undo being saved then names the operation already, and the database refuses a second
     */
    public static function of(int $operationId, ?Collection $plans = null): self
    {
        $isSaving = $plans !== null;
        $operation = RotaOperation::query()->with(['changes', 'undoneBy'])->findOrFail($operationId);
        $plans ??= RotaServicePlan::query()->whereKey(self::planIds($operation))->get();
        $plans = $plans->load(['sunday', 'preacher', 'leaderProfile', 'childrensTalkProfile', 'latestChange'])
            ->sortBy(RotaMoveServices::dateOf(...))->keyBy('id');
        $items = RotaSeriesItem::query()->whereKey($operation->changes->pluck('rota_series_item_id')->filter())->with('plan')->get()->keyBy('id');
        $versions = self::undoneVersions($plans->modelKeys());
        $recorded = $plans->map(static fn (RotaServicePlan $plan): SermonService => $plan->service)->unique()
            ->mapWithKeys(static fn (SermonService $service): array => [$service->value => app(RecordedRotaDates::class)->for($service)])->all();
        $preachers = null;
        $problems = $putBackPlans = $putBackItems = $services = [];

        foreach ($plans as $plan) {
            $change = $operation->changes->firstWhere('rota_service_plan_id', $plan->id);
            $day = $plan->sunday->date->format('j F Y');

            if (RotaMoveServices::dateOf($plan) < RotaDateRange::today()->toDateString()) {
                $problems[] = "{$day} has passed.";
            } elseif (in_array(RotaMoveServices::dateOf($plan), $recorded[$plan->service->value], true)) {
                $problems[] = "{$day} is already recorded.";
            } elseif ($change !== null && ! self::isAtVersion($plan, (int) $change->version_after, $versions)) {
                $problems[] = "{$day} was changed since".($plan->latestChange === null ? '.' : ", by {$plan->latestChange->byline()}.");
            }

            if ($change !== null && $change->before !== []) {
                // As the model reads them, since they were kept as the database stores them.
                $values = (new RotaServicePlan)->setRawAttributes($change->before)->only(array_keys($change->before));
                $preachers ??= Preacher::query()->pluck('id')->all();

                foreach (['leader_preacher_id', 'preacher_id', 'childrens_talk_preacher_id'] as $column) {
                    if (isset($values[$column]) && ! in_array($values[$column], $preachers, true)) {
                        $values[$column] = null;
                    }
                }

                $putBackPlans[$plan->id] = $values;
                $services[] = ['plan' => $plan, 'changes' => self::inWords($plan, $values)];
            }
        }

        // An item put on a service since, without changing its words, leaves no room for the one that was there.
        $taken = RotaSeriesItem::query()->whereIn('rota_service_plan_id', $plans->modelKeys())->whereKeyNot($items->modelKeys())->get();

        foreach ($operation->changes->whereNotNull('rota_series_item_id') as $change) {
            $item = $items->get($change->rota_series_item_id);
            $target = $change->before['rota_service_plan_id'] ?? null;
            $occupant = $target === null || $item === null ? null
                : $taken->first(static fn (RotaSeriesItem $other): bool => $other->rota_service_plan_id === $target && $other->material === $item->material);

            if ($occupant !== null) {
                $problems[] = $plans->get($target)?->sunday->date->format('j F Y')." now has “{$occupant->label()}” from another series.";
            }

            if ($item === null || Arr::only($item->getAttributes(), array_keys($change->after)) != $change->after || ($target !== null && ! $plans->has($target))) {
                $problems[] = $item === null ? 'Part of the series is gone.' : "“{$item->label()}” was moved since.";
            }

            $putBackItems[(int) $change->rota_series_item_id] = $change->before;
        }

        if ($operation->kind !== RotaOperationKind::Move) {
            $problems = ['This can’t be undone.'];
        } elseif (! $isSaving && $operation->undoneBy !== null) {
            $problems = ["It was already undone, by {$operation->undoneBy->byline()}."];
        }

        return new self($operation, $services, array_values(array_unique($problems)), $putBackPlans, $putBackItems);
    }

    /** @throws RotaEntryChangedElsewhere */
    public function batch(): RotaBatch
    {
        if ($this->problems !== []) {
            throw new RotaEntryChangedElsewhere;
        }

        return new RotaBatch($this->signature, $this->plans, $this->items);
    }

    /**
     * The changes that undid something: what version each left a service at, and the version it undid.
     *
     * @param  array<int, int>  $planIds
     * @return array<int, array<int, int>> The version before the undone change, by the undo's version, by service plan ID
     */
    private static function undoneVersions(array $planIds): array
    {
        $undone = [];
        $undos = RotaOperationChange::query()->whereIn('rota_service_plan_id', $planIds)
            ->whereHas('operation', fn ($query) => $query->whereNotNull('undoes_id'))
            ->with('operation.undoes.changes')->get();

        foreach ($undos as $undo) {
            $original = $undo->operation->undoes?->changes->firstWhere('rota_service_plan_id', $undo->rota_service_plan_id);

            // Neither changed the words of the service, so neither has a version to look behind.
            if ($original !== null && $original->before !== []) {
                $undone[(int) $undo->rota_service_plan_id][(int) $undo->version_after] = $original->version_after - 1;
            }
        }

        return $undone;
    }

    /**
     * Whether a service still has the values it had at a version. A move and its undo leave a service as
     * it was, so a move made before them can still be undone.
     *
     * @param  array<int, array<int, int>>  $undone
     */
    private static function isAtVersion(RotaServicePlan $plan, int $expected, array $undone): bool
    {
        $version = $plan->version;

        while ($version !== $expected && isset($undone[$plan->id][$version])) {
            $version = $undone[$plan->id][$version];
        }

        return $version === $expected;
    }

    /**
     * @param  array<string, mixed>  $values
     * @return list<array{field: string, from: string|null, to: string|null}>
     */
    private static function inWords(RotaServicePlan $plan, array $values): array
    {
        $restored = (clone $plan)->unsetRelations()->fill($values);
        $now = $plan->summary();
        $changes = [];

        foreach ($restored->summary() as $field => $value) {
            if ($value !== $now[$field]) {
                $changes[] = ['field' => $field, 'from' => $now[$field] ?? $plan->meaningsOfBlank()[$field] ?? null, 'to' => $value ?? $restored->meaningsOfBlank()[$field] ?? null];
            }
        }

        return $changes;
    }
}
