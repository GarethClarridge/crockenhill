<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Exceptions\CalendarSyncAlreadyRunning;
use App\Services\Calendar\GoogleCalendarSyncService;
use App\Traits\SanitizesLogData;
use Exception;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class SyncGoogleCalendarCommand extends Command
{
    use SanitizesLogData;

    protected $signature = 'calendar:sync';

    protected $description = 'Syncs events from Google Calendar using the configured window';

    public function handle(GoogleCalendarSyncService $calendarService): int
    {
        $this->info('Starting Google Calendar sync...');

        try {
            $report = $calendarService->syncFromGoogleCalendar();

            $this->info("Sync window: {$report['start_date']} to {$report['end_date']}");
            $this->info("Processed: {$report['processed_events']}, Skipped: {$report['skipped_events']}, Deleted: {$report['deleted_events']}");
            $this->info("Uncategorized: {$report['uncategorized_events']}");

            if ($report['uncategorized_events'] > 0) {
                $this->warn('Review uncategorized events in the admin panel.');
            }
        } catch (CalendarSyncAlreadyRunning $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        } catch (Exception $e) {
            $this->error('Sync failed: '.$e->getMessage());
            Log::error('Calendar sync failed', $this->sanitizeArrayForLog([
                'error' => $e->getMessage(),
            ]));

            return self::FAILURE;
        }

        if ($report['skipped_events'] > 0) {
            // A non-zero exit is what makes schedule monitoring report the run as failed.
            $this->error("Sync finished, but {$report['skipped_events']} event(s) could not be synced. See the log for the reasons.");
            Log::error('Calendar sync skipped events', [
                'processed_events' => $report['processed_events'],
                'skipped_events' => $report['skipped_events'],
                'deleted_events' => $report['deleted_events'],
                'uncategorized_events' => $report['uncategorized_events'],
            ]);

            return self::FAILURE;
        }

        $this->info('Sync completed successfully!');

        return self::SUCCESS;
    }
}
