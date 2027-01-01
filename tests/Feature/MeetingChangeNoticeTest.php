<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\CalendarEventStatus;
use App\Enums\PageArea;
use App\Models\CalendarEvent;
use App\Models\CalendarSync;
use App\Models\Meeting;
use App\Models\Page;
use App\Services\Calendar\MeetingChangeNotices;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** What visitors are told when the calendar's next evening service differs from normal (#1553). */
class MeetingChangeNoticeTest extends TestCase
{
    use RefreshDatabase;

    private const string NO_SERVICE = 'There is no evening service this Sunday, 3 January.';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->travelTo(CarbonImmutable::parse('2026-12-30 12:00', 'Europe/London'));
        foreach (['sunday-mornings' => '10:30:00', 'sunday-evenings' => '18:00:00', 'coffee-cup' => '10:30:00'] as $slug => $start) {
            $page = Page::factory()->create(['slug' => $slug, 'area' => PageArea::Community, 'admin' => 'no', 'navigation' => true]);
            Meeting::factory()->create(['slug' => $slug, 'page_id' => $page->id, 'day' => 'Sunday', 'start_time' => $start, 'end_time' => null, 'location' => 'Crockenhill Baptist Church']);
        }
        CalendarSync::factory()->create();
    }

    /** @param array<string, mixed>|null $evening */
    #[Test]
    #[DataProvider('changes')]
    public function every_mention_of_the_evening_service_shows_the_change(?array $evening, string $message, string $cardLine): void
    {
        $this->weeks(['2026-12-27', '2027-01-03', '2027-01-10'], ['2027-01-03' => $evening]);

        foreach (['/', '/church', '/community/sunday-evenings', '/christmas'] as $url) {
            $this->get($url)->assertOk()->assertSeeInOrder(['data-meeting-change-notice', $message]);
        }
        foreach (['/', '/church', '/community/coffee-cup'] as $url) {
            $this->get($url)->assertOk()->assertSeeInOrder(['data-meeting-change-card-line', $cardLine]);
        }
        $this->get('/community/coffee-cup')->assertDontSee('data-meeting-change-notice', false);
        $this->get('/community')->assertDontSee('data-meeting-change', false);
    }

    /** @return array<string, array{array<string, mixed>|null, string, string}> */
    public static function changes(): array
    {
        return [
            'removed from the series' => [null, self::NO_SERVICE, 'Not on 3 January'],
            'renamed as cancelled' => [['title' => 'No evening service'], self::NO_SERVICE, 'Not on 3 January'],
            'another time' => [
                ['start_datetime' => '2027-01-03 17:00:00'],
                "This Sunday's evening service, 3 January, is at 5:00pm instead of 6:00pm.",
                'At 5:00pm on 3 January',
            ],
            'another church' => [
                ['title' => 'Joint service', 'meeting_slug' => null, 'location' => 'Eynsford Baptist Church'],
                "This Sunday's evening service, 3 January, is at Eynsford Baptist Church at 6:00pm, not at Crockenhill.",
                'At a different place on 3 January',
            ],
            'another church and time' => [
                ['title' => 'Joint service', 'meeting_slug' => null, 'location' => 'Eynsford Baptist Church', 'start_datetime' => '2027-01-03 16:30:00'],
                "This Sunday's evening service, 3 January, is at Eynsford Baptist Church at 4:30pm, not at Crockenhill at 6:00pm.",
                'At 4:30pm at a different place on 3 January',
            ],
        ];
    }

    #[Test]
    public function a_separate_joint_service_in_place_of_the_weekly_event_is_the_service(): void
    {
        $this->weeks(['2027-01-03', '2027-01-10'], ['2027-01-03' => null]);
        $this->event('2027-01-03 18:30:00', ['title' => 'Joint service', 'location' => 'Eynsford Baptist Church', 'google_event_id' => 'one-off']);

        $this->assertSame(
            "This Sunday's evening service, 3 January, is at Eynsford Baptist Church at 6:30pm, not at Crockenhill at 6:00pm.",
            $this->message(),
        );
    }

    #[Test]
    #[DataProvider('ordinaryWeeks')]
    public function an_ordinary_week_or_a_special_service_as_usual_shows_nothing(?string $location, string $title): void
    {
        $this->weeks(['2026-12-27', '2027-01-03', '2027-01-10'], ['2027-01-03' => ['title' => $title, 'location' => $location, 'meeting_slug' => $title === 'Sunday evening service' ? 'sunday-evenings' : null]]);

        $this->assertNull($this->message());
        $this->get('/')->assertOk()->assertDontSee('data-meeting-change', false);
    }

    /** @return array<string, array{string|null, string}> */
    public static function ordinaryWeeks(): array
    {
        return [
            'ordinary' => ['Crockenhill Baptist Church', 'Sunday evening service'],
            'no place' => [null, 'Sunday evening service'],
            'full address' => ['Crockenhill Baptist Church, Eynsford Road, Crockenhill, Swanley BR8 8JS, UK', 'Sunday evening service'],
            'renamed' => ['Crockenhill Baptist Church', 'Carols by Candlelight'],
        ];
    }

    #[Test]
    public function december_2026_shows_a_notice_only_for_the_missing_service(): void
    {
        $this->weeks(['2026-12-06', '2026-12-13', '2026-12-20', '2026-12-27', '2027-01-03'], [
            '2026-12-13' => ['title' => 'Alternative Carols', 'meeting_slug' => null],
            '2026-12-20' => ['title' => 'Carols by Candlelight', 'meeting_slug' => null],
            '2026-12-27' => null,
        ]);

        $this->assertNull($this->message('2026-12-13 12:00'));
        $this->assertNull($this->message('2026-12-20 12:00'));
        $this->assertSame('There is no evening service this Sunday, 27 December.', $this->message('2026-12-22 12:00'));
        $this->assertSame('There is no evening service today, Sunday 27 December.', $this->message('2026-12-27 12:00'));
    }

    #[Test]
    #[DataProvider('changeovers')]
    public function the_notice_runs_from_8pm_the_sunday_before_until_8pm_on_the_day(string $before, string $sunday, string $after): void
    {
        $this->weeks([$before, $sunday, $after], [$sunday => null]);
        $day = CarbonImmutable::parse($sunday)->format('j F');

        $this->assertNull($this->message("{$before} 19:59:59"));
        $this->assertSame("There is no evening service this Sunday, {$day}.", $this->message("{$before} 20:00:00"));
        $this->assertSame("There is no evening service this Sunday, {$day}.", $this->message(CarbonImmutable::parse($sunday)->subDay()->toDateString().' 23:59:59'));
        $this->assertSame("There is no evening service today, Sunday {$day}.", $this->message("{$sunday} 00:00:00"));
        $this->assertSame("There is no evening service today, Sunday {$day}.", $this->message("{$sunday} 19:59:59"));
        $this->assertNull($this->message("{$sunday} 20:00:00"));
    }

    /** @return array<string, array{string, string, string}> */
    public static function changeovers(): array
    {
        return [
            'winter time' => ['2027-01-10', '2027-01-17', '2027-01-24'],
            'summer time' => ['2027-06-06', '2027-06-13', '2027-06-20'],
            'the day the clocks go forward' => ['2027-03-21', '2027-03-28', '2027-04-04'],
            'the day the clocks go back' => ['2027-10-24', '2027-10-31', '2027-11-07'],
        ];
    }

    #[Test]
    public function on_the_day_a_change_says_today(): void
    {
        $this->weeks(['2027-01-03', '2027-01-10'], ['2027-01-03' => ['start_datetime' => '2027-01-03 17:00:00']]);

        $this->assertSame("Today's evening service, Sunday 3 January, is at 5:00pm instead of 6:00pm.", $this->message('2027-01-03 09:00'));
        $this->assertSame('At 5:00pm today, 3 January', app(MeetingChangeNotices::class)->forMeeting('sunday-evenings')?->cardLine);
    }

    #[Test]
    public function an_empty_partial_or_old_sync_shows_nothing(): void
    {
        $this->assertNull($this->message());

        $this->weeks(['2027-01-03'], ['2027-01-03' => null]);
        $this->assertNull($this->message(), 'No later evening service is in the calendar.');

        $this->weeks(['2027-01-10']);
        $this->assertSame(self::NO_SERVICE, $this->message());

        $sync = CalendarSync::query()->sole();
        $sync->update(['synced_at' => now()->subHours(25)]);
        $this->assertNull($this->message(null, fresh: false), 'The calendar has not synced for over a day.');

        $sync->delete();
        $this->assertNull($this->message(null, fresh: false), 'The calendar has never synced.');

        CalendarSync::factory()->create();
        CalendarEvent::query()->where('title', 'Sunday morning service')->where('start_datetime', '<', '2027-01-04')->delete();
        $this->assertNull($this->message(), "That Sunday's morning service is not in the calendar.");
    }

    #[Test]
    public function a_day_with_a_skipped_event_shows_nothing(): void
    {
        $this->weeks(['2027-01-03', '2027-01-10'], ['2027-01-03' => null]);
        CalendarSync::query()->sole()->update(['skipped_dates' => ['2027-01-03']]);
        $this->assertNull($this->message());

        CalendarEvent::query()->delete();
        $this->weeks(['2027-01-03', '2027-01-10'], ['2027-01-03' => ['start_datetime' => '2027-01-03 17:00:00']]);
        $this->assertNull($this->message());

        CalendarSync::query()->sole()->update(['skipped_dates' => ['2027-01-02', '2027-01-10']]);
        $this->assertNotNull($this->message());
    }

    #[Test]
    public function an_unclear_calendar_shows_nothing(): void
    {
        $this->weeks(['2027-01-03', '2027-01-10'], ['2027-01-03' => ['status' => CalendarEventStatus::Tentative, 'start_datetime' => '2027-01-03 17:00:00']]);
        $this->assertNull($this->message());

        // The weekly event left as it was, beside one saying there is no service.
        CalendarEvent::query()->delete();
        $this->weeks(['2027-01-03', '2027-01-10']);
        $this->event('2027-01-03 18:00:00', ['title' => 'No evening service', 'google_event_id' => 'one-off']);
        $this->assertNull($this->message());

        // Two events that are both the service, at different times.
        CalendarEvent::query()->where('google_event_id', 'one-off')->update(['title' => 'Prayers before evening service', 'start_datetime' => '2027-01-03 17:30:00']);
        $this->assertNull($this->message());
    }

    #[Test]
    public function an_unclear_title_is_not_a_cancellation(): void
    {
        $this->weeks(['2026-12-20', '2026-12-27', '2027-01-03', '2027-01-10']);
        $sunday = CalendarEvent::query()->whereDate('start_datetime', '2027-01-03');

        foreach (['sunday-mornings' => 'morning', 'sunday-evenings' => 'evening'] as $slug => $service) {
            foreach (["Sunday {$service} service cancelled?", "Sunday {$service} service not cancelled"] as $title) {
                $sunday->clone()->where('meeting_slug', $slug)->update(['title' => $title]);
                $this->app->forgetScopedInstances();
                $this->assertNull(app(MeetingChangeNotices::class)->forMeeting($slug), $title);
            }

            $sunday->clone()->where('meeting_slug', $slug)->update(['title' => "Sunday {$service} service cancelled"]);
            $this->app->forgetScopedInstances();
            $this->assertStringStartsWith("There is no {$service} service this Sunday, 3 January.", (string) app(MeetingChangeNotices::class)->forMeeting($slug)?->message);
        }
    }

    #[Test]
    public function without_a_normal_time_to_compare_there_is_no_notice(): void
    {
        $this->weeks(['2027-01-03', '2027-01-10'], ['2027-01-03' => ['start_datetime' => '2027-01-03 17:00:00']]);
        Meeting::query()->where('slug', 'sunday-evenings')->update(['start_time' => null]);
        config(['church.opening_hours.sunday' => []]);

        $this->assertNull($this->message());
    }

    #[Test]
    public function cached_pages_do_not_hold_the_notice(): void
    {
        $this->weeks(['2027-01-03', '2027-01-10', '2027-01-17'], ['2027-01-03' => null]);

        foreach (['/', '/church', '/community/sunday-evenings', '/community/coffee-cup'] as $url) {
            $this->at('2027-01-03 19:59');
            $this->get($url)->assertSee('data-meeting-change', false);
            $this->at('2027-01-03 20:01');
            $this->get($url)->assertDontSee('data-meeting-change', false);
        }
    }

    #[Test]
    public function a_place_from_the_calendar_is_escaped(): void
    {
        $this->weeks(['2027-01-03'], ['2027-01-03' => ['location' => '<b>Chapel</b>']]);

        $this->get('/')->assertSee('is at &lt;b&gt;Chapel&lt;/b&gt; at 6:00pm', false)->assertDontSee('<b>Chapel</b>', false);
    }

    private function message(?string $ukTime = null, bool $fresh = true): ?string
    {
        if ($ukTime !== null) {
            $this->at($ukTime);
        } elseif ($fresh) {
            $this->at(now('Europe/London')->toDateTimeString());
        }
        $this->app->forgetScopedInstances();

        return app(MeetingChangeNotices::class)->forMeeting('sunday-evenings')?->message;
    }

    /** Moves to a UK time just after a sync, as a new request would find it. */
    private function at(string $ukTime): void
    {
        $this->travelTo(CarbonImmutable::parse($ukTime, 'Europe/London'));
        CalendarSync::query()->update(['synced_at' => now()]);
        $this->app->forgetScopedInstances();
    }

    /**
     * @param  list<string>  $sundays
     * @param  array<string, array<string, mixed>|null>  $evenings  Changes to a week's evening event, or null to remove it
     */
    private function weeks(array $sundays, array $evenings = []): void
    {
        foreach ($sundays as $sunday) {
            $id = str_replace('-', '', $sunday);
            $this->event("{$sunday} 10:30:00", ['title' => 'Sunday morning service', 'meeting_slug' => 'sunday-mornings', 'google_event_id' => "am_{$id}T103000Z"]);

            $evening = array_key_exists($sunday, $evenings) ? $evenings[$sunday] : [];
            if ($evening !== null) {
                $this->event("{$sunday} 18:00:00", ['title' => 'Sunday evening service', 'meeting_slug' => 'sunday-evenings', 'google_event_id' => "pm_{$id}T180000Z", ...$evening]);
            }
        }
    }

    /** @param array<string, mixed> $attributes */
    private function event(string $start, array $attributes): CalendarEvent
    {
        $start = $attributes['start_datetime'] ?? $start;

        return CalendarEvent::factory()->automaticallyCategorized()->create([
            'location' => 'Crockenhill Baptist Church',
            'start_datetime' => $start,
            'end_datetime' => CarbonImmutable::parse($start)->addHour(),
            ...$attributes,
        ]);
    }
}
