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

/** What visitors are told when a weekly meeting's next date differs from normal (#1555). */
class WeeklyMeetingNoticeTest extends TestCase
{
    use RefreshDatabase;

    private const string CHURCH = 'Crockenhill Baptist Church, Eynsford Road, Swanley BR8 8JS, UK';

    /** Tuesdays and Wednesdays from the last week of November 2026, with the real Christmas break. */
    private const array TUESDAYS = ['2026-11-24', '2026-12-01', '2026-12-08', '2026-12-15', '2027-01-05', '2027-01-12', '2027-01-19', '2027-01-26', '2027-02-02'];

    private const array WEDNESDAYS = ['2026-11-25', '2026-12-02', '2026-12-09', '2026-12-16', '2027-01-06', '2027-01-13', '2027-01-20', '2027-01-27', '2027-02-03'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        // Coffee Cup's record has the wrong time on purpose: only the calendar's own times count.
        foreach (['sunday-mornings' => null, 'sunday-evenings' => '18:00:00', 'prayer-meeting' => '18:30:00', 'bible-study' => null, 'coffee-cup' => '11:00:00', 'baby-talk' => '09:30:00'] as $slug => $start) {
            $page = Page::factory()->create(['slug' => $slug, 'area' => PageArea::Community, 'admin' => 'no', 'navigation' => true]);
            Meeting::factory()->create(['slug' => $slug, 'page_id' => $page->id, 'day' => 'See calendar', 'start_time' => $start, 'end_time' => null, 'location' => 'Church hall']);
        }
        CalendarSync::factory()->create();
        $this->at('2027-01-11 12:00');
    }

    #[Test]
    public function the_december_2026_break_says_when_each_meeting_is_back(): void
    {
        $this->decemberBreak();

        // Group 1 is first in the calendar on 5 January, which does not show that it is off before then.
        $this->at('2026-12-15 12:00');
        $this->assertNotices(['baby-talk' => null, 'bible-study' => null, 'coffee-cup' => null]);

        // The old Baby Talk series ran at 9:15am; 6 January was moved on its own and a new series follows.
        $this->at('2026-12-21 12:00');
        $this->assertNotices([
            'baby-talk' => 'There is no Baby Talk this Wednesday, 23 December. Back on Wednesday 6 January.',
            'coffee-cup' => 'There is no Coffee Cup this Thursday, 24 December. Back on Thursday 7 January.',
            'bible-study' => 'Bible study Group 2 is not meeting on Tuesday 22 December. Back on Tuesday 5 January. Bible study Group 3 is not meeting on Wednesday 23 December. Back on Wednesday 6 January.',
        ]);
        $this->assertSame('Not on 23 December, back on 6 January', $this->cardLine('baby-talk'));

        $this->at('2026-12-30 09:00');
        $this->assertSame('There is no Baby Talk today, Wednesday 30 December. Back on Wednesday 6 January.', $this->message('baby-talk'));
        $this->assertSame('Not today, 30 December, back on 6 January', $this->cardLine('baby-talk'));

        $this->at('2027-01-04 12:00');
        $this->assertNotices(['baby-talk' => null, 'bible-study' => null, 'coffee-cup' => null]);
    }

    /** @param array<string, mixed>|null $change */
    #[Test]
    #[DataProvider('changes')]
    public function a_change_shows_on_the_meetings_page_and_its_cards(string $slug, ?array $change, string $message, string $cardLine): void
    {
        $this->everyMeeting([$slug => $change]);
        $slug = str_starts_with($slug, 'Group') ? 'bible-study' : $slug;

        $this->assertSame($message, $this->message($slug));
        $this->assertSame($cardLine, $this->cardLine($slug));

        $this->get("/community/{$slug}")->assertOk()->assertSeeInOrder(['data-meeting-change-notice="'.$slug.'"', $message], false);
        $other = $slug === 'coffee-cup' ? 'baby-talk' : 'coffee-cup';
        $this->get("/community/{$other}")->assertOk()->assertSeeInOrder(['data-meeting-change-card-line', $cardLine], false)->assertDontSee('data-meeting-change-notice', false);
        if ($slug !== 'prayer-meeting') {
            $this->get('/community')->assertOk()->assertSeeInOrder(['data-meeting-change-card-line', $cardLine], false);
        }
    }

