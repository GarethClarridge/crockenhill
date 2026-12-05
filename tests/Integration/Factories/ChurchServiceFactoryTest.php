<?php

declare(strict_types=1);

namespace Tests\Integration\Factories;

use App\Models\ChurchService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ChurchServiceFactoryTest extends TestCase
{
    use RefreshDatabase;

    /** A date and service are unique together, so two random draws must never share a date. */
    #[Test]
    public function a_repeated_random_draw_does_not_collide(): void
    {
        fake()->seed(5);
        $first = ChurchService::factory()->create();
        fake()->seed(5);
        $second = ChurchService::factory()->create();
        fake()->seed();

        $this->assertNotSame($first->date->toDateString(), $second->date->toDateString());
    }
}
