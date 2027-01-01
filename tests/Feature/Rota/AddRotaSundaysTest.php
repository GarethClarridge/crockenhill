<?php

declare(strict_types=1);

namespace Tests\Feature\Rota;

use App\Data\RotaDateRange;
use App\Models\RotaChange;
use App\Models\RotaServicePlan;
use App\Models\RotaSunday;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Keeping the rota filled in ahead (#1598).
 */
class AddRotaSundaysTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function the_daily_command_fills_in_from_last_sunday_to_the_end_of_next_year(): void
    {
        $this->travelTo('2026-12-31 23:30:00');

        $this->artisan('rota:add-sundays')->expectsOutputToContain('27 December 2026 to 31 December 2027')->assertSuccessful();
        $this->assertSame(['2026-12-27', ...RotaDateRange::year(2027)->sundays()], $this->dates());
        $this->assertDatabaseCount('rota_service_plans', 2 * 53);

        // Later in the year, everything between the usual view and next year is there too.
        $this->travelTo('2027-02-10 12:00:00');
        RotaSunday::query()->delete();
        $this->artisan('rota:add-sundays')->assertSuccessful();
        $this->assertSame([
            ...array_filter(RotaDateRange::year(2027)->sundays(), static fn (string $date): bool => $date >= '2027-02-07'),
            ...RotaDateRange::year(2028)->sundays(),
        ], $this->dates());
    }

    #[Test]
    public function repeating_it_changes_nothing_that_is_there_and_adds_a_service_a_sunday_lacks(): void
    {
        $this->travelTo('2026-12-31 12:00:00');
        $plan = RotaServicePlan::factory()->on('2027-01-17')->create(['leader' => 'Lee Leader', 'communion' => false, 'needs_cover' => ['reader']]);
        $away = RotaServicePlan::factory()->on('2027-01-24')->evening()->create(['not_held_here' => true, 'not_held_reason' => '5 Churches']);
        $plan->sunday->update(['notes' => 'Motto text']);
        DB::table('rota_service_plans')->where('id', $plan->id)->update(['version' => 7]);
        RotaChange::query()->create([...$plan->changeKeys(), 'user_name' => 'Ann Admin', 'changes' => [['field' => 'Leader', 'from' => null, 'to' => 'Lee Leader']]]);
        $kept = fn (): array => [
            DB::table('rota_service_plans')->whereIn('id', [$plan->id, $away->id])->orderBy('id')->get()->all(),
            DB::table('rota_sundays')->whereIn('id', [$plan->rota_sunday_id, $away->rota_sunday_id])->orderBy('id')->get()->all(),
            DB::table('rota_changes')->get()->all(),
        ];
        $before = $kept();

        $this->travel(1)->hours();
        $this->artisan('rota:add-sundays')->assertSuccessful();
        $everything = [DB::table('rota_sundays')->get()->all(), DB::table('rota_service_plans')->get()->all()];
        $this->travel(1)->hours();
        $this->artisan('rota:add-sundays')->expectsOutputToContain('Sundays added to the rota: 0.')->assertSuccessful();

        $this->assertEquals($before, $kept());
        $this->assertCount(2, $plan->sunday->servicePlans()->get());
        $this->assertCount(2, $away->sunday->servicePlans()->get());
        $this->assertEquals($everything, [DB::table('rota_sundays')->get()->all(), DB::table('rota_service_plans')->get()->all()]);
        $this->assertDatabaseCount('church_services', 0);
    }

    /** @return list<string> */
    private function dates(): array
    {
        return array_values(RotaSunday::query()->orderBy('date')->get()->map(fn (RotaSunday $sunday): string => $sunday->date->toDateString())->all());
    }
}