    /** @return array<string, array{string, array<string, mixed>|null, string, string}> */
    public static function changes(): array
    {
        return [
            'Baby Talk removed' => ['baby-talk', null, 'There is no Baby Talk this Wednesday, 13 January. Back on Wednesday 20 January.', 'Not on 13 January, back on 20 January'],
            'Baby Talk renamed as off' => ['baby-talk', ['title' => 'No Baby Talk this week'], 'There is no Baby Talk this Wednesday, 13 January. Back on Wednesday 20 January.', 'Not on 13 January, back on 20 January'],
            'Baby Talk cancelled for a reason' => ['baby-talk', ['title' => 'Baby Talk cancelled (due to snow)'], 'There is no Baby Talk this Wednesday, 13 January. Back on Wednesday 20 January.', 'Not on 13 January, back on 20 January'],
            'Baby Talk later' => ['baby-talk', ['start_datetime' => '2027-01-13 10:00:00'], "This Wednesday's Baby Talk, 13 January, is at 10:00am instead of 9:30am.", 'At 10:00am on 13 January'],
            'Baby Talk on another day' => ['baby-talk', ['start_datetime' => '2027-01-14 09:30:00'], "This week's Baby Talk is on Thursday 14 January at 9:30am, not on Wednesday 13 January.", 'On Thursday 14 January, not on 13 January'],
            'Baby Talk elsewhere on another day' => ['baby-talk', ['start_datetime' => '2027-01-14 14:00:00', 'location' => 'Swanley Park'], "This week's Baby Talk is on Thursday 14 January at 2:00pm at Swanley Park, not on Wednesday 13 January at 9:30am.", 'On Thursday 14 January, not on 13 January'],
            'Baby Talk moved into the next week' => ['baby-talk', ['start_datetime' => '2027-01-18 09:30:00'], 'There is no Baby Talk this Wednesday, 13 January. Back on Monday 18 January.', 'Not on 13 January, back on 18 January'],
            'Coffee Cup removed' => ['coffee-cup', null, 'There is no Coffee Cup this Thursday, 14 January. Back on Thursday 21 January.', 'Not on 14 January, back on 21 January'],
            'Coffee Cup elsewhere' => ['coffee-cup', ['title' => 'Coffee Cup Carols', 'location' => 'Village Hall, Crockenhill'], "This Thursday's Coffee Cup, 14 January, is at Village Hall, Crockenhill at 10:30am, not at the church.", 'At a different place on 14 January'],
            'Prayer meeting removed' => ['prayer-meeting', null, 'There is no prayer meeting this Sunday, 17 January. Back on Sunday 24 January.', 'Not on 17 January, back on 24 January'],
            'Morning service removed' => ['sunday-mornings', null, 'There is no morning service this Sunday, 17 January. Back on Sunday 24 January.', 'Not on 17 January, back on 24 January'],
            'Morning service earlier' => ['sunday-mornings', ['start_datetime' => '2027-01-17 10:00:00'], "This Sunday's morning service, 17 January, is at 10:00am instead of 10:30am.", 'At 10:00am on 17 January'],
            'Morning service elsewhere' => ['sunday-mornings', ['title' => 'Joint service', 'meeting_slug' => null, 'location' => 'Eynsford Baptist Church'], "This Sunday's morning service, 17 January, is at Eynsford Baptist Church at 10:30am, not at Crockenhill.", 'At a different place on 17 January'],
            'Group 2 removed' => ['Group 2', null, 'Bible study Group 2 is not meeting on Tuesday 12 January. Back on Tuesday 19 January.', 'Group 2: not on 12 January, back on 19 January'],
            'Group 3 at another time' => ['Group 3', ['start_datetime' => '2027-01-13 19:30:00'], 'Bible study Group 3 on Wednesday 13 January is at 7:30pm instead of 8:00pm.', 'Group 3: at 7:30pm on 13 January'],
            'Group 1 at the church' => ['Group 1', ['location' => self::CHURCH], 'Bible study Group 1 on Tuesday 12 January is at the church at 2:00pm, not at the usual place.', 'Group 1: at a different place on 12 January'],
        ];
    }

