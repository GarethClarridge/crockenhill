<?php

declare(strict_types=1);

namespace Tests\Feature\DataIntegrity;

use App\Models\RotaServicePlan;
use App\Models\RotaSunday;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class RotaIntegrityTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function a_date_is_on_the_rota_once(): void
    {
        RotaSunday::factory()->create(['date' => '2027-01-03']);

        $this->expectException(UniqueConstraintViolationException::class);
        RotaSunday::factory()->create(['date' => '2027-01-03']);
    }

    #[Test]
    public function a_sunday_has_each_service_once(): void
    {
        $plan = RotaServicePlan::factory()->create();
        RotaServicePlan::factory()->evening()->create(['rota_sunday_id' => $plan->rota_sunday_id]);

        $this->expectException(UniqueConstraintViolationException::class);
        RotaServicePlan::factory()->create(['rota_sunday_id' => $plan->rota_sunday_id]);
    }
}
