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

    public function test_an_admin_chooses_a_school_term_and_edits_a_holiday_sunday_in_the_next_one(): void
    {
        app(AddRotaSundays::class)->execute(RotaDateRange::term('summer-2027'));
        $plan = RotaServicePlan::forService('2027-05-30', SermonService::Morning);
        $plan?->sunday->update(['notes' => 'Church lunch']);
        $label = 'Half term, bank holiday weekend';
        $row = fn (string $layout): string => "[data-rota-{$layout}] [wire\\:key$='-{$plan?->rota_sunday_id}']";

        $this->browse(function (Browser $browser) use ($plan, $label, $row): void {
            $browser->loginAs(User::factory()->crockenhillAdmin()->create())
                ->visit('/admin/rota')
                ->waitForText('Choose dates')
                ->press('Choose dates')
                ->waitFor('#chosenTerm')
                ->select('#chosenTerm', 'spring-2027')
                ->waitUntil("location.search === '?dates=spring-2027'")
                ->waitForText('Spring 2027: 3 January to 4 April 2027')
                ->click("button[wire\\:click='nextDates']")
                ->waitUntil("location.search === '?dates=summer-2027'")
                ->waitForText('Summer 2027: 11 April to 22 August 2027')
                ->assertSelected('#chosenTerm', 'summer-2027')
                ->assertScript("return document.querySelectorAll('[data-rota-table] tbody tr').length", 20)
                ->assertSeeIn($row('table'), $label)
                ->assertSeeIn($row('table'), 'Church lunch')
                ->click("[data-rota-table] button[wire\\:click='editService({$plan?->id})']")
                ->waitFor('[data-rota-editor]')
                ->type('#serviceForm-visitingPreacher', 'Vic Visitor')
                ->press('Save')
                ->waitUntilMissing('[data-rota-editor]')
                ->waitForTextIn($row('table'), 'Vic Visitor')
                ->assertSeeIn($row('table'), $label)
                ->assertScript('return location.search', '?dates=summer-2027')
                ->tap(fn (Browser $browser) => $this->emulateMedia($browser, 'print'))
                ->assertSeeIn($row('table'), $label)
                ->assertMissing('#chosenTerm')
                ->tap(fn (Browser $browser) => $this->emulateMedia($browser, ''))
                ->resize(390, 844)
                ->waitFor($row('cards'))
                ->scrollIntoView($row('cards'))
                ->assertSeeIn($row('cards'), $label)
                ->assertScript('return document.documentElement.scrollWidth <= window.innerWidth')
                ->refresh()
                ->waitForText('Summer 2027: 11 April to 22 August 2027')
                ->resize(1920, 1080);
        });

        $this->assertSame('Vic Visitor', $plan?->refresh()->preacher_name);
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
                ->visit('/admin/rota?dates='.$plan->sunday->date->year)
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

    public function test_an_admin_previews_cancels_and_saves_a_short_series_and_opens_it_again(): void
    {
        $sundays = RotaDateRange::upcoming()->fromToday()?->sundays() ?? [];
        app(AddRotaSundays::class)->execute(RotaDateRange::between($sundays[0], $sundays[4]));
        [$first, $second, $third, $fourth] = array_map(fn (string $date): ?RotaServicePlan => RotaServicePlan::forService($date, SermonService::Morning), array_slice($sundays, 0, 4));
        $first?->update(['childrens_talk_speaker' => 'Tam Talker']);
        $second?->update(['has_childrens_talk' => false]);
        $day = fn (int $sunday): string => CarbonImmutable::parse($sundays[$sunday])->format('j F Y');

        $this->browse(function (Browser $browser) use ($first, $sundays, $day): void {
            $edit = "[data-rota-cards] button[wire\\:click='editService({$first?->id})']";
            $plan = "[data-rota-slot-series=childrens_talk] button[wire\\:click=\"planSeries('childrens_talk')\"]";
            $form = '[data-rota-plan-series=form]';
            $preview = '[data-rota-plan-series=preview]';
            $third = "{$preview} button[wire\\:click=\"toggleSunday('{$sundays[2]}')\"]";
            $open = fn (Browser $browser): Browser => $browser->waitFor($edit)->click($edit)->waitFor($plan)->click($plan)
                ->waitFor($form)->waitUntilMissing('[data-rota-editor]')
                ->assertSelected('#form-firstSunday', $sundays[0])
                ->type('#form-name', 'Kings')
                ->type('#form-titles', "Saul\nDavid")
                ->press('Preview')
                ->waitFor($preview)
                ->assertSeeIn($preview, "{$day(1)}\nPassed over: No children’s talk this morning")
                ->assertScript('return document.querySelector("[data-rota-plan-series] form").scrollWidth <= window.innerWidth');

            $browser->loginAs(User::factory()->crockenhillAdmin()->create())->resize(390, 844)->visit('/admin/rota');
            $open($browser)
                ->assertSeeIn($preview, 'Saul, Tam Talker')
                ->press('Cancel')
                ->waitUntilMissing($preview)
                ->assertMissing('[data-rota-waiting]')
                ->assertDontSee('Saul');
            $this->assertDatabaseCount('rota_series', 0);

            $open($browser)
                // By keyboard: leave the third Sunday out, use it again, then leave it out.
                ->waitUntil("document.activeElement?.closest('[data-rota-plan-series=preview]') !== null");
            foreach (['Left out by you', 'David', 'Left out by you'] as $shown) {
                $browser->keys($third, WebDriverKeys::ENTER)
                    ->waitForTextIn("{$preview} li:nth-child(3)", $shown)
                    ->waitUntil("document.activeElement?.getAttribute('wire:click') === \"toggleSunday('{$sundays[2]}')\"");
            }
            $browser->assertSeeIn("{$preview} li:nth-child(4)", 'David')
                ->press('Save this series')
                ->waitUntilMissing($preview)
                ->waitForTextIn('[data-rota-cards]', 'Tam Talker · Kings · Saul')
                ->assertMissing('[data-rota-waiting]')
                ->assertSeeIn('[data-rota-cards]', 'Kings · David')
                ->click($edit)
                ->waitForText('This is part of the series “Kings”, 1 of 2.')
                ->press('Show the series')
                ->waitFor('[data-rota-series]')
                ->assertSeeIn('[data-rota-series] li:nth-child(1)', $day(0))
                ->assertSeeIn('[data-rota-series] li:nth-child(2)', $day(3))
                ->assertSeeIn('[data-rota-series]', "Left out on purpose: {$day(2)}")
                ->keys('', WebDriverKeys::ESCAPE)
                ->waitUntilMissing('[data-rota-series]')
                ->resize(1920, 1080);
        });

        $this->assertSame(['Saul', null, null, 'David'], array_map(fn (?RotaServicePlan $plan): ?string => $plan?->refresh()->childrens_talk_subject, [$first, $second, $third, $fourth]));
        $this->assertSame('Tam Talker', $first?->childrens_talk_speaker);
    }

    public function test_an_admin_plans_sermons_with_passages_on_a_wide_screen_and_replaces_one(): void
    {
        $sundays = RotaDateRange::upcoming()->fromToday()?->sundays() ?? [];
        app(AddRotaSundays::class)->execute(RotaDateRange::between($sundays[0], $sundays[1]));
        $evening = RotaServicePlan::forService($sundays[0], SermonService::Evening);

        $this->browse(function (Browser $browser) use ($evening): void {
            $edit = "[data-rota-table] button[wire\\:click='editService({$evening?->id})']";
            $browser->loginAs(User::factory()->crockenhillAdmin()->create())
                ->resize(1366, 900)
                ->visit('/admin/rota')
                ->waitFor($edit)
                ->click($edit)
                ->waitFor('[data-rota-slot-series=sermon] button')
                ->click('[data-rota-slot-series=sermon] button')
                ->waitFor('#form-passages')
                ->keys('', WebDriverKeys::ESCAPE)
                ->waitUntilMissing('#form-passages')
                ->click($edit)
                ->waitFor('[data-rota-slot-series=sermon] button')
                ->click('[data-rota-slot-series=sermon] button')
                ->waitFor('#form-passages')
                ->assertSelected('#form-service', 'evening')
                ->type('#form-name', 'Mark')
                ->type('#form-titles', "The beginning\nFishermen\nA busy day")
                ->type('#form-passages', "Mark 1:1-13\nnowhere")
                ->press('Preview')
                ->waitForText('“nowhere” for “Fishermen” is not a Bible reference.')
                ->type('#form-passages', "Mark 1:1-13\nMark 1:14-20")
                ->press('Preview')
                ->waitForText('1 with no date yet')
                ->assertSee('Fishermen · Mark 1:14-20')
                ->press('Save this series')
                ->waitForTextIn('[data-rota-waiting]', '“Mark” (Sermons, evening): A busy day')
                ->assertSeeIn('[data-rota-table]', 'Mark · The beginning')
                ->click($edit)
                ->waitFor('#serviceForm-sermonTitle')
                ->type('#serviceForm-sermonTitle', 'Carol service')
                ->keys('#serviceForm-sermonSeries', [WebDriverKeys::CONTROL, 'a'], WebDriverKeys::BACKSPACE)
                ->keys('#serviceForm-passage', [WebDriverKeys::CONTROL, 'a'], WebDriverKeys::BACKSPACE)
                ->press('Save')
                ->waitFor('[data-rota-move=preview]')
                ->radio('choices-sermon', 'hold')
                ->waitForTextIn('[data-rota-move=preview]', '1 has no date')
                ->press('Save all of this')
                ->waitForTextIn('[data-rota-waiting]', 'The beginning · Mark 1:1-13, A busy day')
                ->assertSeeIn('[data-rota-table]', 'Carol service')
                ->assertSeeIn('[data-rota-table]', 'Mark · Fishermen')
                ->tap(fn (Browser $browser) => $this->emulateMedia($browser, 'print'))
                ->assertMissing('[data-rota-waiting]')
                ->assertSee('Mark · Fishermen')
                ->tap(fn (Browser $browser) => $this->emulateMedia($browser, ''))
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

    private function emulateMedia(Browser $browser, string $media): void
    {
        $browser->driver->executeCustomCommand('/session/:sessionId/goog/cdp/execute', 'POST', [
            'cmd' => 'Emulation.setEmulatedMedia', 'params' => ['media' => $media],
        ]);
    }
}
