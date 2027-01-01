<?php

declare(strict_types=1);

namespace Tests\Browser;

use App\Enums\PageArea;
use App\Models\CalendarEvent;
use App\Models\CalendarSync;
use App\Models\Meeting;
use App\Models\Page;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Laravel\Dusk\Browser;
use Tests\DuskTestCase;

class MeetingChangeNoticeTest extends DuskTestCase
{
    use DatabaseTruncation;

    public function test_the_notice_and_card_line_follow_a_visitor_between_pages(): void
    {
        $now = CarbonImmutable::now('Europe/London');
        $sunday = $now->isSunday() && $now->hour < 20 ? $now : $now->next(CarbonInterface::SUNDAY);
        foreach (['sunday-mornings' => '10:30', 'sunday-evenings' => '18:00', 'coffee-cup' => '10:30'] as $slug => $time) {
            $page = Page::factory()->create(['slug' => $slug, 'heading' => ucfirst(str_replace('-', ' ', $slug)), 'area' => PageArea::Community, 'admin' => 'no', 'navigation' => true]);
            Meeting::factory()->create(['slug' => $slug, 'page_id' => $page->id, 'start_time' => $time, 'end_time' => null]);
        }
        $this->event($sunday, '10:30', 'sunday-mornings');
        $this->event($sunday->addWeek(), '18:00', 'sunday-evenings');
        CalendarSync::factory()->create();
        $day = $sunday->format('j F');

        $this->browse(function (Browser $browser) use ($day): void {
            $browser->visit('/')
                ->waitFor('[data-meeting-change-notice]')
                ->assertSeeIn('[data-meeting-change-notice]', 'There is no evening service')
                ->assertSeeIn('[data-meeting-change-notice]', $day)
                ->assertPresent('[data-meeting-change-card-line]')
                ->tap(fn (Browser $page): array => $page->script("document.querySelector('a[href=\"/community/sunday-evenings\"]').click()"))
                ->waitForLocation('/community/sunday-evenings')
                ->waitFor('[data-meeting-change-notice]')
                ->assertSeeIn('[data-meeting-change-notice]', $day)
                ->assertMissing('[data-meeting-change-card-line]')
                ->tap(fn (Browser $page): array => $page->script("document.querySelector('[data-testid=related-pages] a[href$=\"/community/coffee-cup\"]').click()"))
                ->waitForLocation('/community/coffee-cup')
                ->waitFor('[data-meeting-change-card-line]')
                ->assertMissing('[data-meeting-change-notice]')
                ->back()
                ->waitForLocation('/community/sunday-evenings')
                ->waitFor('[data-meeting-change-notice]');
        });
    }

    public function test_a_weekly_meetings_notice_follows_a_visitor_between_pages(): void
    {
        $today = CarbonImmutable::now('Europe/London');
        foreach (['baby-talk', 'coffee-cup'] as $slug) {
            $page = Page::factory()->create(['slug' => $slug, 'heading' => ucfirst(str_replace('-', ' ', $slug)), 'area' => PageArea::Community, 'admin' => 'no', 'navigation' => true]);
            Meeting::factory()->create(['slug' => $slug, 'page_id' => $page->id]);
        }
        // Weekly on tomorrow's day of the week, but not tomorrow.
        foreach ([-2, -1, 1, 2] as $weeks) {
            $day = $today->addDay()->addWeeks($weeks);
            $this->event($day, '09:30', 'baby-talk', 'weekly_'.$day->format('Ymd').'T093000Z');
        }
        CalendarSync::factory()->create();
        $day = $today->addDay()->format('j F');
        $back = 'Back on '.$today->addDay()->addWeek()->format('l j F');

        $this->browse(function (Browser $browser) use ($day, $back): void {
            $browser->visit('/community')
                ->waitFor('[data-meeting-change-card-line]')
                ->assertSeeIn('[data-meeting-change-card-line]', "Not on {$day}")
                ->tap(fn (Browser $page): array => $page->script("document.querySelector('a[href=\"/community/baby-talk\"]').click()"))
                ->waitForLocation('/community/baby-talk')
                ->waitFor('[data-meeting-change-notice="baby-talk"]')
                ->assertSeeIn('[data-meeting-change-notice="baby-talk"]', $day)
                ->assertSeeIn('[data-meeting-change-notice="baby-talk"]', $back)
                ->tap(fn (Browser $page): array => $page->script("document.querySelector('[data-testid=related-pages] a[href$=\"/community/coffee-cup\"]').click()"))
                ->waitForLocation('/community/coffee-cup')
                ->waitFor('[data-meeting-change-card-line]')
                ->assertSeeIn('[data-meeting-change-card-line]', "Not on {$day}")
                ->assertMissing('[data-meeting-change-notice]');
        });
    }

    private function event(CarbonImmutable $day, string $time, string $slug, ?string $googleId = null): void
    {
        $start = CarbonImmutable::parse($day->toDateString().' '.$time);
        CalendarEvent::factory()->automaticallyCategorized()->create([
            'google_event_id' => $googleId ?? $slug,
            'title' => $slug,
            'meeting_slug' => $slug,
            'location' => null,
            'start_datetime' => $start,
            'end_datetime' => $start->addHour(),
        ]);
    }
}
