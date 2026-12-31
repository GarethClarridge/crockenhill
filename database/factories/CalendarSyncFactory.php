<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\CalendarSync;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CalendarSync>
 */
class CalendarSyncFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'synced_at' => now(),
            'skipped_dates' => [],
        ];
    }
}
