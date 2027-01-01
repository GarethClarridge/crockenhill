<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\RotaSunday;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Carbon;

/**
 * @extends Factory<RotaSunday>
 */
class RotaSundayFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'date' => Carbon::parse('2027-01-03')->addWeeks($this->faker->unique()->numberBetween(0, 500))->toDateString(),
        ];
    }
}