    #[Test]
    public function text_that_describes_a_meeting_has_its_full_notice_beside_it(): void
    {
        $this->everyMeeting(['sunday-mornings' => null, 'Group 2' => null]);
        $morning = 'There is no morning service this Sunday, 17 January.';
        $group = 'Bible study Group 2 is not meeting on Tuesday 12 January.';

        $this->get('/')->assertOk()->assertSeeInOrder(['data-meeting-change-notice="sunday-mornings"', $morning, 'Group 2: not on 12 January'], false);
        $this->get('/church')->assertOk()->assertSeeInOrder(['data-meeting-change-notice="sunday-mornings"', $morning, 'data-meeting-change-notice="bible-study"', $group, 'Not on 17 January', 'Group 2: not on 12 January'], false);
        $this->get('/christmas')->assertOk()->assertSee($morning);
    }

    /** The example is read as "today" on the day, until an hour after the meeting normally ends. */
    #[Test]
    #[DataProvider('changeovers')]
    public function the_notice_runs_from_an_hour_after_one_meeting_ends_until_an_hour_after_the_next(string $before, string $day, string $after): void
    {
        $this->series('baby-talk', 'Baby Talk', [CarbonImmutable::parse($before)->subWeek()->toDateString(), $before, $day, $after], '09:30', '11:30', [$day => null]);
        $date = CarbonImmutable::parse($day)->format('j F');
        $back = CarbonImmutable::parse($after)->format('j F');

        $this->assertNull($this->message('baby-talk', "{$before} 12:29:59"));
        $this->assertSame("There is no Baby Talk this Wednesday, {$date}. Back on Wednesday {$back}.", $this->message('baby-talk', "{$before} 12:30:00"));
        $this->assertSame("There is no Baby Talk today, Wednesday {$date}. Back on Wednesday {$back}.", $this->message('baby-talk', "{$day} 12:29:59"));
        $this->assertNull($this->message('baby-talk', "{$day} 12:30:00"));
    }

    /** @return array<string, array{string, string, string}> */
    public static function changeovers(): array
    {
        return [
            'winter time' => ['2027-01-13', '2027-01-20', '2027-01-27'],
            'summer time' => ['2027-06-09', '2027-06-16', '2027-06-23'],
        ];
    }

    #[Test]
    public function an_ordinary_week_shows_nothing_on_any_page(): void
    {
        $this->everyMeeting(['coffee-cup' => ['title' => 'Coffee Cup Carols', 'location' => 'Church hall'], 'baby-talk' => ['title' => 'Christmas Party', 'meeting_slug' => null, 'location' => null]]);

        foreach (['/', '/church', '/community', '/christmas', '/community/baby-talk', '/community/coffee-cup', '/community/bible-study', '/community/prayer-meeting', '/community/sunday-mornings'] as $url) {
            $this->get($url)->assertOk()->assertDontSee('data-meeting-change', false);
        }
    }

