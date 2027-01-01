<?php

declare(strict_types=1);

namespace App\Actions;

use App\Data\RotaBatch;
use App\Exceptions\RotaEntryChangedElsewhere;
use App\Exceptions\RotaOperationAlreadySaved;
use App\Models\RotaOperation;
use App\Models\RotaOperationChange;
use App\Models\RotaSeriesItem;
use App\Models\RotaServicePlan;
use App\Models\User;
use Closure;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

/**
 * Saves a previewed change to several services on the rota, all of it or none of it.
 *
 * The services are locked in ID order, the change is worked out again from the locked rows, and it is
 * saved only if that gives what the person was shown. One operation then holds every service's change
 * and history line, and each changed series item, with the values before and after.
 *
 * Anything that moves a series item locks its service first, here and in {@see SaveRotaEntry}. So the
 * items read once the services are locked are up to date, as long as the transaction has read nothing
 * before then: a caller with its own transaction must read what it needs before opening it.
 */
class ApplyRotaBatch
{
    private const array ITEM_COLUMNS = ['rota_service_plan_id', 'series_name', 'title', 'passage', 'removed_at'];

    public function __construct(private readonly WriteRotaEntry $write) {}

    /**
     * @param  RotaOperation  $operation  Not saved yet. Its token is made when the form is opened, and is only ever saved once
     * @param  string  $signature  The {@see RotaBatch::$signature} of the preview the person agreed to
     * @param  list<int>  $planIds  Every service the preview could use, as those are what is locked
     * @param  Closure(Collection<int, RotaServicePlan>): RotaBatch  $recompute  Works the change out from the locked services, with no relations loaded
     *
     * @throws RotaEntryChangedElsewhere
     * @throws RotaOperationAlreadySaved
     */
    public function execute(RotaOperation $operation, string $signature, array $planIds, Closure $recompute, User $user): RotaOperation
    {
        return DB::transaction(function () use ($operation, $signature, $planIds, $recompute, $user): RotaOperation {
            $this->start($operation, $user);
            $plans = RotaServicePlan::query()->whereKey($planIds)->orderBy('id')->lockForUpdate()->get();
            $batch = $recompute($plans);

            if (! hash_equals($signature, $batch->signature)) {
                throw new RotaEntryChangedElsewhere;
            }

            foreach ($plans->only(array_keys($batch->plans)) as $plan) {
                $before = clone $plan;
                $change = $this->write->execute($plan, $batch->plans[$plan->id], $user);

                if ($change !== null) {
                    $operation->changes()->create([
                        'rota_service_plan_id' => $plan->id,
                        'rota_change_id' => $change->id,
                        'version_after' => $plan->version,
                        ...$this->values($before, $plan, array_keys(Arr::except($plan->getChanges(), ['version', 'updated_at']))),
                    ]);
                }
            }

            $this->saveItems($operation, $batch->items);
            $this->recordUnchangedServices($operation, $plans);

            return $operation;
        });
    }

    /** The unique token makes a second copy of the same request wait for the first, and then stops it. */
    private function start(RotaOperation $operation, User $user): void
    {
        try {
            $operation->fill(['user_id' => $user->id, 'user_name' => $user->name])->save();
        } catch (UniqueConstraintViolationException) {
            throw new RotaOperationAlreadySaved;
        }
    }

    /**
     * A service has room for one item, so each that moves first leaves its service, and only then goes
     * to the next. An item with no service must have words, so it holds a dash in between.
     *
     * @param  array<int, array<string, mixed>>  $items
     */
    private function saveItems(RotaOperation $operation, array $items): void
    {
        $query = RotaSeriesItem::query()->whereKey(array_keys($items))->orderBy('id');
        $saved = (clone $query)->get();
        (clone $query)->whereNotNull('rota_service_plan_id')->update(['rota_service_plan_id' => null, 'title' => '-']);

        foreach ($saved as $before) {
            $item = (clone $query)->findOrFail($before->id);
            $item->forceFill([...Arr::only($before->getAttributes(), self::ITEM_COLUMNS), ...$items[$item->id]])->save();
            $changed = array_filter(self::ITEM_COLUMNS, static fn (string $column): bool => $before->getAttributes()[$column] !== $item->getAttributes()[$column]);
            $operation->changes()->create(['rota_series_item_id' => $item->id, ...$this->values($before, $item, array_values($changed))]);
        }
    }

    /**
     * A service whose item changed but whose words did not still has its version kept, so that an edit
     * made to it since is noticed before this is undone.
     *
     * @param  Collection<int, RotaServicePlan>  $plans
     */
    private function recordUnchangedServices(RotaOperation $operation, Collection $plans): void
    {
        $changes = $operation->changes()->get();
        $itemsMoved = $changes->flatMap(static fn (RotaOperationChange $change): array => [$change->before['rota_service_plan_id'] ?? null, $change->after['rota_service_plan_id'] ?? null]);

        foreach ($plans->only($itemsMoved->filter()->unique()->diff($changes->pluck('rota_service_plan_id'))->all()) as $plan) {
            $operation->changes()->create(['rota_service_plan_id' => $plan->id, 'version_after' => $plan->version, 'before' => [], 'after' => []]);
        }
    }

    /**
     * @param  list<string>  $columns
     * @return array{before: array<string, mixed>, after: array<string, mixed>} As they are stored
     */
    private function values(Model $before, Model $after, array $columns): array
    {
        return ['before' => Arr::only($before->getAttributes(), $columns), 'after' => Arr::only($after->getAttributes(), $columns)];
    }
}
