<?php

declare(strict_types=1);

namespace Tests\Feature\Rota;

use App\Actions\AddRotaSundays;
use App\Actions\FillRotaNotices;
use App\Data\RotaDateRange;
use App\Data\SundayNotice;
use App\Livewire\Admin\Rota\EditRotaNotices;
use App\Livewire\Admin\Rota\ShowRotaSunday;
use App\Models\CalendarEvent;
use App\Models\CalendarSync;
use App\Models\ChurchService;
use App\Models\Meeting;
use App\Models\RotaChange;
use App\Models\RotaNoticeCalendar;
use App\Models\RotaSunday;
use App\Models\User;
use App\Services\Calendar\GoogleCalendarSyncService;
use App\Services\Public\PublicMeetingReadModelCache;
use App\Services\Rota\SundayNotices;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Google\Service\Calendar\EventDateTime;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Spatie\GoogleCalendar\Event;
use Tests\TestCase;

/** Each Sunday's notices, made from the church calendar (#1586). */
class RotaNoticesTest extends TestCase
{
    use RefreshDatabase;

    private const string SUNDAY = '2027-01-03';

    private const string CHURCH = 'Crockenhill Baptist Church, Eynsford Road, Swanley BR8 8JS, UK';

    private const string PRAYERS = 'Prayer meeting: Wednesdays 6, 13, 20 and 27 January and 3 February at 7:30pm, at the church';

