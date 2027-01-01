<?php

declare(strict_types=1);

namespace Tests\Browser;

use App\Actions\AddRotaSundays;
use App\Actions\FillRotaNotices;
use App\Data\RotaDateRange;
use App\Models\CalendarEvent;
use App\Models\CalendarSync;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Laravel\Dusk\Browser;
use Tests\DuskTestCase;

/** Changing a Sunday's notices from its own page (#1586). */
class RotaNoticesTest extends DuskTestCase
{
    use DatabaseTruncation;

    public function test_an_admin_rewords_adds_and_leaves_out_notices_and_is_told_when_the_calendar_changes(): void
    {
        $sunday = RotaDateRange::comingSunday()->addWeek();
        $weekly = [];
        foreach (range(0, 3) as $week) {
            $weekly[] = $this->event("prayer_{$sunday->addDays(3 + 7 * $week)->format('Ymd')}T193000Z", 'Prayer meeting', $sunday->addDays(3 + 7 * $week)->setTime(19, 30));
        }
        $this->event('quiz', 'Quiz night', $sunday->addDays(6)->setTime(19, 0));
        $this->event('later', 'Later', $sunday->addMonths(3));
        CalendarSync::factory()->create();
        app(AddRotaSundays::class)->execute(RotaDateRange::upcoming());

        $this->browse(function (Browser $browser) use ($sunday, $weekly): void {
            $browser->loginAs(User::factory()->crockenhillAdmin()->create())
                ->resize(390, 844)
                ->visit('/admin/rota')
                ->waitFor("[data-rota-cards] a[href*='{$sunday->toDateString()}#notices']")
                ->click("[data-rota-cards] a[href*='{$sunday->toDateString()}#notices']")
                ->waitForLocation("/admin/rota/{$sunday->toDateString()}")
                ->waitForTextIn('[data-notices-list]', 'Prayer meeting: Wednesdays')
                ->assertScript('return document.documentElement.scrollWidth <= window.innerWidth');

            $browser->within('[data-notices-list] li:first-child', fn (Browser $first): Browser => $first->press('Edit'))
                ->waitFor('#notice-text')
                ->waitUntil("document.activeElement?.id === 'notice-text'")
                ->type('#notice-text', 'Come and pray with us on Wednesdays')
                ->press('Save')
                ->waitUntilMissing('#notice-text')
                ->waitForTextIn('[data-notices-list]', 'Come and pray with us on Wednesdays')
                ->waitUntil("document.activeElement?.id === 'notices-heading'")
                ->press('Add a notice')
                ->waitFor('#notice-text')
                ->type('#notice-text', 'Please return your keys')
                ->press('Save')
                ->waitForTextIn('[data-notices-list]', 'Please return your keys')
                ->waitForText('Quiz night: Saturday')
                ->with('[data-notices-list] li:nth-child(2)', fn (Browser $second): Browser => $second->press('Leave out'))
                ->waitForText('Left out (1)')
                ->assertDontSeeIn('[data-notices-list]', 'Quiz night');

            $weekly[1]->update(['title' => 'Prayer meeting cancelled']);
            app(FillRotaNotices::class)->execute();

            $browser->refresh()
                ->waitForTextIn('[data-notice-changed]', 'Not on: Prayer meeting')
                ->assertSeeIn('[data-notices-list]', 'Come and pray with us on Wednesdays')
                ->assertDontSeeIn('[data-notices-list]', 'Quiz night')
                ->assertScript('return document.documentElement.scrollWidth <= window.innerWidth');

            $this->emulateMedia($browser, 'print');
            $browser->assertSee('Come and pray with us on Wednesdays')
                ->assertSee('Check before reading out')
                ->assertSee('Please return your keys')
                ->assertDontSee('Leave out')
                ->assertDontSee('Left out')
                ->assertDontSee('History');
            $this->emulateMedia($browser, '');

            $browser->press('Use the calendar’s words')
                ->waitUntilMissing('[data-notice-changed]')
                ->waitForTextIn('[data-notices-list]', 'Not on: Prayer meeting')
                ->click('[data-notices-removed] summary')
                ->press('Put back')
                ->waitForTextIn('[data-notices-list]', 'Quiz night')
                ->resize(1920, 1080);
        });
    }

    private function event(string $id, string $title, CarbonImmutable $start): CalendarEvent
    {
        return CalendarEvent::factory()->create([
            'google_event_id' => $id, 'title' => $title, 'location' => 'Crockenhill Baptist Church',
            'start_datetime' => $start, 'end_datetime' => $start->addHour(),
        ]);
    }

    private function emulateMedia(Browser $browser, string $media): void
    {
        $browser->driver->executeCustomCommand('/session/:sessionId/goog/cdp/execute', 'POST', [
            'cmd' => 'Emulation.setEmulatedMedia', 'params' => ['media' => $media],
        ]);
    }
}
