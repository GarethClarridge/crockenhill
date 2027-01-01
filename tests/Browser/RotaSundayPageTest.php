<?php

declare(strict_types=1);

namespace Tests\Browser;

use App\Actions\AddRotaSundays;
use App\Data\RotaDateRange;
use App\Enums\SermonService;
use App\Models\ChurchService;
use App\Models\RotaServicePlan;
use App\Models\User;
use Facebook\WebDriver\WebDriverKeys;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Laravel\Dusk\Browser;
use Tests\DuskTestCase;

/** One Sunday's own page, on the way there from a service or the rota and back (#1602). */
class RotaSundayPageTest extends DuskTestCase
{
    use DatabaseTruncation;

    private const string PAST = '2024-05-12';

    public function test_an_old_service_opens_its_own_sunday_and_service(): void
    {
        app(AddRotaSundays::class)->execute(RotaDateRange::year(2024));
        RotaServicePlan::forService(self::PAST, SermonService::Evening)?->update(['leader' => 'Old Leader']);
        $service = ChurchService::factory()->create(['date' => self::PAST, 'service' => 'evening']);

        $this->browse(function (Browser $browser) use ($service): void {
            $browser->loginAs(User::factory()->crockenhillAdmin()->create())
                ->resize(1366, 768)
                ->visit("/admin/services/{$service->id}")
                ->clickLink('Open this Sunday')
                ->waitForLocation('/admin/rota/'.self::PAST)
                ->waitFor('#evening')
                ->waitUntil("document.activeElement?.id === 'evening'")
                ->assertSeeIn('#evening', 'Old Leader')
                ->assertScript($this->isInView('#evening h2'))
                ->clickLink('Back to the rota')
                ->waitForLocation('/admin/rota')
                ->waitForText('Old Leader')
                ->waitUntil($this->rowHasFocus('[data-rota-table]', self::PAST))
                ->assertQueryStringHas('dates', '2024')
                ->pause(500)
                ->assertScript($this->isInView("[data-rota-table] a[href*='".self::PAST."']"))
                ->resize(1920, 1080);
        });
    }

    public function test_filling_the_gaps_on_one_sunday_comes_back_to_the_same_place_on_the_rota(): void
    {
        [$plan, $address, $date] = $this->rotaWithOneGap();

        $this->browse(function (Browser $browser) use ($address, $date): void {
            $browser->loginAs(User::factory()->crockenhillAdmin()->create())
                ->resize(1366, 768)
                ->visit("/admin/rota?{$address}")
                ->waitForText('Lee Leader')
                ->script("document.querySelector(\"[data-rota-table] a[href*='{$date}']\").focus()");
            // Opened from the keyboard.
            $browser->driver->getKeyboard()->sendKeys(WebDriverKeys::ENTER);
            $browser->waitForLocation("/admin/rota/{$date}")
                ->waitForTextIn('[data-rota-arranging]', 'Preacher (nobody yet)')
                ->press('Edit the morning')
                ->waitFor('[data-rota-editor]')
                ->type('#serviceForm-visitingPreacher', 'Vic Visitor')
                ->press('Save')
                ->waitUntilMissing('[data-rota-editor]')
                ->waitForTextIn('[data-rota-arranging]', 'nobody needs cover')
                ->assertSeeIn('#morning', 'Vic Visitor')
                ->assertDontSee('Edit the morning')
                // Its button has gone, so the focus is on the answer and not lost.
                ->waitUntil("document.activeElement?.id === 'arranging'");

            $this->emulateMedia($browser, 'print');
            $browser->assertSee('What still needs arranging?')
                ->assertSee('Vic Visitor')
                ->assertDontSee('Back to the rota')
                ->assertDontSee('Order of service')
                ->assertMissing('.site-header');
            $this->emulateMedia($browser, '');

            // Filled now, so the filter alone would hide it.
            $browser->clickLink('Back to the rota')
                ->waitForLocation('/admin/rota')
                ->waitForText('Vic Visitor')
                ->waitUntil($this->rowHasFocus('[data-rota-table]', $date))
                ->assertScript("return location.search.includes('{$address}')")
                ->assertChecked('#gaps')
                ->pause(500)
                ->assertScript($this->isInView("[data-rota-table] a[href*='{$date}']"))
                ->assertScript("return document.querySelectorAll('[data-rota-table] tbody tr').length", 1);
        });

        $this->assertSame(['Vic Visitor', 2], [$plan->refresh()->preacher_name, $plan->version]);
    }