    #[Test]
    public function an_empty_old_or_partial_sync_shows_nothing(): void
    {
        $slugs = ['sunday-mornings', 'prayer-meeting', 'bible-study', 'coffee-cup', 'baby-talk'];
        $this->assertNotices(array_fill_keys($slugs, null));

        $this->everyMeeting(['baby-talk' => null, 'sunday-mornings' => null]);
        $this->assertNotNull($this->message('baby-talk'));
        $this->assertNotNull($this->message('sunday-mornings'));

        CalendarSync::query()->update(['synced_at' => now()->subHours(25)]);
        $this->app->forgetScopedInstances();
        $this->assertNull(app(MeetingChangeNotices::class)->forMeeting('baby-talk'));

        $this->at('2027-01-11 12:00');
        CalendarSync::query()->sole()->update(['skipped_dates' => ['2027-01-13', '2027-01-17']]);
        $this->assertNotices(['baby-talk' => null, 'sunday-mornings' => null]);

        // Its own event failed to copy, so what is left may be out of date.
        CalendarSync::query()->sole()->update(['skipped_dates' => ['2027-01-20']]);
        $this->assertSame('There is no Baby Talk this Wednesday, 13 January.', $this->message('baby-talk'));

        // Something left out on a day another week off covers: the return date is not known.
        CalendarEvent::query()->where('title', 'Baby Talk')->whereDate('start_datetime', '2027-01-20')->delete();
        CalendarSync::query()->sole()->update(['skipped_dates' => ['2027-01-20']]);
        $this->assertSame('There is no Baby Talk this Wednesday, 13 January.', $this->message('baby-talk'));

        CalendarSync::query()->delete();
        $this->app->forgetScopedInstances();
        $this->assertNull(app(MeetingChangeNotices::class)->forMeeting('baby-talk'));
    }

    #[Test]
    public function a_series_that_has_ended_shows_nothing(): void
    {
        $dates = ['2026-12-09', '2026-12-16', '2027-01-06'];
        $this->series('baby-talk', 'Baby Talk', $dates, '09:30', '11:30');
        $this->series('bible-study', 'Bible study: Group 3', $dates, '20:00', '21:30', location: null);
        $this->sundays('sunday-mornings', 'Sunday morning service', '10:30', '12:00', ['2026-12-27', '2027-01-03', '2027-01-10']);
        $this->sundays('sunday-evenings', 'Sunday evening service', '18:00', '19:00', ['2027-01-10', '2027-01-17', '2027-01-24']);

        $this->assertNotices(['baby-talk' => null, 'bible-study' => null, 'sunday-mornings' => null]);

        $this->event('2027-01-13 09:30', '11:30', ['title' => 'No Baby Talk', 'meeting_slug' => 'baby-talk', 'google_event_id' => 'one-off']);
        $this->assertNotices(['baby-talk' => null]);
    }

    /** @param array<string, mixed>|null $weekly */
    #[Test]
    #[DataProvider('unclearWeeks')]
    public function unclear_evidence_shows_nothing(?array $weekly, ?array $separate): void
    {
        $this->everyMeeting(['baby-talk' => $weekly]);
        if ($separate !== null) {
            $this->event('2027-01-13 09:30', '11:30', ['google_event_id' => 'one-off', ...$separate]);
        }

        $this->assertNotices(['baby-talk' => null]);
    }

    /** @return array<string, array{array<string, mixed>|null, array<string, mixed>|null}> */
    public static function unclearWeeks(): array
    {
        return [
            'tentative and moved' => [['status' => CalendarEventStatus::Tentative, 'start_datetime' => '2027-01-13 11:00:00'], null],
            'tentatively off' => [['status' => CalendarEventStatus::Tentative, 'title' => 'No Baby Talk'], null],
            'perhaps off' => [['title' => 'Baby Talk cancelled?'], null],
            'something in it is off' => [['title' => 'Baby Talk - singing cancelled'], null],
            'not off after all' => [['title' => 'Baby Talk not cancelled'], null],
            'time to be confirmed' => [['title' => 'Baby Talk (time TBC)', 'start_datetime' => '2027-01-13 11:00:00'], null],
            'weekly event left beside one saying it is off' => [[], ['title' => 'No Baby Talk', 'meeting_slug' => 'baby-talk']],
            'weekly event left beside another' => [['start_datetime' => '2027-01-13 13:00:00'], ['title' => 'Baby Talk', 'meeting_slug' => 'baby-talk', 'start_datetime' => '2027-01-15 09:30:00']],
            'a one-off about it later in the week' => [null, ['title' => 'Baby Talk Christmas Party', 'meeting_slug' => 'baby-talk', 'start_datetime' => '2027-01-15 14:00:00']],
            'a one-off matched to another meeting' => [null, ['title' => 'Coffee Cup and Baby Talk lunch', 'meeting_slug' => 'coffee-cup', 'start_datetime' => '2027-01-14 12:00:00']],
            'something unmatched at that time' => [null, ['title' => 'Toddlers at the farm', 'meeting_slug' => null, 'start_datetime' => '2027-01-13 10:00:00']],
            'renamed with a place only in the title' => [['title' => 'Baby Talk at Swanley Park', 'location' => null], null],
            'online' => [['location' => 'https://zoom.us/j/123'], null],
            'given to another meeting by an admin' => [['meeting_slug' => 'coffee-cup', 'is_categorized_automatically' => false], null],
        ];
    }

