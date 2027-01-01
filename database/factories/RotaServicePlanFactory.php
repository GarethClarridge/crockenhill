<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\SermonService;
use App\Models\RotaServicePlan;
use App\Models\RotaSunday;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<RotaServicePlan>
 */
class RotaServicePlanFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'rota_sunday_id' => RotaSunday::factory(),
            'service' => SermonService::Morning,
        ];
    }

    public function evening(): static
    {
        return $this->state(['service' => SermonService::Evening]);
    }

    /** On this date, sharing the Sunday with any plan already there. */
    public function on(string $date): static
    {
        return $this->state(fn (): array => [
            'rota_sunday_id' => RotaSunday::query()->whereDate('date', $date)->first() ?? RotaSunday::factory()->state(['date' => $date]),
        ]);
    }
}
