<?php

declare(strict_types=1);

namespace Tests\Feature\Console;

use App\Exceptions\CalendarSyncAlreadyRunning;
use App\Services\Calendar\GoogleCalendarSyncService;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class SyncGoogleCalendarCommandTest extends TestCase
{
    #[Test]
    public function it_fails_and_says_how_many_events_were_skipped(): void
    {
        $this->mockReport(skipped: 1);

        $this->artisan('calendar:sync')
            ->expectsOutput('Processed: 12, Skipped: 1, Deleted: 2')
            ->expectsOutput('Sync finished, but 1 event(s) could not be synced. See the log for the reasons.')
            ->doesntExpectOutput('Sync completed successfully!')
            ->assertFailed();
    }

    #[Test]
    public function it_succeeds_when_no_event_was_skipped(): void
    {
        $this->mockReport(skipped: 0);

        $this->artisan('calendar:sync')
            ->expectsOutput('Processed: 12, Skipped: 0, Deleted: 2')
            ->expectsOutput('Sync completed successfully!')
            ->assertSuccessful();
    }

    #[Test]
    public function it_fails_when_the_sync_throws(): void
    {
        $this->mockFailure(new \Exception('Google is unavailable'));

        $this->artisan('calendar:sync')
            ->expectsOutput('Sync failed: Google is unavailable')
            ->assertFailed();
    }

    #[Test]
    public function it_fails_when_another_sync_is_running(): void
    {
        $this->mockFailure(new CalendarSyncAlreadyRunning);

        $this->artisan('calendar:sync')
            ->expectsOutput('A calendar sync is already running.')
            ->assertFailed();
    }

    private function mockReport(int $skipped): void
    {
        $this->mock(GoogleCalendarSyncService::class, function (MockInterface $mock) use ($skipped): void {
            $mock->shouldReceive('syncFromGoogleCalendar')->once()->andReturn([
                'processed_events' => 12,
                'skipped_events' => $skipped,
                'deleted_events' => 2,
                'uncategorized_events' => 0,
                'start_date' => '2026-01-01',
                'end_date' => '2027-01-01',
            ]);
        });
    }

    private function mockFailure(\Throwable $exception): void
    {
        $this->mock(GoogleCalendarSyncService::class, function (MockInterface $mock) use ($exception): void {
            $mock->shouldReceive('syncFromGoogleCalendar')->once()->andThrow($exception);
        });
    }
}
