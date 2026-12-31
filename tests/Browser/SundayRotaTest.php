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

    public function test_a_phone_shows_who_does_a_duty_as_usual_and_names_somebody_else(): void
    {
        $coming = CarbonImmutable::now('Europe/London')->next(CarbonImmutable::SUNDAY);
        $listed = Preacher::factory()->create(['name' => 'Pru Listed']);
        $plan = RotaServicePlan::factory()->evening()->on($coming->toDateString())->create(['leader' => 'Lee Leader']);

        $this->browse(function (Browser $browser) use ($listed, $plan): void {
            $edit = "[data-rota-cards] button[wire\\:click='editService({$plan->id})']";
            $reader = '[data-rota-usual="reader"]';
            $prayer = '[data-rota-usual="communion_prayer"]';
            $browser->loginAs(User::factory()->crockenhillAdmin()->create())
                ->resize(390, 844)
                ->visit('/admin/rota')
                ->waitFor($edit)
                ->click($edit)
                ->waitForTextIn($reader, 'Lee Leader (leading the service)')
                ->assertMissing('#serviceForm-reader')
                ->select('#serviceForm-leaderId', (string) $listed->id)
                ->waitForTextIn($reader, 'Pru Listed (leading the service)')
                ->check('#needs-cover-leader')
                ->waitForTextIn($reader, 'Whoever is leading the service (needs cover)')
                ->uncheck('#needs-cover-leader')
                ->waitForTextIn($reader, 'Pru Listed (leading the service)')
                ->check('#serviceForm-communion')
                ->waitForTextIn($prayer, 'Whoever is leading communion (nobody yet)')
                ->type('#serviceForm-communionLeader', 'Lou Table')
                ->keys('#serviceForm-communionLeader', WebDriverKeys::TAB)
                ->waitForTextIn($prayer, 'Lou Table (leading communion)')
                ->waitForTextIn('[data-rota-usual="communion_distribution"]', 'Lou Table (leading communion)')
                // By keyboard: name somebody else, go back, then name somebody again.
                ->keys("{$reader} button[x-ref=choose]", WebDriverKeys::ENTER)
                ->waitUntil("document.activeElement.id === 'serviceForm-reader'")
                ->keys('#serviceForm-reader', 'Rae')
                ->clear('#serviceForm-reader')
                ->assertVisible('#serviceForm-reader')
                ->keys('#serviceForm-reader', 'Rae Reader', WebDriverKeys::TAB)
                ->waitForTextIn($reader, 'Usually: Pru Listed (leading the service)')
                ->assertScript('return document.querySelector("[data-rota-editor] form").scrollWidth <= window.innerWidth')
                ->click("{$prayer} button[x-ref=choose]")
                ->waitFor('#serviceForm-communionPrayer')
                ->type('#serviceForm-communionPrayer', 'Perry Prayer')
                ->press('Save')
                ->waitUntilMissing('[data-rota-editor]')
                ->waitForText('Rae Reader');
        });
        $this->assertSame(['Rae Reader', 'Perry Prayer', null], [$plan->refresh()->reader, $plan->communion_prayer, $plan->communion_distribution]);

        $this->browse(function (Browser $browser) use ($plan): void {
            $browser->resize(1366, 900)
                ->click("[data-rota-table] button[wire\\:click='editService({$plan->id})']")
                ->waitFor('#serviceForm-reader')
                ->assertInputValue('#serviceForm-reader', 'Rae Reader')
                ->click('[data-rota-usual="reader"] button:not([x-ref=choose])')
                ->waitUntilMissing('#serviceForm-reader')
                ->waitUntil("document.activeElement.getAttribute('x-ref') === 'choose'")
                ->assertSeeIn('[data-rota-usual="reader"]', 'Pru Listed (leading the service)')
                ->press('Save')
                ->waitUntilMissing('[data-rota-editor]')
                ->waitUntilMissingText('Rae Reader')
                ->tap(fn (Browser $browser) => $this->emulateMedia($browser, 'print'))
                ->assertSee('Where nobody else is named, the leader also reads the Bible')
                ->assertDontSee('Only show gaps')
                ->tap(fn (Browser $browser) => $this->emulateMedia($browser, ''))
                ->resize(1920, 1080);
        });
        $this->assertNull($plan->refresh()->reader);
        $this->assertSame(3, $plan->version);
    }

    public function test_a_phone_switches_a_morning_slot_off_and_on_again(): void
    {
        $coming = CarbonImmutable::now('Europe/London')->next(CarbonImmutable::SUNDAY);
        $plan = RotaServicePlan::factory()->on($coming->toDateString())->create([
            'childrens_talk_speaker' => 'Tam Talker', 'mission_partner' => 'Example Mission', 'needs_cover' => ['childrens_talk'],
        ]);

        $this->browse(function (Browser $browser) use ($plan): void {
            $edit = "[data-rota-cards] button[wire\\:click='editService({$plan->id})']";
            $browser->loginAs(User::factory()->crockenhillAdmin()->create())
                ->resize(390, 844)
                ->visit('/admin/rota?year='.$plan->sunday->date->year)
                ->waitForText('Tam Talker')
                ->click($edit)
                ->waitFor('#serviceForm-childrensTalkSpeaker')
                ->assertVisible('#needs-cover-childrens_talk')
                ->keys('#serviceForm-hasChildrensTalk', WebDriverKeys::SPACE)
                ->waitUntilMissing('#serviceForm-childrensTalkSpeaker')
                ->assertMissing('#needs-cover-childrens_talk')
                ->assertVisible('#serviceForm-missionPartner')
                ->assertSee('Partner organisation')
                ->assertScript('return document.querySelector("[data-rota-editor] form").scrollWidth <= window.innerWidth')
                ->press('Save')
                ->waitUntilMissing('[data-rota-editor]')
                ->waitUntilMissingText('Tam Talker')
                ->assertSeeIn('[data-rota-cards]', 'None this morning')
                ->assertSeeIn('[data-rota-cards]', 'Example Mission')
                ->click($edit)
                ->waitFor('#serviceForm-hasChildrensTalk')
                ->assertNotChecked('#serviceForm-hasChildrensTalk')
                ->assertMissing('#serviceForm-childrensTalkSpeaker')
                ->check('#serviceForm-hasChildrensTalk')
                ->waitFor('#serviceForm-childrensTalkSpeaker')
                ->assertInputValue('#serviceForm-childrensTalkSpeaker', 'Tam Talker')
                ->assertNotChecked('#needs-cover-childrens_talk')
                ->press('Save')
                ->waitUntilMissing('[data-rota-editor]')
                ->waitForText('Tam Talker')
                ->assertDontSee('None this morning')
                ->resize(1920, 1080);
        });

        $this->assertSame([true, [], 3], [$plan->refresh()->has_childrens_talk, $plan->needs_cover, $plan->version]);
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

    private function emulateMedia(Browser $browser, string $media): void
    {
        $browser->driver->executeCustomCommand('/session/:sessionId/goog/cdp/execute', 'POST', [
            'cmd' => 'Emulation.setEmulatedMedia', 'params' => ['media' => $media],
        ]);
    }
}
