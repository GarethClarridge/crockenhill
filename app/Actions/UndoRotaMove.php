<?php

declare(strict_types=1);

namespace App\Actions;

use App\Data\RotaUndo;
use App\Enums\RotaOperationKind;
use App\Exceptions\RotaEntryChangedElsewhere;
use App\Exceptions\RotaOperationAlreadySaved;
use App\Models\RotaOperation;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Str;

/** Puts a move back as it was, as a new operation, so the history keeps both (#1604). */
class UndoRotaMove
{
    public function __construct(private readonly ApplyRotaBatch $apply) {}

    /**
     * @param  string  $signature  Of the {@see RotaUndo} the person agreed to
     *
     * @throws RotaEntryChangedElsewhere
     * @throws RotaOperationAlreadySaved When this move was already undone
     */
    public function execute(RotaOperation $move, string $token, string $signature, User $user): RotaOperation
    {
        $planIds = RotaUndo::planIds($move);

        return $this->apply->execute(
            new RotaOperation([
                'token' => $token,
                'kind' => RotaOperationKind::Undo,
                'rota_series_id' => $move->rota_series_id,
                'undoes_id' => $move->id,
                'description' => 'Undid: '.Str::limit($move->description, 480),
            ]),
            $signature,
            $planIds,
            static fn (Collection $plans) => RotaUndo::of($move->id, $plans)->batch(),
            $user,
        );
    }
}
