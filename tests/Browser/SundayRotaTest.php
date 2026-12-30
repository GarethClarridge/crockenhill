<?php

declare(strict_types=1);

namespace Tests\Browser;

use App\Actions\AddRotaYear;
use App\Models\Preacher;
use App\Models\RotaServicePlan;
use App\Models\User;
use Carbon\CarbonImmutable;
use Facebook\WebDriver\WebDriverKeys;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Laravel\Dusk\Browser;
use Tests\DuskTestCase;

class SundayRotaTest extends DuskTestCase
{
    use DatabaseTruncation;

    public function test_an_admin_edits_a_service_and_the_gap_closes(): void
    {
        $admin = User::factory()->crockenhillAdmin()->create();
        $gap = CarbonImmutable::now('Europe/London')->next(CarbonImmutable::SUNDAY)->addWeek();
        $full = $gap->addWeek();
        // Two years can meet in this fortnight, and the page shows one at a time.
        if ($full->year !== $gap->year) {
            [$gap, $full] = [$gap->addWeeks(2), $full->addWeeks(2)];
        }
        $leader = Preacher::factory()->create(['name' => 'Pru Listed']);
        $plan = RotaServicePlan::factory()->on($gap->toDateString())->create(['leader' => 'Lee Leader']);
        RotaServicePlan::factory()->on($full->toDateString())->create(['leader' => 'Fay Full', 'preacher_name' => 'Pat Preacher']);

        $this->browse(function (Browser $browser) use ($admin, $gap, $leader, $plan): void {
            $browser->loginAs($admin)
                ->visit('/church/members')
                ->clickLink('Sunday rota')
                ->waitForLocation('/admin/rota')
                ->visit('/admin/rota?year='.$gap->year)
                ->waitForText('Fay Full')
                ->check('#gaps')
                ->waitUntilMissingText('Fay Full')
                ->assertSee('Lee Leader');

            $edit = "[data-rota-table] button[wire\\:click='editService({$plan->id})']";
            $browser->click($edit)
                ->waitFor('[data-rota-editor]')
                ->select('#serviceForm-leaderId', (string) $leader->id)
                ->waitUntilMissing('#serviceForm-leader')
                ->type('#serviceForm-visitingPreacher', 'Vic Visitor')
                ->assertMissing('#serviceForm-communionLeader')
                ->check('#serviceForm-communion')
                ->waitFor('#serviceForm-communionLeader')
                ->type('#serviceForm-communionLeader', 'Lou Table')
                ->press('Save')
                ->waitUntilMissing('[data-rota-editor]')
                ->waitUntilMissingText('Lee Leader')
                ->uncheck('#gaps')
                ->waitForText('Vic Visitor')
                ->click($edit)
                ->waitFor('[data-rota-editor]')
                ->keys('', WebDriverKeys::ESCAPE)
                ->waitUntilMissing('[data-rota-editor]');
        });

        $this->assertSame($leader->id, $plan->refresh()->leader_preacher_id);
        $this->assertSame('Vic Visitor', $plan->refresh()->preacher_name);
        $this->assertSame('Lou Table', $plan->communion_leader);
        $this->assertSame(2, $plan->version);
    }

    public function test_following_the_link_opens_the_rota_at_the_coming_sunday(): void
    {
        $admin = User::factory()->crockenhillAdmin()->create();
        $today = CarbonImmutable::now('Europe/London')->startOfDay();
        $coming = $today->isSunday() ? $today : $today->next(CarbonImmutable::SUNDAY);
        app(AddRotaYear::class)->execute($coming->year);

        $this->browse(function (Browser $browser) use ($admin): void {
            $browser->loginAs($admin);

            foreach (['[data-rota-cards]' => [390, 844], '[data-rota-table]' => [1366, 768]] as $layout => [$width, $height]) {
                $browser->resize($width, $height)
                    ->visit('/church/members')
                    ->clickLink('Sunday rota')
                    ->waitForLocation('/admin/rota')
                    ->waitFor("{$layout} [data-coming]")
                    ->pause(500);

                $top = $browser->script("return document.querySelector('{$layout} [data-coming]').getBoundingClientRect().top")[0];

                // Below the table's headings, which stay at the top of the screen.
                $this->assertEqualsWithDelta(36, $top, 30, "The coming Sunday is at the top of the screen in {$layout}.");
            }

            $browser->resize(1920, 1080);
        });
    }
}
