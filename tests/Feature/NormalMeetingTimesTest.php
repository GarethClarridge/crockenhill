<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\PageArea;
use App\Livewire\Admin\Pages\CreatePage;
use App\Livewire\Admin\Pages\EditPage;
use App\Models\CalendarEvent;
use App\Models\CalendarSync;
use App\Models\Meeting;
use App\Models\Page;
use App\Models\User;
use App\Services\Calendar\MeetingChangeNotices;
use App\Services\Calendar\NormalMeetingTimes;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** The normal day and time of each meeting comes from the calendar everywhere it is given (#1559). */
class NormalMeetingTimesTest extends TestCase
{
    use RefreshDatabase;

    private const array TYPED = [
        'sunday-mornings' => ['Sunday', null],
        'sunday-evenings' => ['Sunday', '18:30:00'],
        'bible-study' => ['Typed day', null],
        'coffee-cup' => ['Typed day', '11:00:00'],
        'baby-talk' => ['Old day', '09:15:00'],
        'christianity-explored' => ['Various evenings', '19:45:00'],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->travelTo(CarbonImmutable::parse('2027-01-11 12:00', 'Europe/London'));
        foreach (self::TYPED as $slug => [$day, $start]) {
            $page = Page::factory()->create(['slug' => $slug, 'heading' => ucfirst(str_replace('-', ' ', $slug)), 'description' => "About {$slug}", 'area' => PageArea::Community, 'admin' => 'no', 'navigation' => true]);
            Meeting::factory()->create(['slug' => $slug, 'page_id' => $page->id, 'day' => $day, 'start_time' => $start, 'end_time' => null]);
        }
        CalendarSync::factory()->create();
    }

    #[Test]
    public function a_new_time_in_the_calendar_changes_every_page_that_gives_it(): void
    {
        $this->weekly('sunday-mornings', '2027-01-03', '10:30');
        $this->weekly('sunday-evenings', '2027-01-03', '18:00');
        $this->weekly('baby-talk', '2027-01-06', '09:30');
        $this->assertEverywhere('10:30am', '6:00pm', '9:30am', '9:30am – 10:30am');

        // No caches are cleared by hand: the next page after the sync is right.
        foreach (['sunday-mornings' => '11:00', 'sunday-evenings' => '17:00', 'baby-talk' => '10:00'] as $slug => $time) {
            CalendarEvent::query()->where('meeting_slug', $slug)->where('start_datetime', '>', now())->get()
                ->each(fn (CalendarEvent $event) => $event->update([
                    'start_datetime' => $event->start_datetime->copy()->setTimeFromTimeString($time),
                    'end_datetime' => $event->start_datetime->copy()->setTimeFromTimeString($time)->addHour(),
                ]));
        }
        $this->assertEverywhere('11:00am', '5:00pm', '10:00am', '10:00am – 11:00am');
    }

    #[Test]
    public function bible_study_gives_each_groups_own_day_and_time(): void
    {
        $this->weekly('bible-study', '2027-01-05', '14:00', title: 'Bible study: Group 1');
        $this->weekly('bible-study', '2027-01-05', '19:30', title: 'Bible study: Group 2');
        $this->weekly('bible-study', '2027-01-06', '20:00', title: 'Bible study: Group 3');
        $lines = ['Group 1: Tuesdays, 2:00pm', 'Group 2: Tuesdays, 7:30pm', 'Group 3: Wednesdays, 8:00pm'];

        $this->assertSame($lines, $this->lines('bible-study'));
        $this->get('/community/bible-study')->assertOk()
            ->assertSee('Bible study | Tuesdays and Wednesdays', false)
            ->assertSee('content="About bible-study ('.implode('; ', $lines).')."', false)
            ->assertSeeInOrder(['Days and times', ...$lines]);
        $this->get('/church')->assertOk()->assertSeeInOrder(['data-meeting-times="bible-study"', ...$lines], false);
    }

    /** @param array<string, string|null> $changes  By date: a new start, or null when it is cancelled */
    #[Test]
    #[DataProvider('oddWeeks')]
    public function one_odd_week_does_not_change_the_normal_day_and_time(array $changes): void
    {
        $this->weekly('baby-talk', '2026-12-30', '09:30', $changes);

        $this->assertSame(['Wednesdays, 9:30am'], $this->lines('baby-talk'));
    }

    /** @return array<string, array{array<string, string|null>}> */
    public static function oddWeeks(): array
    {
        return [
            'last week moved' => [['2027-01-06' => '2027-01-07 14:00']],
            'this week moved' => [['2027-01-13' => '2027-01-14 14:00']],
            'this week cancelled' => [['2027-01-13' => null]],
            'a later week moved' => [['2027-01-27' => '2027-01-27 11:00']],
        ];
    }

    #[Test]
    public function a_break_gives_the_day_and_time_after_it(): void
    {
        $this->weekly('baby-talk', '2026-12-02', '09:15', weeks: 3);
        $this->weekly('baby-talk', '2027-02-25', '10:00', id: 'newseries');

        $this->assertSame(['Thursdays, 10:00am'], $this->lines('baby-talk'));
    }

    #[Test]
    public function a_change_from_a_later_date_waits_until_the_old_time_is_over(): void
    {
        $this->weekly('baby-talk', '2026-12-30', '09:30', weeks: 4);
        $this->weekly('baby-talk', '2027-01-28', '10:00', id: 'newseries');
        $this->assertSame(['Wednesdays, 9:30am'], $this->lines('baby-talk'));
        $this->assertNull(app(MeetingChangeNotices::class)->forMeeting('baby-talk'));

        $this->travelTo(CarbonImmutable::parse('2027-01-21 12:00', 'Europe/London'));
        $this->assertSame(['Thursdays, 10:00am'], $this->lines('baby-talk'));
    }

    #[Test]
    public function a_moved_week_before_a_change_does_not_bring_the_change_forward(): void
    {
        $this->weekly('baby-talk', '2026-11-04', '09:30', ['2027-01-06' => '2027-01-07 14:00'], weeks: 11);
        $this->weekly('baby-talk', '2027-01-21', '10:00', id: 'newseries');

        $this->assertSame(['Wednesdays, 9:30am'], $this->lines('baby-talk'));
    }

    #[Test]
    public function two_weeks_moved_to_the_same_time_do_not_change_the_normal_one(): void
    {
        $this->weekly('baby-talk', '2026-12-02', '09:30', ['2027-01-06' => '2027-01-07 14:00', '2027-01-13' => '2027-01-14 14:00']);

        $this->assertSame(['Wednesdays, 9:30am'], $this->lines('baby-talk'));
    }

    #[Test]
    public function a_series_with_one_date_known_keeps_what_is_typed(): void
    {
        $this->weekly('baby-talk', '2027-01-13', '09:30', weeks: 1);

        $this->assertSame(['Old day, 9:15am'], $this->lines('baby-talk'));
    }

    #[Test]
    public function a_series_with_nothing_to_come_gives_no_day_or_time(): void
    {
        $this->weekly('baby-talk', '2026-08-05', '09:30', weeks: 6);
        $this->weekly('coffee-cup', '2027-01-14', '10:30');

        $this->assertSame([], $this->lines('baby-talk'));
        $this->get('/community/baby-talk')->assertOk()
            ->assertSee('content="About baby-talk"', false)
            ->assertDontSee('Old day')->assertDontSee('9:15am');
        $this->get('/community')->assertOk()->assertDontSee('data-meeting-times="baby-talk"', false)
            ->assertSee('our weekly Coffee Cup (Thursdays, 10:30am), Baby Talk for parents and toddlers, and', false);
    }

    #[Test]
    #[DataProvider('unreliableCopies')]
    public function an_empty_or_incomplete_copy_of_the_calendar_falls_back_to_what_is_typed(bool $isEmpty): void
    {
        $this->weekly('baby-talk', '2026-08-05', '09:30', weeks: 6);
        if (! $isEmpty) {
            $this->weekly('coffee-cup', '2027-01-14', '10:30');
            CalendarSync::query()->firstOrFail()->update(['failed_dates' => ['2027-01-13']]);
        }

        $this->assertSame(['Old day, 9:15am'], $this->lines('baby-talk'));
        $this->assertSame('10:30am', app(NormalMeetingTimes::class)->sundayStart('sunday-mornings'));
        $this->assertSame('6:30pm', app(NormalMeetingTimes::class)->sundayStart('sunday-evenings'));
    }

    /** @return array<string, array{bool}> */
    public static function unreliableCopies(): array
    {
        return ['empty' => [true], 'incomplete' => [false]];
    }

    #[Test]
    public function the_sunday_services_always_have_a_time(): void
    {
        Meeting::query()->delete();

        $this->get('/')->assertOk()->assertSee('every Sunday at 10:30am.')->assertSee('"closes": "19:15"', false);
        $this->get('/christmas')->assertOk()->assertSeeText('we meet at 10:30am and 6:00pm.');
    }

    #[Test]
    public function an_occasional_meeting_keeps_what_is_typed(): void
    {
        $this->weekly('christianity-explored', '2027-01-05', '20:00', weeks: 7);

        $this->get('/community/christianity-explored')->assertOk()
            ->assertSee('Christianity explored | Various evenings | 7:45pm', false)
            ->assertSee('<meta property="og:description" content="About christianity-explored">', false);
        $this->get('/community')->assertOk()->assertDontSee('data-meeting-times="christianity-explored"', false);
    }

    /** The typed record says 6:30pm. */
    #[Test]
    public function the_evening_notice_compares_with_the_calendars_normal_time(): void
    {
        $this->weekly('sunday-mornings', '2026-12-27', '10:30');
        $this->weekly('sunday-evenings', '2026-12-27', '18:00');

        $this->assertNull(app(MeetingChangeNotices::class)->forMeeting('sunday-evenings'));
    }

    #[Test]
    public function a_page_of_cards_reads_the_calendar_once(): void
    {
        foreach (['baby-talk' => '2027-01-06', 'coffee-cup' => '2027-01-07', 'sunday-mornings' => '2027-01-03'] as $slug => $first) {
            $this->weekly($slug, $first, '10:30');
        }

        DB::enableQueryLog();
        $this->get('/community')->assertOk();
        $loads = array_filter(DB::getQueryLog(), fn (array $query): bool => str_contains($query['query'], 'from `calendar_events`') && str_contains($query['query'], '`title`, `location`'));

        $this->assertCount(1, $loads);
    }

    #[Test]
    public function saving_a_page_with_a_day_or_time_shows_a_reminder(): void
    {
        $this->actingAs(User::factory()->create(['is_admin' => true, 'email_verified_at' => now()]));
        $page = Page::query()->where('slug', 'coffee-cup')->firstOrFail();

        Livewire::test(EditPage::class, ['page' => $page])
            ->assertDontSeeHtml('data-typed-times-reminder')
            ->set('form.description', 'Coffee on Thursday mornings')
            ->set('form.markdown', 'Come along')
            ->call('save')
            ->assertHasNoErrors()
            ->assertSee('This page says “Thursday”.')
            ->set('form.description', 'Coffee in the mornings')
            ->call('save')
            ->assertDontSeeHtml('data-typed-times-reminder');
        $this->assertSame('Coffee in the mornings', $page->fresh()?->description);

        Livewire::test(CreatePage::class)
            ->set('form.heading', 'Quiz night')
            ->set('form.description', 'A quiz')
            ->set('form.markdown', 'Starts at 7:30pm')
            ->call('save')
            ->assertHasNoErrors()
            ->assertRedirect(route('admin.pages.index'));
        $this->assertDatabaseHas('pages', ['slug' => 'quiz-night']);
        $this->assertStringStartsWith('Page created. This page says “7:30pm”.', session('notification')['message']);
    }

    private function assertEverywhere(string $morning, string $evening, string $babyTalk, string $babyTalkPanel): void
    {
        $this->app->forgetScopedInstances();
        $opens = fn (string $time): string => '"opens": "'.CarbonImmutable::parse($time)->format('H:i').'"';

        $this->get('/')->assertOk()
            ->assertSee("every Sunday at {$morning}.")
            ->assertSee("{$evening} for a service mostly")
            ->assertSee("at {$morning} on Sundays")
            ->assertSeeInOrder([$opens($morning), $opens($evening)], false);
        $this->get('/church')->assertOk()
            ->assertSee("each Sunday morning at {$morning} for worship and Bible teaching, and again at {$evening} for", false)
            ->assertSee("each Sunday morning at {$morning} to worship God")
            ->assertSeeInOrder(['data-meeting-times="sunday-mornings"', "Sundays, {$morning}", 'data-meeting-times="sunday-evenings"', "Sundays, {$evening}"], false);
        $this->get('/christmas')->assertOk()->assertSee("we meet at {$morning} and {$evening}.");
        $this->get('/community')->assertOk()
            ->assertSee("Baby Talk for parents and toddlers (Wednesdays, {$babyTalk}), and our Sunday morning services at {$morning}.", false)
            ->assertSee("on Sunday mornings at {$morning}, or", false)
            ->assertSeeInOrder(['data-meeting-times="baby-talk"', "Wednesdays, {$babyTalk}"], false);

        $page = $this->get('/community/baby-talk')->assertOk()
            ->assertSee("Baby talk | Wednesdays | {$babyTalk}", false)
            ->assertSee('<meta property="og:description" content="About baby-talk (Wednesdays, '.$babyTalk.').">', false)
            ->assertSee('"description": "About baby-talk (Wednesdays, '.$babyTalk.')."', false)
            ->assertDontSee('Old day');
        $text = (string) preg_replace('/\s+/', ' ', html_entity_decode(strip_tags((string) $page->getContent())));
        $this->assertStringContainsString("Wednesdays Time {$babyTalkPanel}", $text);
    }

    /** @return list<string> */
    private function lines(string $slug): array
    {
        $this->app->forgetScopedInstances();

        return app(NormalMeetingTimes::class)->forMeeting($slug)->lines();
    }

    /** @param array<string, string|null> $changes  By date: a new start, or null when it is cancelled */
    private function weekly(string $slug, string $first, string $start, array $changes = [], ?string $title = null, int $weeks = 12, ?string $id = null): void
    {
        $title ??= ucwords(str_replace('-', ' ', $slug));
        $id ??= (string) preg_replace('/\W/', '', $title);
        for ($week = 0; $week < $weeks; $week++) {
            $date = CarbonImmutable::parse($first)->addWeeks($week);
            $startsAt = array_key_exists($date->toDateString(), $changes) ? $changes[$date->toDateString()] : "{$date->toDateString()} {$start}";
            if ($startsAt !== null) {
                CalendarEvent::factory()->automaticallyCategorized()->create([
                    'google_event_id' => $id.'_'.$date->format('Ymd').'T000000Z',
                    'meeting_slug' => $slug,
                    'title' => $title,
                    'location' => null,
                    'start_datetime' => $startsAt,
                    'end_datetime' => CarbonImmutable::parse($startsAt)->addHour(),
                ]);
            }
        }
    }
}
