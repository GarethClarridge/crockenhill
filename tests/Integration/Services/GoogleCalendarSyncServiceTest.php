<?php

declare(strict_types=1);

namespace Tests\Integration\Services;

use App\Actions\FillRotaNotices;
use App\Exceptions\CalendarSyncAlreadyRunning;
use App\Models\CalendarEvent;
use App\Models\CalendarSync;
use App\Models\Meeting;
use App\Services\Calendar\GoogleCalendarSyncService;
use App\Services\Public\PublicMeetingReadModelCache;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use Spatie\GoogleCalendar\Event;
use Tests\TestCase;

class GoogleCalendarSyncServiceTest extends TestCase
{
    use RefreshDatabase;

    private GoogleCalendarSyncService $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->service = app(GoogleCalendarSyncService::class);
    }

    #[Test]
    public function it_syncs_one_off_events_as_uncategorized_when_no_meeting_matches(): void
    {
        $event = $this->makeGoogleEvent(
            id: 'one-off-event',
            name: 'Church Picnic',
        );

        $calendarEvent = $this->service->syncSingleEvent($event);

        $this->assertNull($calendarEvent->meeting_slug);
        $this->assertTrue($calendarEvent->is_categorized_automatically);
    }

    #[Test]
    public function it_preserves_manual_categorization_while_updating_google_fields(): void
    {
        Meeting::factory()->create(['slug' => 'pattern-meeting']);
        Meeting::factory()->create(['slug' => 'manual-meeting']);
        config(['calendar.meeting_patterns' => [
            'pattern-meeting' => [
                'patterns' => ['Bible study'],
                'case_insensitive' => true,
            ],
        ]]);

        CalendarEvent::factory()->create([
            'google_event_id' => 'manual-event',
            'meeting_slug' => 'manual-meeting',
            'title' => 'Old title',
            'is_categorized_automatically' => false,
        ]);

        $event = $this->makeGoogleEvent(
            id: 'manual-event',
            name: 'Bible Study Updated',
        );

        $calendarEvent = $this->service->syncSingleEvent($event);

        $this->assertSame('manual-meeting', $calendarEvent->meeting_slug);
        $this->assertFalse($calendarEvent->is_categorized_automatically);
        $this->assertSame('Bible Study Updated', $calendarEvent->title);
    }

    #[Test]
    public function it_recategorizes_automatically_categorized_events_from_patterns(): void
    {
        Meeting::factory()->create(['slug' => 'pattern-meeting']);
        config(['calendar.meeting_patterns' => [
            'pattern-meeting' => [
                'patterns' => ['Bible study'],
                'case_insensitive' => true,
            ],
        ]]);

        CalendarEvent::factory()->create([
            'google_event_id' => 'automatic-event',
            'meeting_slug' => null,
            'is_categorized_automatically' => true,
        ]);

        $calendarEvent = $this->service->syncSingleEvent($this->makeGoogleEvent(
            id: 'automatic-event',
            name: 'Bible Study Updated',
        ));

        $this->assertSame('pattern-meeting', $calendarEvent->meeting_slug);
        $this->assertTrue($calendarEvent->is_categorized_automatically);
    }

    #[Test]
    public function it_does_not_delete_local_event_when_single_event_fails_to_process(): void
    {
        // A local event that Google returned but whose processing threw an exception.
        // Before the fix, this event would be deleted because it was never added to
        // $processedEventIds. After the fix, $seenUpstreamIds protects it.
        CalendarEvent::factory()->create([
            'google_event_id' => 'event-that-fails',
            'start_datetime' => now()->addDays(7),
            'end_datetime' => now()->addDays(7)->addHour(),
        ]);

        $fakeGoogleEvent = $this->makeGoogleEvent(id: 'event-that-fails', name: 'Failing Event');

        $service = $this->partiallyMockedService();

        $service->shouldReceive('fetchEventsFromGoogle')
            ->once()
            ->andReturn(collect([$fakeGoogleEvent]));

        $service->shouldReceive('syncSingleEvent')
            ->with($fakeGoogleEvent)
            ->andThrow(new \Exception('Simulated processing failure'));

        $service->syncFromGoogleCalendar();

        $this->assertDatabaseHas('calendar_events', ['google_event_id' => 'event-that-fails']);
    }

    #[Test]
    public function it_deletes_events_genuinely_removed_from_google(): void
    {
        // A local event that Google no longer returns — it was truly deleted upstream.
        CalendarEvent::factory()->create([
            'google_event_id' => 'removed-from-google',
            'start_datetime' => now()->addDays(7),
            'end_datetime' => now()->addDays(7)->addHour(),
        ]);

        $service = $this->partiallyMockedService();

        $service->shouldReceive('fetchEventsFromGoogle')
            ->once()
            ->andReturn(collect([]));

        $service->syncFromGoogleCalendar();

        $this->assertDatabaseMissing('calendar_events', ['google_event_id' => 'removed-from-google']);
    }

    #[Test]
    public function it_forgets_the_public_meeting_read_model_when_google_removals_are_bulk_deleted(): void
    {
        $meeting = Meeting::factory()->create(['slug' => 'bulk-delete-meeting']);
        $event = CalendarEvent::factory()->create([
            'google_event_id' => 'removed-from-google',
            'meeting_slug' => 'bulk-delete-meeting',
            'status' => 'confirmed',
            'start_datetime' => now()->addDays(7),
            'end_datetime' => now()->addDays(7)->addHour(),
        ]);

        $cache = app(PublicMeetingReadModelCache::class);
        $warmReadModel = $cache->get($meeting);
        $this->assertTrue(
            $warmReadModel->upcomingEvents->contains('id', $event->id),
            'expected the warmed read model to contain the upcoming event',
        );

        $service = $this->partiallyMockedService();
        $service->shouldReceive('fetchEventsFromGoogle')
            ->once()
            ->andReturn(collect([]));

        $service->syncFromGoogleCalendar();

        $refreshedReadModel = $cache->get($meeting->refresh());
        $this->assertFalse(
            $refreshedReadModel->upcomingEvents->contains('id', $event->id),
            'expected the bulk-deleted event to be evicted from the public meeting read model',
        );
    }

    #[Test]
    public function it_locks_the_existing_row_inside_a_transaction_while_deciding_categorisation(): void
    {
        CalendarEvent::factory()->create([
            'google_event_id' => 'locked-event',
            'is_categorized_automatically' => true,
        ]);

        $baseTransactionLevel = DB::transactionLevel();

        /** @var list<array{sql: string, level: int}> $queries */
        $queries = [];
        DB::listen(function ($query) use (&$queries): void {
            $queries[] = ['sql' => $query->sql, 'level' => DB::transactionLevel()];
        });

        $this->service->syncSingleEvent($this->makeGoogleEvent(
            id: 'locked-event',
            name: 'Church Picnic',
        ));

        $lockedRead = collect($queries)->first(
            fn (array $query): bool => str_contains($query['sql'], 'calendar_events')
                && str_contains(strtolower($query['sql']), 'for update'),
        );

        $this->assertNotNull(
            $lockedRead,
            'expected the sync to read the existing row with a pessimistic lock (select ... for update)',
        );
        $this->assertGreaterThan(
            $baseTransactionLevel,
            $lockedRead['level'],
            'expected the locked read to run inside the sync transaction',
        );
    }

    #[Test]
    public function it_keeps_projector_notices_off_the_website_and_excludes_private_and_redacted_events_from_both(): void
    {
        $this->travelTo(Carbon::parse('2026-03-10 10:00:00'));
        foreach (['moved-projector', 'now-private', 'redacted'] as $id) {
            CalendarEvent::factory()->create([
                'google_event_id' => $id,
                'title' => 'Old public copy '.$id,
                'start_datetime' => now()->addDays(5),
                'end_datetime' => now()->addDays(5)->addHour(),
            ]);
        }

        $private = $this->makeGoogleEvent('now-private', '[projector:trustees-meeting] A private meeting');
        $private->googleEvent->setVisibility('private');
        $unknown = $this->makeGoogleEvent('unknown', '[projector:unknown] Never publish');
        $service = $this->partiallyMockedService();
        $service->shouldReceive('fetchEventsFromGoogle')->once()->andReturn(collect([
            $this->makeGoogleEvent('moved-projector', '[projector:members-meeting] Members’ meeting'),
            $this->makeGoogleEvent('trustees', '[projector:trustees-meeting] An internal title'),
            $private,
            $unknown,
            $this->makeGoogleEvent('redacted', ' Busy '),
            $this->makeGoogleEvent('visible', 'A public event'),
        ]));

        $service->syncFromGoogleCalendar();

        foreach (['moved-projector', 'trustees', 'now-private', 'unknown', 'redacted'] as $id) {
            $this->assertDatabaseMissing('calendar_events', ['google_event_id' => $id]);
        }
        $this->assertDatabaseHas('calendar_events', ['google_event_id' => 'visible']);
        $this->assertDatabaseCount('projector_calendar_slots', 2);

        $this->withoutVite();
        $this->get('/calendar')->assertOk()
            ->assertSee('A public event')
            ->assertDontSee('Old public copy')
            ->assertDontSee('Members’ meeting')
            ->assertDontSee('An internal title');
        $this->get('/api/notices/calendar')->assertOk()
            ->assertSee('"members-meeting":[{"start":"2026-03-15T10:00","end":"2026-03-15T11:00"}]', false)
            ->assertSee('"trustees-meeting":[{"start":"2026-03-15T10:00","end":"2026-03-15T11:00"}]', false)
            ->assertDontSee('A private meeting')
            ->assertDontSee('An internal title')
            ->assertDontSee('Calendar event description')
            ->assertDontSee('Church hall');
    }

    #[Test]
    public function it_clears_a_projector_slot_if_the_event_later_becomes_private(): void
    {
        $this->travelTo(Carbon::parse('2026-03-10 10:00:00'));
        $event = $this->makeGoogleEvent('trustees', '[projector:trustees-meeting] Trustees');
        $first = $this->partiallyMockedService();
        $first->shouldReceive('fetchEventsFromGoogle')->once()->andReturn(collect([$event]));
        $first->syncFromGoogleCalendar();
        $this->get('/api/notices/calendar')->assertOk()->assertSee('trustees-meeting');

        $event->googleEvent->setVisibility('private');
        $second = $this->partiallyMockedService();
        $second->shouldReceive('fetchEventsFromGoogle')->once()->andReturn(collect([$event]));
        $second->syncFromGoogleCalendar();

        $this->assertDatabaseCount('projector_calendar_slots', 0);
        $this->get('/api/notices/calendar')->assertOk()->assertDontSee('trustees-meeting');
    }

    #[Test]
    public function it_saves_the_other_events_and_counts_the_one_that_failed(): void
    {
        $this->travelTo(Carbon::parse('2026-03-10 10:00:00'));
        CalendarEvent::factory()->create([
            'google_event_id' => 'broken',
            'title' => 'Old copy',
            'start_datetime' => now()->addDays(5),
            'end_datetime' => now()->addDays(5)->addHour(),
        ]);

        $broken = $this->makeGoogleEvent('broken', 'Broken event');
        $broken->googleEvent->getStart()->setDateTime(null);
        $service = $this->serviceReturning($broken, $this->makeGoogleEvent('good', 'Good event'));

        $report = $service->syncFromGoogleCalendar();

        $this->assertSame(1, $report['processed_events']);
        $this->assertSame(1, $report['skipped_events']);
        $this->assertSame(0, $report['deleted_events']);
        $this->assertDatabaseHas('calendar_events', ['google_event_id' => 'good']);
        $this->assertDatabaseHas('calendar_events', ['google_event_id' => 'broken', 'title' => 'Old copy']);
    }

    #[Test]
    public function it_carries_on_after_an_event_raises_a_php_error(): void
    {
        $broken = $this->makeGoogleEvent('broken', 'Broken event');
        $good = $this->makeGoogleEvent('good', 'Good event');
        $service = $this->serviceReturning($broken, $good);
        $service->shouldReceive('syncSingleEvent')->with($broken)->andThrow(new \TypeError('Simulated type error'));
        $service->shouldReceive('syncSingleEvent')->with($good)->andReturn(new CalendarEvent);

        $report = $service->syncFromGoogleCalendar();

        $this->assertSame(1, $report['processed_events']);
        $this->assertSame(1, $report['skipped_events']);
    }

    #[Test]
    public function it_skips_an_all_day_event_with_a_plain_reason_and_keeps_its_existing_copy(): void
    {
        $this->travelTo(Carbon::parse('2026-03-10 10:00:00'));
        CalendarEvent::factory()->create([
            'google_event_id' => 'all-day',
            'start_datetime' => now()->addDays(5),
            'end_datetime' => now()->addDays(5)->addHour(),
        ]);
        $event = new Event;
        $event->id = 'all-day';
        $event->name = 'Church holiday';
        $event->startDate = Carbon::parse('2026-03-15');
        $event->endDate = Carbon::parse('2026-03-16');
        Log::spy();

        $report = $this->serviceReturning($event)->syncFromGoogleCalendar();

        $this->assertSame(1, $report['skipped_events']);
        $this->assertDatabaseHas('calendar_events', ['google_event_id' => 'all-day']);
        Log::shouldHaveReceived('warning')->once()->withArgs(
            fn (string $message, array $context): bool => $context['event_id'] === 'all-day'
                && str_contains($context['error'], 'All-day events are not supported')
        );
    }

    #[Test]
    public function it_records_the_uk_days_on_which_it_left_out_an_event(): void
    {
        $this->travelTo(Carbon::parse('2026-07-01 10:00:00'));
        CalendarEvent::factory()->create(['google_event_id' => 'fails', 'start_datetime' => '2026-07-26 18:00:00', 'end_datetime' => '2026-07-26 19:00:00']);

        // 11.30pm UTC on Saturday is 12.30am on Sunday here. It ends as Monday begins.
        $private = $this->makeGoogleEvent('private', 'Private');
        $private->googleEvent->setVisibility('private');
        $private->googleEvent->getStart()->setDateTime('2026-07-04T23:30:00Z');
        $private->googleEvent->getEnd()->setDateTime('2026-07-06T00:00:00+01:00');
        $busy = $this->makeGoogleEvent('busy', 'Busy');
        $busy->startDateTime = Carbon::parse('2026-07-08 18:00:00');
        $busy->endDateTime = Carbon::parse('2026-07-08 19:00:00');
        $allDay = new Event;
        $allDay->id = 'all-day';
        $allDay->name = 'Church weekend';
        $allDay->startDate = Carbon::parse('2026-07-11');
        $allDay->endDate = Carbon::parse('2026-07-13');
        $fails = new Event;
        $fails->id = 'fails';
        $fails->name = 'Now all day';
        $fails->startDate = Carbon::parse('2026-07-20');
        $fails->endDate = Carbon::parse('2026-07-21');

        $this->serviceReturning($private, $busy, $allDay, $fails,
            $this->makeGoogleEvent('projector', '[projector:members-meeting] Members’ meeting'),
            $this->makeGoogleEvent('visible', 'A public event'),
        )->syncFromGoogleCalendar();

        $sync = CalendarSync::query()->sole();
        $this->assertSame('2026-07-01 10:00:00', $sync->synced_at->toDateTimeString());
        $this->assertSame(['2026-07-05', '2026-07-08', '2026-07-11', '2026-07-12', '2026-07-20', '2026-07-26'], $sync->skipped_dates);

        // The next full sync starts afresh.
        $this->travel(4)->hours();
        $this->serviceReturning()->syncFromGoogleCalendar();
        $this->assertSame([], CalendarSync::query()->sole()->skipped_dates);
    }

    #[Test]
    public function it_vouches_for_no_day_after_leaving_out_an_event_whose_day_it_cannot_read(): void
    {
        CalendarSync::factory()->create();
        $undated = $this->makeGoogleEvent('undated', 'Busy');
        $undated->googleEvent->getStart()->setDateTime('not a time');

        $this->serviceReturning($undated)->syncFromGoogleCalendar();

        $this->assertDatabaseCount('calendar_syncs', 0);
    }

    #[Test]
    public function a_failed_fetch_leaves_the_last_sync_and_its_time_alone(): void
    {
        CalendarSync::factory()->create(['synced_at' => '2026-07-01 06:00:00', 'skipped_dates' => ['2026-07-05']]);
        $service = $this->partiallyMockedService();
        $service->shouldReceive('fetchEventsFromGoogle')->once()->andThrow(new \Exception('Google is unavailable'));

        try {
            $service->syncFromGoogleCalendar();
        } catch (\Exception) {
        }

        $sync = CalendarSync::query()->sole();
        $this->assertSame('2026-07-01 06:00:00', $sync->synced_at->toDateTimeString());
        $this->assertSame(['2026-07-05'], $sync->skipped_dates);
    }

    #[Test]
    public function it_counts_projector_notices_with_unusable_times_as_skipped(): void
    {
        $missing = $this->makeGoogleEvent('missing', '[projector:members-meeting] Members');
        $missing->googleEvent->getStart()->setDateTime(null);
        $backwards = $this->makeGoogleEvent('backwards', '[projector:members-meeting] Members');
        $backwards->endDateTime = Carbon::create(2026, 3, 15, 9, 0, 0);
        $unreadable = $this->makeGoogleEvent('unreadable', '[projector:trustees-meeting] Trustees');
        $unreadable->googleEvent->getStart()->setDateTime('not a time');
        $good = $this->makeGoogleEvent('good', '[projector:trustees-meeting] Trustees');

        $report = $this->serviceReturning($missing, $backwards, $unreadable, $good)->syncFromGoogleCalendar();

        $this->assertSame(3, $report['skipped_events']);
        $this->assertDatabaseCount('projector_calendar_slots', 1);
    }

    #[Test]
    public function it_does_not_start_while_another_sync_holds_the_lock(): void
    {
        Cache::lock(GoogleCalendarSyncService::LOCK_NAME, GoogleCalendarSyncService::LOCK_SECONDS)->get();
        $service = $this->partiallyMockedService();
        $service->shouldNotReceive('fetchEventsFromGoogle');

        $this->expectException(CalendarSyncAlreadyRunning::class);

        $service->syncFromGoogleCalendar();
    }

    #[Test]
    public function it_releases_the_lock_after_a_run_and_after_a_failed_fetch(): void
    {
        $this->serviceReturning()->syncFromGoogleCalendar();

        $failing = $this->partiallyMockedService();
        $failing->shouldReceive('fetchEventsFromGoogle')->once()->andThrow(new \Exception('Google is unavailable'));

        try {
            $failing->syncFromGoogleCalendar();
            $this->fail('The fetch failure should have been thrown.');
        } catch (\Exception $e) {
            $this->assertSame('Google is unavailable', $e->getMessage());
        }

        $this->serviceReturning()->syncFromGoogleCalendar();
    }

    #[Test]
    public function a_lock_left_by_a_stuck_run_expires(): void
    {
        Cache::lock(GoogleCalendarSyncService::LOCK_NAME, GoogleCalendarSyncService::LOCK_SECONDS)->get();
        $this->travel(31)->minutes();

        $report = $this->serviceReturning()->syncFromGoogleCalendar();

        $this->assertSame(0, $report['processed_events']);
    }

    private function serviceReturning(Event ...$events): GoogleCalendarSyncService&Mockery\MockInterface
    {
        $service = $this->partiallyMockedService();
        $service->shouldReceive('fetchEventsFromGoogle')->once()->andReturn(collect($events));

        return $service;
    }

    /**
     * @return GoogleCalendarSyncService&Mockery\MockInterface
     */
    private function partiallyMockedService(): GoogleCalendarSyncService
    {
        /** @var GoogleCalendarSyncService&Mockery\MockInterface $service */
        $service = Mockery::mock(GoogleCalendarSyncService::class, [
            app(PublicMeetingReadModelCache::class),
            app(FillRotaNotices::class),
        ])
            ->makePartial()
            ->shouldAllowMockingProtectedMethods();

        return $service;
    }

    private function makeGoogleEvent(string $id, string $name): Event
    {
        $event = new Event;
        $event->id = $id;
        $event->name = $name;
        $event->description = 'Calendar event description';
        $event->location = 'Church hall';
        $event->startDateTime = Carbon::create(2026, 3, 15, 10, 0, 0);
        $event->endDateTime = Carbon::create(2026, 3, 15, 11, 0, 0);
        $event->status = 'confirmed';

        return $event;
    }
}
