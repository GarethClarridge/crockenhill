<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\RotaOperationKind;
use App\Models\RotaOperation;
use App\Models\RotaSeries;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<RotaOperation>
 */
class RotaOperationFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'token' => fake()->uuid(),
            'kind' => RotaOperationKind::Move,
            'rota_series_id' => RotaSeries::factory(),
            'description' => 'Moved a series on',
            'user_name' => 'Ann Admin',
        ];
    }
}
