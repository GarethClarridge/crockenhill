<?php

declare(strict_types=1);

namespace App\Livewire\Admin\Rota\Concerns;

use App\Livewire\Admin\Rota\ManageRota;
use App\Livewire\Admin\Rota\PlanSeries;
use App\Models\RotaSeries;
use App\Models\RotaServicePlan;
use Illuminate\Database\Eloquent\Collection;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;

/**
 * Opens a series from the rota (#1603): {@see PlanSeries} to plan a new one, or the items of a saved one.
 *
 * @phpstan-require-extends ManageRota
 */
trait OpensRotaSeries
{
    /** The service a new series is being planned from, and whether for its talk or its sermon. */
    #[Locked]
    public ?int $planningPlanId = null;

    #[Locked]
    public string $planningMaterial = '';

    #[Locked]
    public ?int $openSeriesId = null;

    /** From the open service's form. */
    public function planSeries(string $material): void
    {
        $planId = $this->editingServiceId;

        if ($planId !== null && $this->leaveEditor($material)) {
            $this->planningPlanId = $planId;
            $this->planningMaterial = $material;
        }
    }

    public function showSeries(int $id): void
    {
        $series = RotaSeries::query()->find($id);

        if ($series !== null && $this->leaveEditor($series->material->value)) {
            $this->openSeriesId = $series->id;
        }
    }

    #[On('rota-series-closed')]
    public function closeSeries(): void
    {
        $this->reset('planningPlanId', 'planningMaterial', 'openSeriesId');
    }

    /** Closes the service's form, unless that would lose something typed in it. */
    private function leaveEditor(string $material): bool
    {
        $plan = RotaServicePlan::query()->find($this->editingServiceId);

        if ($plan !== null && ! $this->serviceForm->matches($plan)) {
            $this->addError("series-{$material}", 'Save or cancel your changes to this service first.');

            return false;
        }

        $this->closeEditor();
        $this->closeSeries();

        return true;
    }

    /** @return array{planningPlan: RotaServicePlan|null, openSeries: RotaSeries|null, waitingSeries: Collection<int, RotaSeries>} */
    private function seriesViewData(): array
    {
        return [
            'planningPlan' => $this->planningPlanId === null ? null : RotaServicePlan::query()->with('sunday')->find($this->planningPlanId),
            'openSeries' => $this->openSeriesId === null ? null : RotaSeries::query()->with('items.plan.sunday')->find($this->openSeriesId),
            // Whatever dates are shown, so that nothing planned is out of sight.
            'waitingSeries' => RotaSeries::query()
                ->whereHas('items', fn ($query) => $query->whereNull('rota_service_plan_id'))
                ->with(['items' => fn ($query) => $query->whereNull('rota_service_plan_id')])
                ->orderBy('id')
                ->get(),
        ];
    }
}
