<?php

declare(strict_types=1);

namespace Tests\Feature\DataIntegrity;

use App\Actions\AddRotaYear;
use App\Enums\SermonService;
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

    #[Test]
    public function the_2027_document_is_loaded_once_and_keeps_what_is_already_there(): void
    {
        RotaServicePlan::factory()->on('2027-01-10')->create(['leader' => 'Already here']);
        $migration = require database_path('migrations/2026_12_30_130000_add_2027_to_the_sunday_rota.php');

        $migration->up();
        $migration->up();

        $this->assertSame(AddRotaYear::sundaysIn(2027), RotaSunday::query()->orderBy('date')->get()->map(fn (RotaSunday $sunday): string => $sunday->date->toDateString())->all());
        $this->assertSame(104, RotaServicePlan::query()->count());
        $this->assertSame('Already here', RotaServicePlan::forService('2027-01-10', SermonService::Morning)?->leader);
        $this->assertSame('Not held here · 5 Churches', RotaServicePlan::forService('2027-02-28', SermonService::Evening)?->notHeldLabel());
        $this->assertSame(2, RotaServicePlan::query()->where('not_held_here', true)->count());
        $this->assertSame(['leader', 'preacher'], RotaServicePlan::forService('2027-08-15', SermonService::Morning)?->needs_cover);
        $this->assertSame([], RotaServicePlan::forService('2027-08-15', SermonService::Evening)?->needs_cover);
        $this->assertSame(['Motto Text', 'Easter Sunday'], RotaSunday::query()->whereNotNull('notes')->orderBy('date')->pluck('notes')->all());
    }
}
