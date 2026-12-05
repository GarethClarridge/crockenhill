<?php

declare(strict_types=1);

namespace App\Services\HistoricMedia;

use Closure;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use RuntimeException;

/**
 * Dispatch permission for an observed snapshot, with one explicitly selected canary.
 * Delete once the corpus re-run's batches are accepted.
 */
class HistoricRoundDispatch
{
    public const STAGES = ['transcription', 'detection', 'cut'];

    public function __construct(private readonly HistoricRerunWatch $watch) {}

    /**
     * @param  Closure(): array{outcome: 'ready'|'dispatched'|'refused', reason: string}  $dispatch
     * @return array{outcome: 'ready'|'dispatched'|'refused', reason: string}
     */
    public function attempt(string $directory, HistoricRerunSnapshot $snapshot, string $stage, int $runId, bool $canary, Closure $dispatch): array
    {
        return $this->locked($directory, function () use ($directory, $snapshot, $stage, $runId, $canary, $dispatch): array {
            $status = $this->read($directory.'/watch-status.json');
            $decision = $status['dispatch'] ?? [];
            $selection = $this->read($directory.'/watch-canary.json');

            $refusal = match (true) {
                is_file($directory.'/watch-stop.json') => 'the round stop is latched',
                $snapshot->fileSha256 === null || ($decision['snapshot_sha256'] ?? null) !== $snapshot->fileSha256 => 'no watcher decision for this snapshot',
                ! is_int($decision['expires_at'] ?? null) || $decision['expires_at'] <= now()->timestamp => 'the watcher decision has expired',
                ! $this->watcherIsRunning($directory, $snapshot) => 'the watcher is not running for this snapshot',
                ($decision['held_stages'][$stage] ?? null) !== false => 'the watcher is withholding this stage',
                in_array($runId, $decision['excluded_runs'] ?? [], true) => 'the watcher has isolated this member',
                $this->queuesPaused() => 'a round queue is paused',
                $canary && $selection !== [] && ($selection['snapshot_sha256'] ?? null) !== $snapshot->fileSha256 => 'the canary belongs to another snapshot',
                $canary && $selection !== [] && ($selection['run_id'] ?? null) !== $runId => 'this snapshot already has a different canary',
                ! $canary && (($selection['snapshot_sha256'] ?? null) !== $snapshot->fileSha256
                    || ! in_array($stage, $selection['approved_stages'] ?? [], true)
                    || ! in_array($stage, $decision['approved_stages'] ?? [], true)) => 'this stage is awaiting canary approval',
                default => null,
            };

            if ($refusal !== null) {
                return ['outcome' => 'refused', 'reason' => $refusal];
            }

            if ($canary && $selection === []) {
                $selection = ['snapshot_sha256' => $snapshot->fileSha256, 'run_id' => $runId];
                $this->write($directory.'/watch-canary.json', $selection);
            }

            $result = $dispatch();
            if ($canary && $result['outcome'] === 'dispatched') {
                $this->write($directory.'/watch-canary.json', [...$selection, 'dispatched_stage' => $stage]);
            }

            return $result;
        });
    }

    /** @return resource */
    public function claimWatcher(string $directory, HistoricRerunSnapshot $snapshot): mixed
    {
        $handle = fopen($directory.'/watch-running.lock', 'c+');
        if ($handle === false) {
            throw new RuntimeException('Could not open the watcher lock.');
        }

        if (! flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);

            throw new RuntimeException('A watcher is already running in this snapshot directory.');
        }

        $hash = (string) $snapshot->fileSha256;
        if (! ftruncate($handle, 0) || fwrite($handle, $hash) !== strlen($hash) || ! fflush($handle)) {
            fclose($handle);

            throw new RuntimeException('Could not bind the watcher lock to the snapshot.');
        }

        return $handle;
    }

    public function watcherIsRunning(string $directory, HistoricRerunSnapshot $snapshot): bool
    {
        $handle = @fopen($directory.'/watch-running.lock', 'r');
        if ($handle === false) {
            return false;
        }

        try {
            $wouldBlock = 0;
            if (flock($handle, LOCK_SH | LOCK_NB, $wouldBlock) || $wouldBlock !== 1) {
                return false;
            }

            return stream_get_contents($handle) === $snapshot->fileSha256;
        } finally {
            fclose($handle);
        }
    }

    private function queuesPaused(): bool
    {
        foreach ($this->watch->queues() as $queue) {
            if (Queue::isPaused((string) config('queue.default'), $queue)) {
                return true;
            }
        }

        return false;
    }

    /** @return array<string, mixed> */
    public function read(string $path): array
    {
        $contents = is_file($path) ? @file_get_contents($path) : false;
        $data = $contents === false ? null : json_decode($contents, true);

        return is_array($data) ? $data : [];
    }

    /** @param array<string, mixed> $contents */
    public function write(string $path, array $contents): void
    {
        File::replace($path, json_encode($contents, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n", 0600);
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public function locked(string $directory, Closure $callback): mixed
    {
        $lock = fopen($directory.'/watch-dispatch.lock', 'c');

        if ($lock === false) {
            throw new RuntimeException('Could not open the round dispatch lock.');
        }

        try {
            if (! flock($lock, LOCK_EX)) {
                throw new RuntimeException('Could not acquire the round dispatch lock.');
            }

            return $callback();
        } finally {
            fclose($lock);
        }
    }
}