    #[Test]
    public function another_meeting_at_that_time_does_not_hide_a_week_off(): void
    {
        $this->everyMeeting(['baby-talk' => null]);
        $this->event('2027-01-13 10:00', '11:00', ['title' => 'Coffee Cup extra', 'meeting_slug' => 'coffee-cup', 'google_event_id' => 'one-off']);
        $this->event('2027-01-13 14:00', '15:00', ['title' => 'Funeral', 'google_event_id' => 'later']);
        $this->assertNotNull($this->message('baby-talk'));

        // An event that says the meeting is off explains what else is on.
        $this->event('2027-01-13 09:30', '10:30', ['title' => 'Funeral', 'google_event_id' => 'same-time']);
        $this->assertNull($this->message('baby-talk'));
        $this->event('2027-01-13 09:30', '11:30', ['title' => 'No Baby Talk', 'meeting_slug' => 'baby-talk', 'google_event_id' => 'off']);
        $this->assertNotNull($this->message('baby-talk'));
    }

    #[Test]
    public function a_new_series_at_a_new_time_is_normal_before_and_after_it_starts(): void
    {
        $old = ['2026-12-30', '2027-01-06', '2027-01-13'];
        $new = ['2027-01-20', '2027-01-27', '2027-02-03', '2027-02-10', '2027-02-17', '2027-02-24', '2027-03-03', '2027-03-10'];
        $this->series('baby-talk', 'Baby Talk', $old, '09:15', '11:30', id: 'baby');
        // What Google calls the rest of a series changed from 20 January onwards.
        $this->series('baby-talk', 'Baby Talk', $new, '10:00', '11:30', id: 'baby_R20270120T091500');
        $this->series('sunday-mornings', 'Sunday morning service', ['2027-01-03', '2027-01-10', '2027-01-17'], '10:30', '12:00', id: 'am1');
        $this->series('sunday-mornings', 'Sunday morning service', ['2027-01-24', '2027-01-31', '2027-02-07', '2027-02-14', '2027-02-21', '2027-02-28'], '11:00', '12:30', id: 'am2');

        foreach (['2027-01-05', '2027-01-11', '2027-01-14', '2027-01-19', '2027-01-26'] as $day) {
            $this->at("{$day} 12:00");
            $this->assertNotices(['baby-talk' => null, 'sunday-mornings' => null]);
        }

        CalendarEvent::query()->whereDate('start_datetime', '2027-01-27')->delete();
        $this->assertSame('There is no Baby Talk this Wednesday, 27 January. Back on Wednesday 3 February.', $this->message('baby-talk'));
    }

    #[Test]
    public function one_group_off_does_not_suggest_that_they_all_are(): void
    {
        $this->everyMeeting(['Group 2' => null, 'Group 3' => null]);

        $message = (string) $this->message('bible-study');
        $this->assertSame('Bible study Group 2 is not meeting on Tuesday 12 January. Back on Tuesday 19 January. Bible study Group 3 is not meeting on Wednesday 13 January. Back on Wednesday 20 January.', $message);
        $this->assertStringNotContainsString('no Bible study', $message);

        // A group missing from the calendar altogether may still be meeting.
        CalendarEvent::query()->where('title', 'Bible study: Group 1')->delete();
        $this->assertSame($message, $this->message('bible-study'));
    }