    private RotaSunday $sunday;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-30 12:00', 'Europe/London'));
        $this->actingAs(User::factory()->crockenhillAdmin()->create());
        $this->sunday = RotaSunday::factory()->create(['date' => self::SUNDAY]);
        foreach (['prayer-meeting', 'bible-study', 'baby-talk', 'sunday-mornings', 'sunday-evenings'] as $slug) {
            Meeting::factory()->create(['slug' => $slug]);
        }
    }

    #[Test]
    public function a_sync_fills_each_coming_sunday_with_every_event_from_that_day_to_a_month_later(): void
    {
        $next = RotaSunday::factory()->create(['date' => '2027-01-10']);

        $this->sync([
            ...$this->prayerMeetings(),
            $this->event('before', 'Too early', '2027-01-02 19:00'),
            $this->event('first', 'Lunch', '2027-01-03 00:00'),
            $this->event('last', 'Last day', '2027-02-03 23:30'),
            $this->event('after', 'Next month', '2027-02-04 00:00'),
        ]);

        $this->assertSame(['Lunch: Sunday 3 January at 12:00am, at the church', self::PRAYERS, 'Last day: Wednesday 3 February at 11:30pm, at the church'], $this->texts());
        $this->assertSame([
            'Prayer meeting: Wednesdays 13, 20 and 27 January and 3 and 10 February at 7:30pm, at the church',
            'Last day: Wednesday 3 February at 11:30pm, at the church',
            'Next month: Thursday 4 February at 12:00am, at the church',
        ], $this->texts($next));
        $this->get(route('admin.rota.show', self::SUNDAY))->assertOk()->assertSee(self::PRAYERS)->assertSee('for both services');
        $this->assertDatabaseCount('rota_notices', 0);
    }

    #[Test]
    public function a_month_ends_on_the_last_day_of_a_shorter_month(): void
    {
        $sunday = RotaSunday::factory()->create(['date' => '2027-01-31']);

        $this->sync([$this->event('in', 'In time', '2027-02-28 18:00'), $this->event('out', 'Too late', '2027-03-01 18:00')]);

        $this->assertSame(['In time: Sunday 28 February at 6:00pm, at the church'], $this->texts($sunday));
    }

    #[Test]
    public function times_and_days_are_those_in_the_uk_when_the_clocks_have_changed(): void
    {
        $this->travelTo(CarbonImmutable::parse('2027-05-01 12:00', 'Europe/London'));
        $sunday = RotaSunday::factory()->create(['date' => '2027-06-06']);

        // 00:15 on Sunday in the UK is still Saturday in UTC.
        $this->sync([
            $this->event('early', 'Night watch', '2027-06-05T23:15:00Z'),
            $this->event('late', 'Barbecue', '2027-07-06T22:30:00Z'),
            $this->event('out', 'Too late', '2027-07-06T23:30:00Z'),
        ]);

        $this->assertSame(['Night watch: Sunday 6 June at 12:15am, at the church', 'Barbecue: Tuesday 6 July at 11:30pm, at the church'], $this->texts($sunday));

        // Half past midnight on Monday in the UK, while it is still Sunday in UTC.
        $this->travelTo(CarbonImmutable::parse('2027-06-07 00:30', 'Europe/London'));
        $this->page($sunday)->assertDontSee('Add a notice')->assertSee('Night watch');
    }

    #[Test]
    public function an_event_over_several_days_gives_both_ends_and_one_past_midnight_does_not(): void
    {
        $this->sync([
            $this->event('club', 'Holiday club', '2027-01-01 09:30', ['end' => '2027-01-05 12:00']),
            $this->event('watch', 'Late supper', '2027-01-09 22:00', ['end' => '2027-01-10 00:30']),
            $this->event('gone', 'Late party', '2027-01-02 22:00', ['end' => '2027-01-03 00:30']),
        ]);

        $this->assertSame([
            'Holiday club: Friday 1 January to Tuesday 5 January, starting at 9:30am, at the church',
            'Late supper: Saturday 9 January at 10:00pm, at the church',
        ], $this->texts());
    }

    #[Test]
    public function a_date_that_differs_from_the_rest_has_its_own_notice_and_no_date_is_lost(): void
    {
        $this->sync([
            ...$this->prayerMeetings(['2027-01-13' => ['start' => '2027-01-13 20:00'], '2027-01-20' => ['start' => '2027-01-21 19:30'], '2027-01-27' => ['location' => 'Eynsford Baptist Church, Station Road, Eynsford, DA4 0EJ, UK']]),
        ]);

        $this->assertSame([
            'Prayer meeting: Wednesday 6 January, Thursday 21 January and Wednesday 3 February at 7:30pm, at the church',
            'Prayer meeting: Wednesday 13 January at 8:00pm, at the church',
            'Prayer meeting: Wednesday 27 January at 7:30pm, at Eynsford Baptist Church, Station Road, Eynsford',
        ], $this->texts());
    }

    /** @param  array<string, string>  $other */
    #[Test]
    #[DataProvider('secondServices')]
    public function two_events_for_one_service_that_disagree_are_both_in_doubt(array $other, bool $isOtherTentative): void
    {
        $this->sync([$this->event('one', 'Evening service', '2027-01-10 18:30'), $this->event('two', 'Evening service', '2027-01-10 18:30', $other)]);

        $texts = $this->texts();
        $this->assertCount(2, array_filter($texts, fn (string $text): bool => str_starts_with($text, 'Check first') || ($isOtherTentative && str_starts_with($text, 'To be confirmed'))), implode(PHP_EOL, $texts));
    }

    /** @return array<string, array{array<string, string>, bool}> */
    public static function secondServices(): array
    {
        return [
            'at two places' => [['location' => 'Eynsford Baptist Church, Station Road, Eynsford, DA4 0EJ, UK'], false],
            'one not confirmed' => [['status' => 'tentative'], true],
        ];
    }

    /** @param  array<string, string>  $change */
    #[Test]
    #[DataProvider('calledOffOrInDoubt')]
    public function an_event_that_is_off_or_in_doubt_is_never_read_out_as_on(array $change, string $expected): void
    {
        $this->sync($this->prayerMeetings(['2027-01-13' => $change]));

        $this->assertSame(['Prayer meeting: Wednesdays 6, 20 and 27 January and 3 February at 7:30pm, at the church', $expected], $this->texts());
    }

    /** @return array<string, array{array<string, string>, string}> */
    public static function calledOffOrInDoubt(): array
    {
        return [
            'called off in its title' => [['title' => 'Prayer meeting CANCELLED due to snow'], 'Not on: Prayer meeting, Wednesday 13 January at 7:30pm'],
            'none' => [['title' => 'No prayer meeting'], 'Not on: Prayer meeting, Wednesday 13 January at 7:30pm'],
            'cancelled in Google' => [['status' => 'cancelled'], 'Not on: Prayer meeting, Wednesday 13 January at 7:30pm'],
            'perhaps cancelled' => [['title' => 'Prayer meeting cancelled?'], 'Check first: the calendar says “Prayer meeting cancelled?”, Wednesday 13 January at 7:30pm, at the church'],
            'not cancelled' => [['title' => 'Prayer meeting not cancelled'], 'Check first: the calendar says “Prayer meeting not cancelled”, Wednesday 13 January at 7:30pm, at the church'],
            'tentatively off' => [['title' => 'No prayer meeting', 'status' => 'tentative'], 'Check first: the calendar says “No prayer meeting”, Wednesday 13 January at 7:30pm, at the church'],
            'tentative' => [['status' => 'tentative'], 'To be confirmed: Prayer meeting, Wednesday 13 January at 7:30pm, at the church'],
        ];
    }

    #[Test]
    #[DataProvider('separateCancellations')]
    public function the_usual_event_left_beside_a_separate_one_calling_it_off_is_not_read_out_as_on(string $usual, string $separate): void
    {
        $this->sync([$this->event('weekly_20270110T183000Z', $usual, '2027-01-10 18:30'), $this->event('separate', $separate, '2027-01-10 18:30'), $this->event('later', 'Later', '2027-02-20 10:00')]);

        $this->assertContains("Check first: the calendar says “{$usual}”, Sunday 10 January at 6:30pm, at the church", $this->texts());
        $this->assertNotContains("{$usual}: Sunday 10 January at 6:30pm, at the church", $this->texts());
    }

    /** @return array<string, array{string, string}> */
    public static function separateCancellations(): array
    {
        return [
            'a meeting the site knows' => ['Prayer meeting', 'No prayer meeting'],
            'one it does not' => ['Youth group', 'No youth group'],
            'in doubt' => ['Youth group', 'Youth group - may be off'],
            'a Sunday service' => ['Evening service', 'No evening service'],
        ];
    }

    #[Test]
    public function a_title_that_calls_off_only_the_other_service_follows_the_sunday_rule(): void
    {
        $this->sync([$this->event('am', 'Morning service cancelled', '2027-01-10 10:30'), $this->event('pm', 'Evening service (morning service cancelled)', '2027-01-10 18:30')]);
        CalendarEvent::query()->where('google_event_id', 'pm')->update(['meeting_slug' => 'sunday-evenings']);
        app(FillRotaNotices::class)->execute();

        $this->assertSame(['Not on: Morning service, Sunday 10 January at 10:30am', 'Evening service (morning service cancelled): Sunday 10 January at 6:30pm, at the church'], $this->texts());
    }

    #[Test]
    #[DataProvider('places')]
    public function a_home_address_never_goes_into_a_notice(string $title, string $location, string $expected, bool $saysPlaceIsLeftOut): void
    {
        $this->sync([$this->event('one', $title, '2027-01-08 19:00', ['location' => $location])]);

        $this->assertSame([$expected], $this->texts());
        $this->assertSame($saysPlaceIsLeftOut, $this->notices()[0]->hasUnnamedPlace());
        $this->assertStringNotContainsString('Rose', json_encode(RotaNoticeCalendar::query()->sole()->events, JSON_THROW_ON_ERROR));
    }

    /** @return array<string, array{string, string, string, bool}> */
    public static function places(): array
    {
        return [
            'a home' => ['Supper', '12 Rose Lane, Crockenhill, BR8 8XX', 'Supper: Friday 8 January at 7:00pm', true],
            'a home in a street named after a hall' => ['Supper', 'Rose Cottage, Church Hall Road, Swanley', 'Supper: Friday 8 January at 7:00pm', true],
            'a home in the title' => ['Supper at 12 Rose Lane', '', 'Supper: Friday 8 January at 7:00pm', true],
            'a Bible study, always in homes' => ['Bible study: Group 2', '12 Rose Lane', 'Bible study: Group 2: Friday 8 January at 7:00pm', false],
            'a hall' => ['Supper', 'Hextable Village Hall, 3 Main Road, Hextable', 'Supper: Friday 8 January at 7:00pm, at Hextable Village Hall, Hextable', false],
            'nowhere given' => ['Supper', '', 'Supper: Friday 8 January at 7:00pm', false],
        ];
    }

    #[Test]
    public function an_admin_can_add_reword_leave_out_and_put_back_and_a_later_sync_undoes_nothing(): void
    {
        $events = [...$this->prayerMeetings(), $this->event('quiz', 'Quiz', '2027-01-09 19:00'), $this->event('tea', 'Tea', '2027-01-10 16:00')];
        $this->sync($events);

        $page = $this->page()
            ->call('addNotice')->set('text', "  Please bring\n food ")->call('saveNotice')->assertHasNoErrors()->assertSet('editing', '')
            ->call('editNotice', $this->token('Quiz'))->assertSet('text', 'Quiz: Saturday 9 January at 7:00pm, at the church')
            ->set('text', 'Come to the quiz')->call('saveNotice')
            ->call('removeNotice', $this->token('Prayer'));
        $expected = ['Come to the quiz', 'Tea: Sunday 10 January at 4:00pm, at the church', 'Please bring food'];
        $this->assertSame($expected, $this->texts());

        $this->sync($events);
        $this->assertSame($expected, $this->texts());
        $this->assertFalse(array_any($this->notices(), fn (SundayNotice $notice): bool => $notice->isOutOfDate));

        $page->call('putBackNotice', $this->token('Prayer'))->call('useCalendarWords', $this->token('Come to'));
        $this->assertSame([self::PRAYERS, 'Quiz: Saturday 9 January at 7:00pm, at the church', $expected[1], $expected[2]], $this->texts());
        $page->call('removeNotice', $this->token('Please'))->call('putBackNotice', $this->token('Please'));
        $this->assertContains('Please bring food', $this->texts());

        $this->assertEquals([
            [null, 'Please bring food'],
            ['Quiz: Saturday 9 January at 7:00pm, at the church', 'Come to the quiz'],
            [self::PRAYERS, 'Removed'],
            ['Removed', self::PRAYERS],
            ['Come to the quiz', 'Quiz: Saturday 9 January at 7:00pm, at the church'],
            ['Please bring food', 'Removed'],
            ['Removed', 'Please bring food'],
        ], RotaChange::query()->orderBy('id')->get()->map(fn (RotaChange $change): array => [$change->changes[0]['from'], $change->changes[0]['to']])->all());
        $this->assertNull($this->sunday->refresh()->latestChange, 'A notice is not a change to the Sunday\'s own note.');
        $this->assertSame(1, $this->sunday->version);
    }

    #[Test]
    public function an_edit_is_kept_and_marked_when_its_event_moves_or_is_called_off_and_saving_it_again_clears_the_mark(): void
    {
        $this->sync($this->prayerMeetings());
        $page = $this->page()->call('editNotice', $this->token('Prayer'))->set('text', 'Come and pray on Wednesdays')->call('saveNotice')->assertDontSee('Check before reading out');

        $this->sync($this->prayerMeetings(['2027-01-13' => ['title' => 'Prayer meeting cancelled'], '2027-01-20' => ['start' => '2027-01-21 20:00']]));

        $this->assertSame(['Come and pray on Wednesdays'], $this->texts());
        $page->call('$refresh')->assertSeeInOrder([
            'Check before reading out',
            'The calendar now says: Prayer meeting: Wednesdays 6 and 27 January and 3 February at 7:30pm, at the church. Not on: Prayer meeting, Wednesday 13 January at 7:30pm. Prayer meeting: Thursday 21 January at 8:00pm, at the church',
            'Come and pray on Wednesdays',
        ]);

        $page->call('editNotice', $this->token('Come'))->call('saveNotice')->assertDontSee('Check before reading out')->assertSee('Come and pray on Wednesdays');

        $this->sync([$this->event('later', 'Later', '2027-02-20 10:00')]);
        $this->assertSame(['Come and pray on Wednesdays'], $this->texts());
        $page->call('$refresh')->assertSee('The calendar no longer has this in these dates.');
        $page->call('editNotice', $this->token('Come'))->set('text', 'Pray at home')->call('saveNotice')->assertDontSee('Check before reading out')->assertSee('Added by hand');
    }

    #[Test]
    public function an_edit_follows_its_dates_when_the_rest_of_the_series_is_changed_and_gets_new_ids(): void
    {
        $this->sync($this->prayerMeetings());
        $this->page()->call('removeNotice', $this->token('Prayer'));

        $events = $this->prayerMeetings();
        foreach (['2027-01-20', '2027-01-27', '2027-02-03'] as $index => $date) {
            $day = str_replace('-', '', $date);
            $events[$index + 2] = $this->event("prayer_R20270120T193000_{$day}T200000Z", 'Prayer meeting', "{$date} 20:00");
        }
        $this->sync($events);

        $this->assertSame([], $this->texts());
        $page = $this->page()->assertSee('Check before reading out')->assertSee('Still leave out');
        $page->call('removeNotice', $this->token('Prayer'))->assertDontSee('Check before reading out')->assertSee('Removed → Removed (kept after the calendar changed)');
        $this->assertSame([], $this->texts());
    }

    #[Test]
    public function words_written_before_the_calendar_changed_are_not_put_back_as_if_they_still_held(): void
    {
        $this->sync($this->prayerMeetings());
        $page = $this->page()->call('editNotice', $this->token('Prayer'))->set('text', 'Every Wednesday')->call('saveNotice');
        $this->sync($this->prayerMeetings(['2027-01-13' => ['title' => 'No prayer meeting']]));

        $page->call('removeNotice', $this->token('Every'));
        $page->call('putBackNotice', array_first($this->notices())->token);

        $this->assertNotContains('Every Wednesday', $this->texts());
        $this->assertContains('Not on: Prayer meeting, Wednesday 13 January at 7:30pm', $this->texts());
    }

    #[Test]
    public function a_deleted_event_goes_once_a_whole_sync_shows_it_has(): void
    {
        $this->sync([...$this->prayerMeetings(), $this->event('quiz', 'Quiz', '2027-01-09 19:00')]);
        $this->sync($this->prayerMeetings());

        $this->assertSame([self::PRAYERS], $this->texts());
    }

    #[Test]
    public function an_event_moved_out_of_the_month_is_not_mistaken_for_one_the_sync_missed(): void
    {
        $this->sync([$this->event('quiz', 'Quiz', '2027-02-01 19:00')]);
        $this->sync([$this->event('quiz', 'Quiz', '2027-02-20 19:00')]);

        $this->assertSame([], $this->texts());
    }

    #[Test]
    public function an_event_made_private_goes(): void
    {
        $quiz = $this->event('quiz', 'Quiz', '2027-01-09 19:00');
        $this->sync([...$this->prayerMeetings(), $quiz]);
        $quiz->googleEvent->setVisibility('private');
        $this->sync([...$this->prayerMeetings(), $quiz]);

        $this->assertSame([self::PRAYERS], $this->texts());
    }

    #[Test]
    public function an_event_made_private_goes_even_when_nothing_later_is_left_in_the_calendar(): void
    {
        $prayers = $this->event('prayers', 'Prayers', '2027-01-06 19:30');
        $quiz = $this->event('quiz', 'Quiz', '2027-01-20 19:00');
        $this->sync([$prayers, $quiz]);
        $quiz->googleEvent->setVisibility('private');
        $this->sync([$prayers, $quiz]);

        $this->assertSame(['Prayers: Wednesday 6 January at 7:30pm, at the church'], $this->texts());
    }

    #[Test]
    public function a_date_that_could_not_be_copied_warns_until_it_can_be(): void
    {
        $later = RotaSunday::factory()->create(['date' => '2027-01-31']);
        $beyond = $this->event('beyond', 'Beyond', '2027-03-10 10:00');
        $this->sync([...$this->prayerMeetings(), $beyond]);
        $this->travel(4)->hours();

        // Its title is too long to store, so the earlier copy stays, and what the calendar says now is not known.
        $failed = $this->prayerMeetings();
        $failed[1] = $this->event('prayer_20270113T193000Z', str_repeat('No prayer meeting ', 200), '2027-01-13 19:30');
        $this->sync([...$failed, $beyond]);

        $this->page()->assertSee('could not all be copied')->assertSee(self::PRAYERS);
        $this->page($later)->assertDontSeeHtml('data-notices-warning');

        // Filling in again without a sync learns nothing new.
        app(FillRotaNotices::class)->execute();
        $this->page()->assertSee('could not all be copied');

        $this->sync([...$this->prayerMeetings(), $beyond]);
        $this->page()->assertDontSeeHtml('data-notices-warning');
    }

    #[Test]
    public function an_all_day_event_which_is_never_copied_does_not_warn_but_one_that_was_copied_before_does(): void
    {
        $allDay = $this->event('camp', 'Camp', '2027-01-15 09:00');
        $allDay->googleEvent->setStart(new EventDateTime(['date' => '2027-01-15']));
        $allDay->googleEvent->setEnd(new EventDateTime(['date' => '2027-01-16']));

        $this->sync([...$this->prayerMeetings(), $allDay]);
        $this->page()->assertDontSeeHtml('data-notices-warning');

        $this->sync([...$this->prayerMeetings(), $this->event('camp', 'Camp', '2027-01-15 09:00')]);
        $this->sync([...$this->prayerMeetings(), $allDay]);
        $this->page()->assertSee('could not all be copied');
    }

    #[Test]
    public function a_sync_that_fails_comes_back_empty_or_is_cut_short_takes_nothing_away(): void
    {
        $this->sync($this->prayerMeetings());
        $kept = RotaNoticeCalendar::query()->sole()->toArray();

        $service = $this->syncService();
        $service->shouldReceive('fetchEventsFromGoogle')->andThrow(new RuntimeException('Google is down'));
        try {
            $service->syncFromGoogleCalendar();
            $this->fail('The sync should have failed.');
        } catch (RuntimeException) {
            $this->assertEquals($kept, RotaNoticeCalendar::query()->sole()->toArray());
        }

        $this->travel(4)->hours();
        $this->sync([]);
        $this->assertDatabaseCount('calendar_events', 0);
        $this->assertSame([self::PRAYERS], $this->texts());
        $this->assertEquals($kept['read_at'], RotaNoticeCalendar::query()->sole()->toArray()['read_at'], 'It was not read in full.');

        $this->sync(array_slice($this->prayerMeetings(), 0, 2));
        $this->assertSame([self::PRAYERS], $this->texts());

        // Everything is back, and nothing is said twice.
        $this->sync($this->prayerMeetings());
        $this->assertSame([self::PRAYERS], $this->texts());
    }

    #[Test]
    public function an_incomplete_sync_brings_changes_but_takes_nothing_away(): void
    {
        $this->sync([...$this->prayerMeetings(), $this->event('quiz', 'Quiz', '2027-01-09 19:00')]);

        // An event with no readable day leaves no record of a whole sync.
        $broken = $this->event('broken', 'Broken', '2027-01-15 19:00');
        $broken->googleEvent->setStart(new EventDateTime);
        $this->sync([...$this->prayerMeetings(['2027-01-13' => ['title' => 'No prayer meeting']]), $broken]);

        $this->assertDatabaseCount('calendar_syncs', 0);
        $this->assertContains('Quiz: Saturday 9 January at 7:00pm, at the church', $this->texts());
        $this->assertContains('Not on: Prayer meeting, Wednesday 13 January at 7:30pm', $this->texts());
    }

    #[Test]
    public function an_old_sync_leaves_the_notices_and_warns(): void
    {
        $this->page()->assertSee('not filled in from the church calendar yet');
        $this->sync($this->prayerMeetings());
        $this->page()->assertDontSeeHtml('data-notices-warning');

        $this->travel(25)->hours();
        $this->page()->assertSeeHtml('data-notices-warning')->assertSee('last copied in full on 30 December at 12:00pm')->assertSee(self::PRAYERS);
        $this->assertSame([self::PRAYERS], $this->texts());
    }

    #[Test]
    public function a_tentative_event_calling_the_usual_one_off_puts_it_in_doubt(): void
    {
        $this->sync([$this->event('one', 'Prayer meeting', '2027-01-13 19:30'), $this->event('two', 'No prayer meeting', '2027-01-13 19:30', ['status' => 'tentative'])]);

        $texts = $this->texts();
        $this->assertCount(2, array_filter($texts, fn (string $text): bool => str_starts_with($text, 'Check first')), implode(PHP_EOL, $texts));
    }

    /** A sync that left out an event without knowing its day keeps no record of what it copied. */
    #[Test]
    public function a_sync_with_no_record_of_what_it_left_out_warns(): void
    {
        $this->sync($this->prayerMeetings());
        CalendarSync::query()->delete();

        $this->page()->assertSee('could not all be copied')->assertSee(self::PRAYERS);
    }

    #[Test]
    public function a_failure_to_fill_the_notices_does_not_fail_the_sync(): void
    {
        $this->mock(FillRotaNotices::class)->shouldReceive('execute')->once()->andThrow(new RuntimeException('No'));

        $this->sync($this->prayerMeetings());

        $this->assertDatabaseCount('calendar_events', 6);
        $this->assertSame(1, CalendarSync::query()->count());
    }

    #[Test]
    public function a_past_sunday_keeps_what_it_had_and_cannot_be_changed(): void
    {
        $this->sync($this->prayerMeetings());
        $page = $this->page()->call('editNotice', $this->token('Prayer'))->set('text', 'Too late');

        $this->travelTo(CarbonImmutable::parse('2027-01-03 23:30', 'Europe/London'));
        $this->sync($this->prayerMeetings(['2027-01-13' => ['title' => 'No prayer meeting']]));
        $this->assertCount(2, $this->texts());

        $this->travelTo(CarbonImmutable::parse('2027-01-04 00:30', 'Europe/London'));
        $this->sync([$this->event('new', 'Something new', '2027-01-20 10:00'), $this->event('later', 'Later', '2027-02-20 10:00')]);

        $this->assertCount(2, $this->texts());
        $page->call('saveNotice');
        $this->page()->call('removeNotice', $this->token('Prayer'))->assertDontSee('Add a notice')->assertDontSee('Leave out')->assertSee('As they were when this Sunday passed');
        $this->assertDatabaseCount('rota_notices', 0);
    }

    #[Test]
    public function a_past_sunday_that_never_had_notices_says_so(): void
    {
        $past = RotaSunday::factory()->create(['date' => '2026-12-20']);
        $this->sync([$this->event('old', 'Carols', '2026-12-20 18:30'), ...$this->prayerMeetings()]);

        $this->page($past)->assertSee('No notices were kept for this Sunday.')->assertDontSee('Carols');
    }

    #[Test]
    public function a_sunday_added_to_the_rota_is_filled_at_once_unless_the_calendar_does_not_reach_it(): void
    {
        $this->sync($this->prayerMeetings());

        app(AddRotaSundays::class)->execute(RotaDateRange::between('2027-01-10', '2027-02-14'));

        $this->assertSame(['Prayer meeting: Wednesdays 20 and 27 January and 3 and 10 February at 7:30pm, at the church'], $this->texts(RotaSunday::query()->whereDate('date', '2027-01-17')->sole()));
        $beyond = RotaSunday::query()->whereDate('date', '2027-02-14')->sole();
        $this->assertDatabaseMissing('rota_notice_calendars', ['rota_sunday_id' => $beyond->id]);
        $this->page($beyond)->assertSee('copied a year ahead');
    }

    #[Test]
    public function a_change_to_a_notice_somebody_else_or_the_calendar_has_just_changed_is_refused_and_the_words_are_shown(): void
    {
        $this->sync($this->prayerMeetings());
        $mine = $this->page()->call('editNotice', $this->token('Prayer'));
        $token = $this->token('Prayer');
        $this->page()->call('editNotice', $token)->set('text', 'Theirs')->call('saveNotice');

        $mine->set('text', 'Mine')->call('saveNotice')->assertSee('This notice has changed since you opened it')->assertSee('Mine');
        $this->page()->call('removeNotice', $token);
        $this->assertSame(['Theirs'], $this->texts());

        $mine = $this->page()->call('editNotice', $this->token('Theirs'));
        $this->sync($this->prayerMeetings(['2027-01-13' => ['title' => 'No prayer meeting']]));
        $mine->set('text', 'Mine')->call('saveNotice')->assertSee('This notice has changed since you opened it');
        $this->assertSame(['Theirs'], $this->texts());
        $this->assertDatabaseCount('rota_changes', 1);
    }

    #[Test]
    public function a_blank_or_overlong_notice_is_refused_and_an_unchanged_one_saves_nothing(): void
    {
        $this->sync($this->prayerMeetings());

        $this->page()->call('addNotice')->set('text', '  ')->call('saveNotice')->assertHasErrors('text')
            ->set('text', str_repeat('a', 1001))->call('saveNotice')->assertHasErrors('text')
            ->call('editNotice', $this->token('Prayer'))->call('saveNotice')->assertHasNoErrors()->assertSet('editing', '');

        $this->assertDatabaseCount('rota_notices', 0);
        $this->assertDatabaseCount('rota_changes', 0);
    }

    #[Test]
    public function notices_found_in_a_past_services_email_are_left_alone(): void
    {
        $service = ChurchService::factory()->create(['date' => self::SUNDAY, 'service' => 'morning', 'notices' => 'From the email']);

        $this->sync($this->prayerMeetings());
        $this->page()->call('removeNotice', $this->token('Prayer'));

        $this->assertSame('From the email', $service->refresh()->notices);
    }

    #[Test]
    public function the_page_and_its_notices_are_for_admins_and_opening_it_writes_nothing(): void
    {
        $this->sync($this->prayerMeetings());
        Livewire::test(ShowRotaSunday::class, ['date' => self::SUNDAY])->assertSeeLivewire(EditRotaNotices::class);
        $this->assertDatabaseCount('rota_notices', 0);

        $this->actingAs(User::factory()->create());
        $this->get(route('admin.rota.show', self::SUNDAY))->assertForbidden();
    }

    #[Test]
    public function the_rota_links_to_the_notices_of_coming_sundays_only(): void
    {
        RotaSunday::factory()->create(['date' => '2026-12-27']);

        $this->get(route('admin.rota.index'))
            ->assertSee(route('admin.rota.show', self::SUNDAY).'#notices', false)
            ->assertDontSee(route('admin.rota.show', '2026-12-27').'#notices', false);
    }

    /**
     * @param  array<string, array<string, string>>  $changes  By usual date
     * @return list<Event>
     */
    private function prayerMeetings(array $changes = []): array
    {
        return array_map(fn (string $date): Event => $this->event(
            'prayer_'.str_replace('-', '', $date).'T193000Z',
            $changes[$date]['title'] ?? 'Prayer meeting',
            $changes[$date]['start'] ?? "{$date} 19:30",
            $changes[$date] ?? [],
        ), ['2027-01-06', '2027-01-13', '2027-01-20', '2027-01-27', '2027-02-03', '2027-02-10']);
    }

    /** @param  array<string, string>  $details  `end`, `location` or `status` */
    private function event(string $id, string $title, string $start, array $details = []): Event
    {
        $starts = Carbon::parse($start, 'Europe/London')->setTimezone('Europe/London');
        $event = new Event;
        $event->id = $id;
        $event->name = $title;
        $event->location = $details['location'] ?? self::CHURCH;
        $event->startDateTime = $starts;
        $event->endDateTime = isset($details['end']) ? Carbon::parse($details['end'], 'Europe/London') : $starts->copy()->addHour();
        $event->status = $details['status'] ?? 'confirmed';

        return $event;
    }

    /** @param  list<Event>  $events */
    private function sync(array $events): void
    {
        $service = $this->syncService();
        $service->shouldReceive('fetchEventsFromGoogle')->once()->andReturn(collect($events));
        $service->syncFromGoogleCalendar();
    }

    private function syncService(): GoogleCalendarSyncService&Mockery\MockInterface
    {
        /** @var GoogleCalendarSyncService&Mockery\MockInterface $service */
        $service = Mockery::mock(GoogleCalendarSyncService::class, [app(PublicMeetingReadModelCache::class), app(FillRotaNotices::class)])
            ->makePartial()
            ->shouldAllowMockingProtectedMethods();

        return $service;
    }

    /** @return list<SundayNotice> */
    private function notices(?RotaSunday $sunday = null): array
    {
        return app(SundayNotices::class)->for($sunday ?? $this->sunday);
    }

    /** @return list<string> */
    private function texts(?RotaSunday $sunday = null): array
    {
        return array_column(array_filter($this->notices($sunday), fn (SundayNotice $notice): bool => ! $notice->isRemoved), 'text');
    }

    private function token(string $startsWith): string
    {
        return array_find($this->notices(), fn (SundayNotice $notice): bool => str_starts_with($notice->text, $startsWith))->token ?? $this->fail("No notice starts with “{$startsWith}”.");
    }

    private function page(?RotaSunday $sunday = null): Testable
    {
        return Livewire::test(EditRotaNotices::class, ['sundayId' => ($sunday ?? $this->sunday)->id]);
    }
}
