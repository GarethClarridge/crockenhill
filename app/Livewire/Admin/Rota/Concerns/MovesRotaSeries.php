<?php

declare(strict_types=1);

namespace App\Livewire\Admin\Rota\Concerns;

use App\Data\RotaMoveRequest;
use App\Enums\RotaMaterial;
use App\Livewire\Admin\Rota\MoveSeries;
use App\Models\RotaOperation;
use App\Models\RotaSeries;
use App\Models\RotaServicePlan;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;

/**
 * Asks what to do with a series before saving a service that affects it (#1604), in {@see MoveSeries}.
 * The service's form stays filled in behind it, so cancelling goes back to what was typed.
 */
trait MovesRotaSeries
{
    /**
     * The edit waiting for an answer: a service, the version it was opened at and its new values.
     *
     * @var array{planId: int, version: int, edit: array<string, mixed>}|null
     */
    #[Locked]
    public ?array $pendingEdit = null;

    /** The series that dates are being found for. */
    #[Locked]
    public ?int $datingSeriesId = null;

    #[Locked]
    public ?int $undoingId = null;

    /** The move saved last on this page, to offer to undo it. */
    #[Locked]
    public ?int $lastMoveId = null;

    /** Takes the open service's talk or sermon off that Sunday, and asks where it goes. */
    public function postpone(string $material): void
    {
        $plan = RotaServicePlan::query()->find($this->editingServiceId);
        $kind = RotaMaterial::tryFrom($material);

        if ($plan === null || $kind === null) {
            return;
        }

        if (! $this->serviceForm->matches($plan)) {
            $this->addError("series-{$material}", 'Save or cancel your changes to this service first.');

            return;
        }

        $this->asksAboutSeries($plan, $kind->planAttributes(null, null, null));
    }

    public function giveDates(int $seriesId): void
    {
        $this->closeSeries();
        $this->datingSeriesId = $seriesId;
    }

    public function undoMove(int $operationId): void
    {
        $this->closeSeries();
        $this->undoingId = $operationId;
    }

    /** Back to where it was opened from, with nothing saved. */
    public function cancelMove(): void
    {
        $plan = RotaServicePlan::query()->find($this->pendingEdit['planId'] ?? null);

        if ($plan !== null && $plan->version !== $this->openedVersion) {
            $this->changedElsewhere = true;
        }

        $this->reset('pendingEdit', 'datingSeriesId', 'undoingId');
    }

    /** @param  int|null  $operationId  Null when nothing is left to undo */
    #[On('rota-moved')]
    public function moveSaved(?int $operationId = null): void
    {
        $this->reset('pendingEdit', 'datingSeriesId', 'undoingId');
        $this->closeEditor();
        $this->lastMoveId = $operationId;
    }

    /** @param  array<string, mixed>  $edit */
    private function asksAboutSeries(RotaServicePlan $plan, array $edit): bool
    {
        // One that somebody else has changed is refused as it is saved.
        if ($plan->version !== $this->openedVersion || (new RotaMoveRequest($plan->id, $plan->version, $edit))->preview()->series === []) {
            return false;
        }

        $this->pendingEdit = ['planId' => $plan->id, 'version' => $plan->version, 'edit' => $edit];

        return true;
    }

    /** @return array{isMoving: bool, lastMove: RotaOperation|null, openSeriesMove: RotaOperation|null} */
    private function moveViewData(): array
    {
        $open = $this->openSeriesId === null ? null : RotaSeries::query()->find($this->openSeriesId);

        return [
            'isMoving' => $this->pendingEdit !== null,
            'lastMove' => $this->lastMoveId === null ? null : RotaOperation::query()->whereDoesntHave('undoneBy')->find($this->lastMoveId),
            'openSeriesMove' => $open === null ? null : RotaOperation::lastMoveOf($open),
        ];
    }
}
