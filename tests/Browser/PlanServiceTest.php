<?php

declare(strict_types=1);

namespace Tests\Browser;

use App\Models\RotaServiceOrder;
use App\Models\RotaServicePlan;
use App\Models\Song;
use App\Models\User;
use Carbon\CarbonImmutable;
use Facebook\WebDriver\WebDriverKeys;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Laravel\Dusk\Browser;
use Tests\DuskTestCase;

/**
 * Planning a service from the rota and previewing its email (#1587).
 */
class PlanServiceTest extends DuskTestCase
{
    use DatabaseTruncation;

    public function test_an_admin_plans_a_service_from_the_keyboard_and_copies_its_email(): void
    {
        $sunday = CarbonImmutable::now('Europe/London')->next(CarbonImmutable::SUNDAY);
        $plan = RotaServicePlan::factory()->on($sunday->toDateString())->evening()->create(['leader' => 'Lee Leader', 'preacher_name' => 'Pat Preacher', 'passage' => 'John 3:16']);
        Song::factory()->create(['title' => 'Amazing Grace #772', 'canonical_key' => 'amazing grace 772', 'praise_number' => '772']);

        $this->browse(function (Browser $browser) use ($plan, $sunday): void {
            $label = fn (int $place): string => "document.querySelector('[data-service-order] li:nth-child({$place}) p').textContent";

            $browser->loginAs(User::factory()->crockenhillAdmin()->create())
                ->visit('/admin/rota')
                ->waitFor("[data-rota-table] a[href$='/services/{$plan->id}/plan']")
                ->click("[data-rota-table] a[href$='/services/{$plan->id}/plan']")
                ->waitForText('Evening service, '.$sunday->format('j F Y'))
                ->waitForText('John 3:16, read by Lee Leader')
                // The clipboard needs a secure address, which this one is not, so it is stood in for.
                ->script("Object.defineProperty(navigator, 'clipboard', { value: { writeText: (text) => { window.copied = text; return Promise.resolve(); } } });
                    document.querySelector('[data-service-order] li:nth-child(3) [data-move=up]').focus();");

            // Prayer goes from third to first, and stops there with the focus on the button that is left.
            $browser->driver->getKeyboard()->sendKeys(WebDriverKeys::ENTER);
            $browser->waitUntil($label(2).".includes('Prayer')")
                ->waitUntil("document.activeElement.matches('[data-service-order] li:nth-child(2) [data-move=up]')");
            $browser->driver->getKeyboard()->sendKeys(WebDriverKeys::ENTER);
            $browser->waitUntil($label(1).".includes('Prayer')")
                ->waitUntil("document.activeElement.matches('[data-service-order] li:nth-child(1) [data-move=down]')")
                // Typing after a move goes to the item it was typed in.
                ->type('[data-service-order] li:nth-child(1) input', 'for the nations')
                ->type('[data-service-order] li:nth-child(3) input', '772')
                ->waitForText('Praise! 772 Amazing Grace')
                ->press('Praise! 772 Amazing Grace')
                ->waitForText('Choose another')
                ->select('#newKind', 'other')
                ->press('Add')
                ->waitUntil("document.activeElement.matches('[data-service-order] li:last-child input')")
                ->type('[data-service-order] li:last-child input', 'Baptism of Sam')
                ->type('#form-points', "God is patient\n- with us")
                ->press('Save the plan')
                ->waitFor('[data-service-email]')
                ->waitForTextIn('#service-email-body', 'Baptism of Sam')
                ->waitForText('COPY EMAIL', ignoreCase: true)
                ->press('Copy email')
                ->waitUntil('window.copied !== undefined');

            $copied = $browser->script('return window.copied')[0];
            $this->assertSame(<<<TEXT
                Evening service, {$sunday->format('l j F Y')}

                Leader: Lee Leader
                Preacher: Pat Preacher

                Prayer: for the nations
                Welcome
                Song: Praise! 772 Amazing Grace
                Bible reading: John 3:16, read by Lee Leader
                Song: to be chosen
                Sermon: John 3:16
                   1. God is patient
                      - with us
                Song: to be chosen
                Baptism of Sam
                TEXT, $copied);
        });

        $this->assertSame(1, RotaServiceOrder::query()->sole()->version);
    }

    public function test_the_page_fits_a_phone(): void
    {
        $plan = RotaServicePlan::factory()->create(['communion' => true]);

        $this->browse(function (Browser $browser) use ($plan): void {
            $browser->loginAs(User::factory()->crockenhillAdmin()->create())
                ->resize(375, 812)
                ->visit("/admin/rota/services/{$plan->id}/plan")
                ->waitFor('[data-service-order]')
                ->assertScript('document.documentElement.scrollWidth <= window.innerWidth')
                ->press('[data-service-order] li:nth-child(1) [data-move=down]')
                ->waitUntil("document.querySelector('[data-service-order] li:nth-child(2) p').textContent.includes('Welcome')");
        });
    }
}
