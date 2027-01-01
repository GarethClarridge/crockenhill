<?php

declare(strict_types=1);

namespace App\Services\Processing;

use App\Exceptions\ProcessingRunSuperseded;
use App\Models\MediaProcessingLog;
use Closure;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use ReflectionProperty;

/**
 * One start of a run's jobs, so that only the newest start works on the run (#1506).
 *
 * Starting a run's jobs numbers the attempt on its row, and the number travels in the payload of each
 * job, handed from one to the next. A job whose number is behind its run's is dropped before it runs;
 * one already running is stopped at its next save ({@see assertCurrent()}). A job queued before the
 * numbers existed carries none, and runs to the end of its chain as it always did.
 */
final readonly class ProcessingRunAttempt
{
    private const string PAYLOAD_KEY = 'processing_run_attempt';

    private function __construct(
        private int $runId,
        private int $number,
    ) {}

    /**
     * Queue jobs for the run as a new attempt, or as part of the attempt whose job is asking.
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $dispatch
     * @return TResult
     */
    public static function dispatching(MediaProcessingLog $run, Closure $dispatch): mixed
    {
        $stack = app(ProcessingRunAttemptStack::class);

        if ($stack->active()?->runId === $run->id) {
            return $dispatch();
        }

        $stack->push(self::begin($run));

        try {
            return $dispatch();
        } finally {
            $stack->pop();
        }
    }

    /**
     * What to add to the payload of a job being queued: the attempt it belongs to, if any. A job that
     * names another run, or neither names this one nor carries the rest of its chain, belongs to none.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, array{run_id: int, number: int}>
     */
    public static function payloadFor(array $payload): array
    {
        $attempt = app(ProcessingRunAttemptStack::class)->active();
        $job = $payload['data']['command'] ?? null;

        if ($attempt === null || ! is_object($job)) {
            return [];
        }

        $runId = self::runNamedBy($job);

        if ($runId === null ? ($job->chained ?? []) === [] : $runId !== $attempt->runId) {
            return [];
        }

        return [self::PAYLOAD_KEY => ['run_id' => $attempt->runId, 'number' => $attempt->number]];
    }

    /** A worker has taken a job: drop it if its attempt has been replaced, and note that it is running if not. */
    public static function jobStarting(Job $job): void
    {
        $stamp = $job->payload()[self::PAYLOAD_KEY] ?? null;
        $attempt = is_array($stamp) ? new self((int) $stamp['run_id'], (int) $stamp['number']) : null;
        app(ProcessingRunAttemptStack::class)->push($attempt);

        if ($attempt === null) {
            return;
        }

        // Lapses after the job's own time limit, for a worker that is killed and never says it has stopped.
        self::noteRunning($attempt->runId, $job, now()->addSeconds(($job->timeout() ?? 7200) + 60)->getTimestamp());

        if ($attempt->isSuperseded()) {
            Log::info('Processing job dropped: a newer attempt at its run has begun', [
                'processing_log_id' => $attempt->runId,
                'attempt' => $attempt->number,
                'job' => $job->resolveName(),
            ]);
            $job->delete();
        }
    }

    public static function jobStopped(Job $job): void
    {
        $attempt = app(ProcessingRunAttemptStack::class)->pop();

        if ($attempt !== null) {
            self::noteRunning($attempt->runId, $job, null);
        }
    }

    /**
     * Whether a worker is still busy with a job of the run. Cancelling a run lets the step in hand
     * finish, and it would share its working files with a new attempt's.
     */
    public static function isStepRunning(MediaProcessingLog $run): bool
    {
        return self::running(self::runningKey($run->id)) !== [];
    }

    /**
     * @throws ProcessingRunSuperseded When the job now running belongs to an attempt that has been replaced
     */
    public static function assertCurrent(): void
    {
        $attempt = app(ProcessingRunAttemptStack::class)->active();

        if ($attempt?->isSuperseded()) {
            throw new ProcessingRunSuperseded($attempt->runId, $attempt->number);
        }
    }

    private static function begin(MediaProcessingLog $run): self
    {
        return DB::transaction(static function () use ($run): self {
            $row = MediaProcessingLog::query()->whereKey($run->id)->toBase();
            $number = (int) $row->clone()->lockForUpdate()->value('chain_attempt') + 1;
            $row->update(['chain_attempt' => $number]);

            return new self($run->id, $number);
        });
    }

    /** Ahead of the row's number is not behind it: a job can start before the transaction that queued it commits. */
    private function isSuperseded(): bool
    {
        return (int) MediaProcessingLog::query()->whereKey($this->runId)->toBase()->value('chain_attempt') > $this->number;
    }

    private static function runNamedBy(object $job): ?int
    {
        if (! property_exists($job, 'processingLog')) {
            return null;
        }

        $property = new ReflectionProperty($job, 'processingLog');
        $run = $property->isInitialized($job) ? $property->getValue($job) : null;

        return $run instanceof MediaProcessingLog ? $run->id : null;
    }

    /** A job of the run may queue others that run beside it, so each is noted under its own id. */
    private static function noteRunning(int $runId, Job $job, ?int $until): void
    {
        $key = self::runningKey($runId);

        Cache::lock("{$key}:lock", 10)->block(5, static function () use ($key, $job, $until): void {
            $running = array_diff_key(self::running($key), [(string) $job->uuid() => true]);

            if ($until !== null) {
                $running[(string) $job->uuid()] = $until;
            }

            $running === []
                ? Cache::forget($key)
                : Cache::put($key, $running, now()->addSeconds(max($running) - now()->getTimestamp()));
        });
    }

    /** @return array<string, int> When each running job's time limit has certainly passed, by job id */
    private static function running(string $key): array
    {
        return array_filter(Cache::get($key, []), static fn (int $until): bool => $until > now()->getTimestamp());
    }

    private static function runningKey(int $runId): string
    {
        return "processing-run-step-running:{$runId}";
    }
}