    #[Test]
    public function every_group_off_is_one_notice(): void
    {
        $this->everyMeeting(['Group 1' => null, 'Group 2' => null, 'Group 3' => ['title' => 'No Bible study']]);
        CalendarEvent::query()->where('title', 'Bible study: Group 3')->whereDate('start_datetime', '2027-01-20')->delete();

        $this->assertSame(
            'There is no Bible study on Tuesday 12 January or Wednesday 13 January. Group 1 is back on Tuesday 19 January, Group 2 on Tuesday 19 January and Group 3 on Wednesday 27 January.',
            $this->message('bible-study'),
        );
        $this->assertSame('Not on 12 January or 13 January, back from 19 January', $this->cardLine('bible-study'));

        // On Tuesday evening, Group 1 is over and its next meeting is as usual.
        $this->at('2027-01-12 17:00');
        $this->assertSame('Bible study Group 2 is not meeting today, Tuesday 12 January. Back on Tuesday 19 January. Bible study Group 3 is not meeting on Wednesday 13 January. Back on Wednesday 27 January.', $this->message('bible-study'));
    }

    /** Group 1 meets in the afternoon, so by Tuesday evening its next meeting is a week after the others'. */
    #[Test]
    public function groups_off_in_different_weeks_each_have_their_own_notice(): void
    {
        $this->everyMeeting(['Group 2' => null, 'Group 3' => null]);
        CalendarEvent::query()->where('title', 'Bible study: Group 1')->whereDate('start_datetime', '2027-01-19')->delete();
        $this->at('2027-01-12 17:00');

        $this->assertSame(
            'Bible study Group 1 is not meeting on Tuesday 19 January. Back on Tuesday 26 January. Bible study Group 2 is not meeting today, Tuesday 12 January. Back on Tuesday 19 January. Bible study Group 3 is not meeting on Wednesday 13 January. Back on Wednesday 20 January.',
            $this->message('bible-study'),
        );
    }

    /** Baby Talk is gone from Wednesday, and Thursday has an event that could not be copied: perhaps Baby Talk. */
    #[Test]
    public function a_meeting_missing_in_a_week_with_an_event_that_failed_to_copy_is_not_called_off(): void
    {
        $this->everyMeeting(['baby-talk' => null]);
        CalendarSync::query()->sole()->update(['skipped_dates' => ['2027-01-14'], 'failed_dates' => ['2027-01-14']]);
        $this->assertNull($this->message('baby-talk'));

        // A private event is left out on purpose.
        CalendarSync::query()->sole()->update(['skipped_dates' => ['2027-01-14'], 'failed_dates' => []]);
        $this->assertNotNull($this->message('baby-talk'));

        CalendarSync::query()->sole()->update(['skipped_dates' => ['2027-01-18'], 'failed_dates' => ['2027-01-18']]);
        $this->assertNotNull($this->message('baby-talk'));
    }

    #[Test]
    public function a_meeting_moving_to_another_day_soon_is_not_called_off_on_the_new_day(): void
    {
        $this->series('baby-talk', 'Baby Talk', ['2026-12-30', '2027-01-06'], '09:30', '11:30', id: 'old');
        $this->series('baby-talk', 'Baby Talk', array_map(fn (int $week): string => CarbonImmutable::parse('2027-01-21')->addWeeks($week)->toDateString(), range(0, 7)), '09:30', '11:30', id: 'new');

        $this->assertStringNotContainsString('Thursday 14 January', (string) $this->message('baby-talk', '2027-01-11 12:00'));
    }

    #[Test]
    public function a_return_on_a_later_day_of_its_week_is_still_given(): void
    {
        $this->everyMeeting(['baby-talk' => null]);
        CalendarEvent::query()->where('title', 'Baby Talk')->whereDate('start_datetime', '2027-01-20')->update(['start_datetime' => '2027-01-21 09:30:00', 'end_datetime' => '2027-01-21 11:30:00']);

        $this->assertSame('There is no Baby Talk this Wednesday, 13 January. Back on Thursday 21 January.', $this->message('baby-talk'));
    }

