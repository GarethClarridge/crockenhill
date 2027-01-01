<?php

declare(strict_types=1);

namespace Tests\Browser;

use App\Actions\AddRotaSundays;
use App\Data\RotaDateRange;
use App\Enums\SermonService;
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

        $this->browse(function (Browser $browser) use ($admin, $leader, $plan): void {
            $browser->loginAs($admin)
                ->visit('/church/members')
                ->clickLink('Sunday rota')
                ->waitForLocation('/admin/rota')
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

    public function test_an_admin_plans_across_new_year_with_chosen_dates(): void
    {
        $year = RotaDateRange::today()->year + 1;
        app(AddRotaSundays::class)->execute(RotaDateRange::between("{$year}-12-01", ($year + 1).'-01-31'));
        $december = RotaDateRange::between("{$year}-12-20", "{$year}-12-26")->sundays()[0];
        $january = RotaDateRange::between(($year + 1).'-01-02', ($year + 1).'-01-08')->sundays()[0];
        RotaServicePlan::query()->update(['leader' => 'Fay Full', 'preacher_name' => 'Pat Preacher']);
        $inDecember = RotaServicePlan::forService($december, SermonService::Morning);
        $inJanuary = RotaServicePlan::forService($january, SermonService::Evening);
        $inDecember?->update(['leader' => 'Dee December', 'preacher_name' => null]);
        $inJanuary?->update(['leader' => 'Jan January', 'preacher_name' => null]);
        $chosen = "dates={$year}-12-01_".($year + 1).'-01-31';
        $rows = "return document.querySelectorAll('[data-rota-table] tbody tr').length";
        $sundays = count(RotaDateRange::between("{$year}-12-01", ($year + 1).'-01-31')->sundays());

        $this->browse(function (Browser $browser) use ($year, $chosen, $rows, $sundays, $inDecember, $inJanuary): void {
            $address = fn (string $query): string => 'location.search.slice(1) === '.json_encode($query);

            $browser->loginAs(User::factory()->crockenhillAdmin()->create())
                ->visit('/admin/rota')
                ->waitForText(RotaDateRange::upcoming()->inWords())
                ->assertMissing('#rota-choose-dates')
                ->click("button[wire\\:click='nextDates']")
                ->waitForText(RotaDateRange::upcoming()->next()?->inWords() ?? '')
                // The button keeps the focus, so it can be pressed again from the keyboard.
                ->waitUntil("document.activeElement?.getAttribute('wire:click') === 'nextDates'")
                ->press('This Sunday')
                ->waitForText(RotaDateRange::upcoming()->inWords())
                ->press('Choose dates')
                ->waitFor('#rota-choose-dates')
                ->select('#chosenYear', (string) $year)
                ->waitUntil($address("dates={$year}"))
                ->waitForText("1 January to 31 December {$year}")
                ->script("const set = (id, value) => { const box = document.getElementById(id); box.value = value; box.dispatchEvent(new Event('input', { bubbles: true })); };
                    set('chosenFrom', '{$year}-12-01'); set('chosenTo', '{$year}-11-30');");
            $browser->press('Show these dates')
                ->waitForText('The last date is before the first.')
                ->assertSee("1 January to 31 December {$year}")
                ->script("const box = document.getElementById('chosenTo'); box.value = '".($year + 1)."-01-31'; box.dispatchEvent(new Event('input', { bubbles: true }));");
            $browser->press('Show these dates')
                ->waitUntil($address($chosen))
                ->waitForText('Jan January')
                ->assertDontSee('The last date is before the first.')
                ->assertSee('Dee December')
                ->assertScript($rows, $sundays)
                ->check('#gaps')
                ->waitUntil($address("{$chosen}&gaps=true"))
                ->waitUntil(str_replace('return ', '', $rows).' === 2')
                ->assertSee('Dee December');

            foreach ([[$inDecember, 'Dan Done'], [$inJanuary, 'Jo Done']] as [$plan, $name]) {
                $browser->click("[data-rota-table] button[wire\\:click='editService({$plan?->id})']")
                    ->waitFor('[data-rota-editor]')
                    ->type('#serviceForm-visitingPreacher', $name)
                    ->press('Save')
                    ->waitUntilMissing('[data-rota-editor]');
            }

            $browser->waitForText('No gaps, 1 December')
                ->uncheck('#gaps')
                ->waitForText('Jo Done')
                ->assertSee('Dan Done')
                ->press('This Sunday')
                ->waitUntil($address(''))
                ->waitForText(RotaDateRange::upcoming()->inWords())
                ->back()
                ->waitUntil($address($chosen))
                ->waitForText('Jo Done')
                ->assertInputValue('#chosenFrom', "{$year}-12-01")
                ->back()
                ->waitUntilMissingText('Dan Done')
                ->assertChecked('#gaps')
                ->back()
                ->waitForText('Dan Done')
                ->assertNotChecked('#gaps')
                ->back()
                ->waitUntil($address("dates={$year}"))
                ->waitForText("1 January to 31 December {$year}")
                ->assertSelected('#chosenYear', (string) $year)
                ->forward()
                ->waitUntil($address($chosen))
                ->waitForText('Jo Done')
                ->refresh()
                ->waitForText('Jo Done')
                ->assertScript($rows, $sundays);
        });

        $this->assertSame(['Dan Done', 'Jo Done'], [$inDecember?->refresh()->preacher_name, $inJanuary?->refresh()->preacher_name]);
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
        app(AddRotaSundays::class)->execute(RotaDateRange::upcoming());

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
