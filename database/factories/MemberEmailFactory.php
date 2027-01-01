<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\MemberEmailSource;
use App\Models\MemberEmail;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<MemberEmail>
 */
class MemberEmailFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'email' => $this->faker->unique()->safeEmail(),
            'source' => MemberEmailSource::ContactList,
        ];
    }

    public function approved(): static
    {
        return $this->state(['source' => MemberEmailSource::Approved]);
    }
}