    #[Test]
    public function a_return_date_that_another_event_calls_off_is_not_given(): void
    {
        $this->everyMeeting(['baby-talk' => null]);
        $this->event('2027-01-20 09:30', '11:30', ['title' => 'No Baby Talk', 'meeting_slug' => 'baby-talk', 'google_event_id' => 'separate']);

        $this->assertSame('There is no Baby Talk this Wednesday, 13 January.', $this->message('baby-talk'));
    }

    #[Test]
    #[DataProvider('sharedGroupWeeks')]
    public function a_group_that_may_be_meeting_with_another_is_not_called_off(string $title): void
    {
        $this->everyMeeting(['Group 3' => null, 'Group 2' => ['title' => $title]]);

        $this->assertNotices(['bible-study' => null]);
    }

    /** @return array<string, array{string}> */
    public static function sharedGroupWeeks(): array
    {
        return [
            'both named' => ['Bible study: Groups 2 and 3'],
            'the other named' => ['Bible study: Group 2 with Group 3'],
            'everyone' => ['Bible study: Group 2, all welcome'],
            'renamed' => ['Christmas social'],
        ];
    }

    #[Test]
    public function a_home_address_never_goes_into_a_notice(): void
    {
        $this->everyMeeting(['Group 1' => ['location' => '5 Church Road, Swanley'], 'Group 3' => ['location' => '7 Hall Lane', 'start_datetime' => '2027-01-13 19:00:00']]);

        $this->assertSame('Bible study Group 3 on Wednesday 13 January is at 7:00pm instead of 8:00pm.', $this->message('bible-study'));
    }

    #[Test]
    public function cached_pages_do_not_hold_the_notice(): void
    {
        $this->everyMeeting(['baby-talk' => null]);

        foreach (['/community', '/community/baby-talk', '/community/coffee-cup'] as $url) {
            $this->at('2027-01-13 12:29');
            $this->get($url)->assertSee('data-meeting-change', false);
            $this->at('2027-01-13 12:31');
            $this->get($url)->assertDontSee('data-meeting-change', false);
        }
    }

    private function decemberBreak(): void
    {
        $this->series('baby-talk', 'Baby Talk', array_slice(self::WEDNESDAYS, 0, 5), '09:15', '11:30', [
            '2026-12-16' => ['title' => 'Baby Talk Christmas Party'],
            '2027-01-06' => ['start_datetime' => '2027-01-06 09:30:00'],
        ], id: 'old');
        $this->series('baby-talk', 'Baby Talk', array_slice(self::WEDNESDAYS, 5), '09:30', '11:30', id: 'new');
        $this->series('coffee-cup', 'Coffee Cup', ['2026-12-03', '2026-12-10', '2026-12-17', '2027-01-07', '2027-01-14', '2027-01-21'], '10:30', '12:00', ['2026-12-17' => ['title' => 'Coffee Cup Carols']]);
        $this->series('bible-study', 'Bible study: Group 1', array_slice(self::TUESDAYS, 4), '14:00', '15:30', location: null);
        $this->series('bible-study', 'Bible study: Group 2', self::TUESDAYS, '19:30', '21:00', location: null);
        $this->series('bible-study', 'Bible study: Group 3', self::WEDNESDAYS, '20:00', '21:30', location: null);
    }

