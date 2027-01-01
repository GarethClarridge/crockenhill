<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\RotaSeries;
use App\Models\RotaSeriesItem;
use App\Models\RotaServicePlan;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<RotaSeriesItem>
 */
class RotaSeriesItemFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'rota_series_id' => RotaSeries::factory(),
            'material' => fn (array $attributes) => RotaSeries::query()->findOrFail($attributes['rota_series_id'])->material,
            'position' => fn (array $attributes): int => (int) RotaSeriesItem::query()->where('rota_series_id', $attributes['rota_series_id'])->max('position') + 1,
            'title' => 'Genesis',
        ];
    }

    /** On a service, which then holds the item's words. */
    public function on(RotaServicePlan $plan): static
    {
        return $this->state(['rota_service_plan_id' => $plan->id, 'title' => null, 'passage' => null]);
    }
}
