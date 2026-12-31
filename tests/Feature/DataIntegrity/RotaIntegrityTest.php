<?php

declare(strict_types=1);

namespace Tests\Feature\DataIntegrity;

use App\Data\RotaDateRange;
use App\Enums\SermonService;
use App\Models\RotaChange;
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

        $this->assertSame(RotaDateRange::year(2027)->sundays(), RotaSunday::query()->orderBy('date')->get()->map(fn (RotaSunday $sunday): string => $sunday->date->toDateString())->all());
        $this->assertSame(104, RotaServicePlan::query()->count());
        $this->assertSame('Already here', RotaServicePlan::forService('2027-01-10', SermonService::Morning)?->leader);
        $this->assertSame('No service at Crockenhill · 5 Churches', RotaServicePlan::forService('2027-02-28', SermonService::Evening)?->notHeldLabel());
        $this->assertSame(2, RotaServicePlan::query()->where('not_held_here', true)->count());
        $this->assertSame(['leader', 'preacher'], RotaServicePlan::forService('2027-08-15', SermonService::Morning)?->needs_cover);
        $this->assertSame([], RotaServicePlan::forService('2027-08-15', SermonService::Evening)?->needs_cover);
        $this->assertSame(['Motto Text', 'Easter Sunday'], RotaSunday::query()->whereNotNull('notes')->orderBy('date')->pluck('notes')->all());
    }

    #[Test]
    public function usual_communion_is_planned_except_where_somebody_has_decided(): void
    {
        $evening = RotaServicePlan::factory()->on('2027-01-03')->evening()->create();
        $edited = RotaServicePlan::factory()->on('2027-01-17')->create(['leader' => 'Lee Leader']);
        $decided = RotaServicePlan::factory()->on('2027-02-07')->evening()->create();
        $away = RotaServicePlan::factory()->on('2027-03-07')->evening()->create(['not_held_here' => true]);
        $otherService = RotaServicePlan::factory()->on('2027-01-03')->create();
        $otherWeek = RotaServicePlan::factory()->on('2027-01-10')->evening()->create();
        foreach ([[$edited, 'Leader'], [$decided, 'Communion']] as [$plan, $field]) {
            RotaChange::query()->create([...$plan->changeKeys(), 'user_name' => 'Ann Admin', 'changes' => [['field' => $field, 'from' => null, 'to' => null]]]);
        }
        $migration = require database_path('migrations/2026_12_30_150000_plan_usual_communion_on_the_rota.php');

        $migration->up();
        $migration->up();

        $this->assertEqualsCanonicalizing([$evening->id, $edited->id], RotaServicePlan::query()->where('communion', true)->pluck('id')->all());
        $this->assertSame([2, 2, 1, 1, 1, 1], array_map(
            fn (RotaServicePlan $plan): int => $plan->refresh()->version,
            [$evening, $edited, $decided, $away, $otherService, $otherWeek],
        ));
    }
}