    /**
     * Every meeting from December until February without a break, as the calendar has them.
     *
     * @param  array<string, array<string, mixed>|null>  $changes  To the week of 11 January, by meeting or group; null removes its event
     */
    private function everyMeeting(array $changes): void
    {
        $weekly = [
            ['Group 1', 'bible-study', 'Bible study: Group 1', '2027-01-12', '14:00', '15:30', null],
            ['Group 2', 'bible-study', 'Bible study: Group 2', '2027-01-12', '19:30', '21:00', null],
            ['baby-talk', 'baby-talk', 'Baby Talk', '2027-01-13', '09:30', '11:30', self::CHURCH],
            ['Group 3', 'bible-study', 'Bible study: Group 3', '2027-01-13', '20:00', '21:30', null],
            ['coffee-cup', 'coffee-cup', 'Coffee Cup', '2027-01-14', '10:30', '12:00', self::CHURCH],
            ['prayer-meeting', 'prayer-meeting', 'Prayer meeting', '2027-01-17', '10:00', '10:10', self::CHURCH],
            ['sunday-mornings', 'sunday-mornings', 'Sunday morning service', '2027-01-17', '10:30', '12:00', self::CHURCH],
            ['sunday-evenings', 'sunday-evenings', 'Sunday evening service', '2027-01-17', '18:00', '19:00', self::CHURCH],
        ];
        foreach ($weekly as [$key, $slug, $title, $day, $start, $end, $location]) {
            $dates = array_map(fn (int $weeks): string => CarbonImmutable::parse($day)->addWeeks($weeks)->toDateString(), range(-4, 5));
            $this->series($slug, $title, $dates, $start, $end, array_key_exists($key, $changes) ? [$day => $changes[$key]] : [], $location);
        }
    }

    /** @param list<string> $dates */
    private function sundays(string $slug, string $title, string $start, string $end, array $dates): void
    {
        $this->series($slug, $title, $dates, $start, $end);
    }

    /**
     * @param  list<string>  $dates
     * @param  array<string, array<string, mixed>|null>  $changes  By date; null removes that date
     */
    private function series(string $slug, string $title, array $dates, string $start, string $end, array $changes = [], ?string $location = self::CHURCH, ?string $id = null): void
    {
        $id ??= preg_replace('/\W/', '', $title);
        foreach ($dates as $date) {
            $change = array_key_exists($date, $changes) ? $changes[$date] : [];
            if ($change !== null) {
                $this->event("{$date} {$start}", $end, [
                    'title' => $title,
                    'meeting_slug' => $slug,
                    'location' => $location,
                    'google_event_id' => $id.'_'.str_replace('-', '', $date).'T'.str_replace(':', '', $start).'00Z',
                    ...$change,
                ]);
            }
        }
    }

    /** @param array<string, mixed> $attributes */
    private function event(string $start, string $end, array $attributes): void
    {
        $startsAt = CarbonImmutable::parse($attributes['start_datetime'] ?? $start);
        $endsAt = isset($attributes['start_datetime']) ? $startsAt->addHour() : $startsAt->setTimeFromTimeString($end);

        CalendarEvent::factory()->automaticallyCategorized()->create([
            'location' => self::CHURCH,
            ...$attributes,
            'start_datetime' => $startsAt,
            'end_datetime' => $endsAt,
        ]);
    }

    /** @param array<string, string|null> $expected */
    private function assertNotices(array $expected): void
    {
        $this->app->forgetScopedInstances();
        $notices = app(MeetingChangeNotices::class);
        $this->assertSame($expected, array_combine(array_keys($expected), array_map(fn (string $slug): ?string => $notices->forMeeting($slug)?->message, array_keys($expected))));
    }

    private function message(string $slug, ?string $ukTime = null): ?string
    {
        if ($ukTime !== null) {
            $this->at($ukTime);
        }
        $this->app->forgetScopedInstances();

        return app(MeetingChangeNotices::class)->forMeeting($slug)?->message;
    }

    private function cardLine(string $slug): ?string
    {
        $this->app->forgetScopedInstances();

        return app(MeetingChangeNotices::class)->forMeeting($slug)?->cardLine;
    }

    /** Moves to a UK time just after a sync, as a new request would find it. */
    private function at(string $ukTime): void
    {
        $this->travelTo(CarbonImmutable::parse($ukTime, 'Europe/London'));
        CalendarSync::query()->update(['synced_at' => now()]);
        $this->app->forgetScopedInstances();
    }
}
