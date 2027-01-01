<?php

declare(strict_types=1);

namespace App\Actions;

use App\Data\RotaMoveRequest;
use App\Data\RotaSeriesRequest;
use App\Enums\RotaMoveChoice;
use App\Enums\RotaOperationKind;
use App\Exceptions\RotaEntryChangedElsewhere;
use App\Exceptions\RotaOperationAlreadySaved;
use App\Models\RotaOperation;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;

/** Saves an edit to a service together with what it does to a series, or gives dates to one, as previewed (#1604). */
class MoveRotaSeries
{
    public function __construct(private readonly ApplyRotaBatch $apply, private readonly SaveRotaEntry $save) {}

    /**
     * @param  string  $token  Made when the preview was opened. The same one is only ever saved once
     * @param  string  $signature  Of the preview the person agreed to
     * @return RotaOperation|null Null when no series was to move, so only the service was saved
     *
     * @throws RotaEntryChangedElsewhere
     * @throws RotaOperationAlreadySaved
     */
    public function execute(RotaMoveRequest $request, string $token, string $signature, User $user): ?RotaOperation
    {
        if (RotaOperation::query()->where('token', $token)->exists()) {
            throw new RotaOperationAlreadySaved;
        }

        $move = $request->preview();

        if ($move->series === [] || ! hash_equals($signature, $move->signature) || ! $move->canBeSaved()) {
            throw new RotaEntryChangedElsewhere;
        }

        if ($move->movesNothing() && ($plan = $move->editedPlan()) !== null) {
            $this->save->execute($plan, $request->openedVersion, $request->edit, $user);

            return null;
        }

        // Read before the transaction opens, as nothing else may be read there until the services are locked.
        $operation = new RotaOperation([
            'token' => $token,
            'kind' => RotaOperationKind::Move,
            'rota_series_id' => array_find($move->series, static fn ($series): bool => $series->choice !== RotaMoveChoice::Leave)?->series->id,
            'description' => $move->description(),
        ]);
        $planIds = array_values($move->services->plans->modelKeys());

        return $this->apply->execute(
            $operation,
            $signature,
            $planIds,
            static fn (Collection $plans) => $request->on($plans->load(RotaSeriesRequest::with()))->batch(),
            $user,
        );
    }
}
