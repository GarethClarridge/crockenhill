<?php

declare(strict_types=1);

namespace App\Providers;

use App\Services\Monitoring\Checks\EmailDeliveryCheck;
use App\Services\Monitoring\Checks\RouteCanariesCheck;
use App\Services\Monitoring\Checks\ScheduledTasksCheck;
use App\Services\Monitoring\Checks\TempDiskSpaceCheck;
use App\Services\Monitoring\Checks\UnfinishedRecordingsCheck;
use App\Services\Monitoring\EmailDelivery;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Notifications\Events\NotificationFailed;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Spatie\Health\Checks\Checks\CacheCheck;
use Spatie\Health\Checks\Checks\DatabaseCheck;
use Spatie\Health\Checks\Checks\HorizonCheck;
use Spatie\Health\Checks\Checks\RedisCheck;
use Spatie\Health\Checks\Checks\RedisMemoryUsageCheck;
use Spatie\Health\Checks\Checks\ScheduleCheck;
use Spatie\Health\Facades\Health;

/**
 * Registers the application's health checks (June 2026 review, Phase P3).
 *
 * /health is the single monitoring surface: internal resources (database,
 * redis, cache, Horizon, the temp disk that bottlenecks media processing),
 * scheduled-task outcomes recorded by schedule-monitor, and the external
 * route-canary probes folded in from the retired monitoring:check-canaries
 * command.
 *
 * HorizonCheck stands in for the generic QueueCheck deliberately: under the
 * strict-priority queue list a pair of long-running video jobs can starve a
 * heartbeat job on the default queue for hours, so QueueCheck would
 * false-alarm while the workers are healthy.
 */
class HealthCheckServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Event::listen(NotificationFailed::class, [EmailDelivery::class, 'recordFailure']);
        Event::listen(MessageSent::class, [EmailDelivery::class, 'recordSent']);
        Event::listen(NotificationSent::class, UnfinishedRecordingsCheck::recordReported(...));

        Health::checks([
            DatabaseCheck::new(),
            RedisCheck::new(),
            RedisMemoryUsageCheck::new(),
            CacheCheck::new(),
            HorizonCheck::new(),
            TempDiskSpaceCheck::new(),
            ScheduledTasksCheck::new(),
            UnfinishedRecordingsCheck::new(),
            EmailDeliveryCheck::new(),
            // Verifies the per-minute health:schedule-check-heartbeat cache
            // timestamp, and on success pings SCHEDULE_HEARTBEAT_URL so an
            // external service alerts when the scheduler itself dies — the
            // one failure mode the scheduled health:check cannot report.
            // It says nothing about the other checks: the ping goes on while
            // they fail, email included.
            ScheduleCheck::new()->heartbeatMaxAgeInMinutes(5),
            // Local dev serves through `artisan serve`, where the canaries'
            // self-directed HTTP probes would deadlock the single PHP process.
            RouteCanariesCheck::new()->if(fn (): bool => ! app()->isLocal()),
        ]);
    }
}
