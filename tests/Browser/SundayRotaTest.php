<?php

declare(strict_types=1);

namespace Tests\Browser;

use App\Actions\AddRotaYear;
use App\Models\CalendarEvent;
use App\Models\Meeting;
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
        // The calendar has the service with the gap somewhere else, which filling the gap doesn't settle.
        CalendarEvent::factory()->create([
            'meeting_slug' => Meeting::factory()->create(['slug' => 'sunday-mornings'])->slug,
            'title' => 'Morning service',
            'location' => 'Another Church',
            'start_datetime' => $gap->setTime(10, 30),
            'end_datetime' => $gap->setTime(11, 45),
        ]);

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
                ->waitForText('No gaps in the services added so far')
                ->assertDontSee('Vic Visitor')
                ->assertSee('The calendar has this service at Another Church.')
                ->press('Show this Sunday')
                ->waitForText('Vic Visitor')
                ->waitUntil("document.activeElement?.closest('[data-rota-table]') !== null && document.activeElement.matches('tr')")
                ->assertDontSee('Show this Sunday')
                ->assertDontSee('Fay Full')
                ->uncheck('#gaps')
                ->waitForText('Fay Full')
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

    public function test_a_phone_shows_a_sunday_the_gaps_filter_hides_from_its_calendar_warning(): void
    {
        $coming = CarbonImmutable::now('Europe/London')->next(CarbonImmutable::SUNDAY);
        $plan = RotaServicePlan::factory()->on($coming->toDateString())->create(['leader' => 'Fay Full', 'preacher_name' => 'Pat Preacher']);
        CalendarEvent::factory()->create([
            'meeting_slug' => Meeting::factory()->create(['slug' => 'sunday-mornings'])->slug,
            'title' => 'Morning service',
            'location' => 'Another Church',
            'start_datetime' => $coming->setTime(10, 30),
            'end_datetime' => $coming->setTime(11, 45),
        ]);

        $this->browse(function (Browser $browser) use ($plan): void {
            $browser->loginAs(User::factory()->crockenhillAdmin()->create())
                ->resize(390, 844)
                ->visit('/admin/rota?gaps=1')
                ->waitForText('No gaps in the services added so far')
                ->assertDontSee('Fay Full')
                ->press('Show this Sunday')
                ->waitForText('Fay Full')
                ->waitUntil("document.activeElement?.closest('[data-rota-cards]') !== null")
                ->assertScript('return document.documentElement.scrollWidth <= window.innerWidth')
                ->click("[data-rota-cards] button[wire\\:click='editService({$plan->id})']")
                ->waitFor('[data-rota-editor]')
                ->keys('', WebDriverKeys::ESCAPE)
                ->waitUntilMissing('[data-rota-editor]')
                ->assertSee('Fay Full')
                ->resize(1920, 1080);
        });
    }

    public function test_following_the_link_opens_the_rota_at_its_heading(): void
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
                    ->waitFor("{$layout} li, {$layout} tbody tr")
                    ->pause(500);

                $this->assertSame(0, (int) $browser->script('return window.scrollY')[0], "The page opens at the top in {$layout}.");
            }

            $browser->resize(1920, 1080);
        });
    }
}
