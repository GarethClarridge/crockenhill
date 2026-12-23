<?php

declare(strict_types=1);

namespace App\Services\Monitoring\Checks;

use App\Enums\ProcessingStatus;
use App\Models\MediaProcessingLog;
use App\Services\HistoricMedia\HistoricPassInFlightProbe;
use Illuminate\Support\Facades\Queue;
use Spatie\Health\Checks\Check;
use Spatie\Health\Checks\Result;

/**
 * Finds recordings that stopped partway: still open, untouched for half a day, and with nothing in the
 * queues that could move them on. An empty queue is what separates them from a run that is only waiting,
 * because `size()` counts waiting, delayed and reserved jobs: a long recording, a backlog and a paused
 * queue all hold one. A run held for review is `failed`, so it is never open. Historic runs may be held
 * open on purpose and are left to {@see HistoricPassInFlightProbe}.
 *
 * It fails, and so sends a warning email, only for the first hours after a run qualifies. After that it
 * warns, which shows on /health and the members home but is not emailed. It changes no run.
 */
class UnfinishedRecordingsCheck extends Check
{
    private const IDLE_HOURS = 12;

    /** Health emails are at least an hour apart, so this allows one or two. */
    private const EMAIL_HOURS = 2;

    private const LISTED = 5;

    public function run(): Result
    {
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

        return $runs->first()->updated_at?->isAfter(now()->subHours(self::IDLE_HOURS + self::EMAIL_HOURS))
            ? $result->failed($message)
            : $result->warning($message);
    }

    private function workIsQueued(): bool
    {
        /** @var array<string, string> $queues */
        $queues = config('media-processing.queues');

        return collect($queues)->unique()->contains(fn (string $queue): bool => Queue::size($queue) > 0);
    }
}
