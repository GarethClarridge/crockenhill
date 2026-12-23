<?php

declare(strict_types=1);

namespace App\Services\Monitoring\Checks;

use App\Enums\ProcessingStatus;
use App\Models\MediaProcessingLog;
use App\Services\HistoricMedia\HistoricPassInFlightProbe;
use App\Services\Monitoring\LastingFlag;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Support\Facades\Queue;
use Spatie\Health\Checks\Check;
use Spatie\Health\Checks\Result;
use Spatie\Health\Notifications\CheckFailedNotification;

/**
 * Finds recordings that stopped partway: still open, untouched for half a day, and with nothing in the
 * queues that could move them on. An empty queue is what separates them from a run that is only waiting,
 * because `size()` counts waiting, delayed and reserved jobs: a long recording, a backlog and a paused
 * queue all hold one. A run held for review is `failed`, so it is never open. Historic runs may be held
 * open on purpose and are left to {@see HistoricPassInFlightProbe}.
 *
 * It fails until a health email reporting the run has been accepted, however late it is noticed and
 * whatever delays the email. After that it warns, which shows on /health and the members home but is not
 * emailed. A run that stopped more than a week ago only warns. It changes no run.
 *
 * While anything is queued it reports nothing, so a job left in a paused queue hides a stopped run.
 */
class UnfinishedRecordingsCheck extends Check
{
    private const IDLE_HOURS = 12;

    private const EMAIL_DAYS = 7;

    private const LISTED = 5;

    /** @var list<LastingFlag> The runs in the last result that no email has reported yet. */
    private array $unreported = [];

    public function run(): Result
    {
        $this->unreported = [];

        if ($this->workIsQueued()) {
            return Result::make()->ok()->shortSummary('Work in progress');
        }

        $runs = MediaProcessingLog::query()
            ->notSuperseded()
            ->whereNull('historic_import_operation_id')
            ->whereNull('processing_metadata->historic_import->job_key')
            ->whereIn('status', [
                ProcessingStatus::Pending->value,
                ProcessingStatus::Started->value,
                ProcessingStatus::Processing->value,
            ])
            ->where('updated_at', '<=', now()->subHours(self::IDLE_HOURS))
            ->latest('updated_at')
            ->get(['id', 'original_filename', 'status', 'updated_at']);

        if ($runs->isEmpty()) {
            return Result::make()->ok()->shortSummary('None');
        }

        $listed = $runs->take(self::LISTED)->map(fn (MediaProcessingLog $run): string => sprintf(
            '%s (run %d, %s since %s)',
            $run->original_filename,
            $run->id,
            $run->status->value,
            $run->updated_at?->format('j F Y'),
        ))->implode('; ');
        $more = $runs->count() > self::LISTED ? sprintf('; and %d more', $runs->count() - self::LISTED) : '';
        $message = "Recordings that stopped partway and will not finish by themselves: {$listed}{$more}.";
        $result = Result::make()->shortSummary($runs->count().' stopped');

        $this->unreported = array_values($runs
            ->filter(fn (MediaProcessingLog $run): bool => $run->updated_at?->isAfter(now()->subDays(self::EMAIL_DAYS)) === true)
            ->map(fn (MediaProcessingLog $run): LastingFlag => $this->reported($run))
            ->reject(fn (LastingFlag $reported): bool => $reported->isRaised())
            ->all());

        return $this->unreported === [] ? $result->warning($message) : $result->failed($message);
    }

    public static function recordReported(NotificationSent $event): void
    {
        if (! $event->notification instanceof CheckFailedNotification) {
            return;
        }

        foreach ($event->notification->results as $result) {
            if ($result->check instanceof self) {
                foreach ($result->check->unreported as $reported) {
                    $reported->raise();
                }
            }
        }
    }

    /** Kept a day longer than a run can be emailed for. A run that moves on and stops again is a new report. */
    private function reported(MediaProcessingLog $run): LastingFlag
    {
        return new LastingFlag(
            "monitoring:stopped-recording:{$run->id}:{$run->updated_at?->getTimestamp()}",
            (self::EMAIL_DAYS + 1) * 86400,
        );
    }

    private function workIsQueued(): bool
    {
        /** @var array<string, string> $queues */
        $queues = config('media-processing.queues');

        return collect($queues)->unique()->contains(fn (string $queue): bool => Queue::size($queue) > 0);
    }
}
