<?php

declare(strict_types=1);

namespace App\Actions;

use App\Data\RotaSeriesRequest;
use App\Enums\RotaOperationKind;
use App\Exceptions\RotaEntryChangedElsewhere;
use App\Exceptions\RotaOperationAlreadySaved;
use App\Models\RotaOperation;
use App\Models\RotaSeries;
use App\Models\RotaSeriesItem;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/** Saves a previewed series: its items all start out waiting, and those with a Sunday are then put on the rota. */
class PlanRotaSeries
{
    public function __construct(private readonly ApplyRotaBatch $apply) {}

    /**
     * @param  string  $token  {@see ApplyRotaBatch::execute()}, as is $signature
     *
     * @throws RotaEntryChangedElsewhere
     * @throws RotaOperationAlreadySaved
     */
    public function execute(RotaSeriesRequest $request, string $token, string $signature, User $user): RotaOperation
    {
        $coming = RotaSeriesRequest::comingPlans($request->service);
        $planIds = array_values($coming->modelKeys());
        $schedule = $request->scheduleOn($coming);

        return DB::transaction(function () use ($request, $token, $signature, $user, $planIds, $schedule): RotaOperation {
            $series = RotaSeries::query()->create([
                'material' => $request->material,
                'service' => $request->service,
                'name' => $request->name,
                'skipped_dates' => $schedule->leftOut(),
            ]);
            $series->setRelation('items', $series->items()->createMany(array_map(
                static fn (RotaSeriesItem $item): array => $item->only(['material', 'position', 'title', 'passage']),
                $schedule->items(),
            )));

            return $this->apply->execute(
                new RotaOperation([
                    'token' => $token,
                    'kind' => RotaOperationKind::Plan,
                    'rota_series_id' => $series->id,
                    'description' => "Planned the series “{$request->name}”",
                ]),
                $signature,
                $planIds,
                static fn (Collection $plans) => $request->scheduleOn($plans->load(RotaSeriesRequest::with()))->batch($series),
                $user,
            );
        });
    }
}
