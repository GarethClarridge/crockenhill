<?php

declare(strict_types=1);

namespace App\Actions;

use App\Data\RotaBatch;
use App\Exceptions\RotaEntryChangedElsewhere;
use App\Exceptions\RotaOperationAlreadySaved;
use App\Models\RotaOperation;
use App\Models\RotaSeries;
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
    public function __construct(private readonly WriteRotaEntry $write) {}

    /**
     * @param  string  $token  Made when the form was opened. The same one is only ever saved once
     * @param  string  $signature  The {@see RotaBatch::$signature} of the preview the person agreed to
     * @param  list<int>  $planIds  Every service the preview could use, as those are what is locked
     * @param  Closure(Collection<int, RotaServicePlan>): RotaBatch  $recompute  Works the change out from the locked services, with no relations loaded
     *
     * @throws RotaEntryChangedElsewhere
     * @throws RotaOperationAlreadySaved
     */
    public function execute(RotaSeries $series, string $token, string $signature, string $description, array $planIds, Closure $recompute, User $user): RotaOperation
    {
        return DB::transaction(function () use ($series, $token, $signature, $description, $planIds, $recompute, $user): RotaOperation {
            $operation = $this->start($series, $token, $description, $user);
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
                        ...$this->values($before, $plan),
                    ]);
                }
            }

            foreach (RotaSeriesItem::query()->whereKey(array_keys($batch->items))->orderBy('id')->get() as $item) {
                $before = clone $item;
                $item->update($batch->items[$item->id]);
                $operation->changes()->create(['rota_series_item_id' => $item->id, ...$this->values($before, $item)]);
            }

            return $operation;
        });
    }

    /** The unique token makes a second copy of the same request wait for the first, and then stops it. */
    private function start(RotaSeries $series, string $token, string $description, User $user): RotaOperation
    {
        try {
            return RotaOperation::query()->create([
                'token' => $token,
                'rota_series_id' => $series->id,
                'description' => $description,
                'user_id' => $user->id,
                'user_name' => $user->name,
            ]);
        } catch (UniqueConstraintViolationException) {
            throw new RotaOperationAlreadySaved;
        }
    }

    /** @return array{before: array<string, mixed>, after: array<string, mixed>} */
    private function values(Model $before, Model $after): array
    {
        $changed = array_diff_key($after->getChanges(), array_flip(['version', 'updated_at']));

        return ['before' => Arr::only($before->getAttributes(), array_keys($changed)), 'after' => $changed];
    }
}