    public function test_the_browsers_back_button_brings_the_rota_up_to_date(): void
    {
        [$plan, $address, $date] = $this->rotaWithOneGap();

        $this->browse(function (Browser $browser) use ($plan, $address, $date): void {
            $browser->loginAs(User::factory()->crockenhillAdmin()->create())
                ->resize(1366, 768)
                ->visit('/admin/rota?'.str_replace('&gaps=true', '', $address))
                ->waitForText('Lee Leader')
                ->script("document.querySelector(\"[data-rota-table] a[href*='{$date}']\").scrollIntoView({ block: 'center' })");
            $browser->pause(300)
                ->click("[data-rota-table] a[href*='{$date}']")
                ->waitForLocation("/admin/rota/{$date}")
                ->waitForText('What still needs arranging?');
            $plan->update(['preacher_name' => 'Vic Visitor']);
            $browser->back()
                ->waitForLocation('/admin/rota')
                ->waitForText('Vic Visitor')
                ->assertScript($this->isInView("[data-rota-table] a[href*='{$date}']"))
                ->resize(1920, 1080);
        });
    }

    public function test_a_phone_edits_a_service_and_a_note_on_one_sunday(): void
    {
        [$plan, $address, $date] = $this->rotaWithOneGap();

        $this->browse(function (Browser $browser) use ($address, $date): void {
            $browser->loginAs(User::factory()->crockenhillAdmin()->create())
                ->resize(390, 844)
                ->visit("/admin/rota?{$address}")
                ->waitForText('Lee Leader')
                ->click("[data-rota-cards] a[href*='{$date}']")
                ->waitForLocation("/admin/rota/{$date}")
                ->waitFor('#evening')
                ->assertScript('return document.documentElement.scrollWidth <= window.innerWidth')
                // One above the other, in the order of the day.
                ->assertScript("return document.querySelector('#morning').getBoundingClientRect().bottom <= document.querySelector('#evening').getBoundingClientRect().top")
                ->press('Add a note')
                ->waitFor('#sundayForm-notes')
                ->type('#sundayForm-notes', 'Harvest')
                ->press('Save')
                ->waitUntilMissing('[data-rota-editor]')
                ->waitForText('Harvest')
                ->click('#morning button')
                ->waitFor('[data-rota-editor]')
                ->type('#serviceForm-visitingPreacher', 'Vic Visitor')
                ->press('Save')
                ->waitUntilMissing('[data-rota-editor]')
                ->waitForTextIn('#morning', 'Vic Visitor')
                ->clickLink('Back to the rota')
                ->waitForLocation('/admin/rota')
                ->waitForText('Vic Visitor')
                ->waitUntil($this->rowHasFocus('[data-rota-cards]', $date))
                ->resize(1920, 1080);
        });

        $this->assertSame(['Vic Visitor', 'Harvest'], [$plan->refresh()->preacher_name, $plan->sunday->notes]);
    }

    /** @return array{RotaServicePlan, string, string} The morning with no preacher, the rota's address with only gaps shown, and the date */
    private function rotaWithOneGap(): array
    {
        $year = RotaDateRange::today()->year + 1;
        app(AddRotaSundays::class)->execute(RotaDateRange::year($year));
        RotaServicePlan::query()->update(['leader' => 'Fay Full', 'preacher_name' => 'Pat Preacher']);
        $date = RotaDateRange::between("{$year}-09-01", "{$year}-09-30")->sundays()[1];
        $plan = RotaServicePlan::forService($date, SermonService::Morning);
        $this->assertNotNull($plan);
        $plan->update(['leader' => 'Lee Leader', 'preacher_name' => null]);

        return [$plan, "dates={$year}&gaps=true", $date];
    }

    private function rowHasFocus(string $layout, string $date): string
    {
        return "document.activeElement?.closest('{$layout}') !== null && document.activeElement.querySelector(\"a[href*='{$date}']\") !== null";
    }

    private function isInView(string $selector): string
    {
        return 'return (box => box.top >= 0 && box.bottom <= window.innerHeight)(document.querySelector('.json_encode($selector).').getBoundingClientRect())';
    }

    private function emulateMedia(Browser $browser, string $media): void
    {
        $browser->driver->executeCustomCommand('/session/:sessionId/goog/cdp/execute', 'POST', [
            'cmd' => 'Emulation.setEmulatedMedia', 'params' => ['media' => $media],
        ]);
    }
}
