<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\HistoricImportNestedJob;
use App\Models\MediaProcessingLog;
use App\Services\HistoricMedia\HistoricRerunSnapshot;
use App\Services\HistoricMedia\HistoricRerunWatch;
use App\Services\HistoricMedia\HistoricRoundDispatch;
use App\Services\HistoricMedia\QueuedRunJobs;
use App\Support\PrivateEvidenceFile;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Observe a frozen corpus re-run and publish a short-lived dispatch decision.
 *
 * watch-status.json carries the exception history across restarts. watch-stop.json is an
 * operator-controlled latch. Archive it after fixing the cause, then use round.sh resume.
 *
 * Delete once the corpus re-run's batches are accepted, alongside its other instruments.
 */
class WatchHistoricRerunCommand extends Command
{
    protected $signature = 'historic-import:rerun-watch
        {snapshot : The before-state written by historic-import:rerun-snapshot}
        {--interval=300 : Seconds between looks}
        {--once : Look once and exit}
        {--min-free-gb=10 : Pause writers below this many GB on a shared local volume}
        {--reserved-headroom-gb=2 : Withhold dispatch within this many GB of the pause floor}
        {--approve-canary= : Record operator approval to expand through the named canary’s completed stage}
        {--auto-approve : Record the approval of each canary stage once it settles with nothing open against it}
        {--stop= : Latch a manual stop and pause the round queues now}';

    protected $description = 'Watch a corpus re-run, record exceptions and control new dispatch';

    public function handle(HistoricRerunWatch $watch, HistoricRoundDispatch $dispatch, QueuedRunJobs $queued): int
    {
        try {
            $snapshotPath = PrivateEvidenceFile::resolve($this->argument('snapshot'), 'The re-run snapshot');
            $snapshot = HistoricRerunSnapshot::fromFile($snapshotPath);
        } catch (RuntimeException $exception) {
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        }

        $interval = max(1, (int) $this->option('interval'));
        $minimumFree = (float) $this->option('min-free-gb');
        $headroom = max(0, (float) $this->option('reserved-headroom-gb'));
        $directory = dirname($snapshotPath);
        $raised = $this->option('stop');
        $approval = $this->option('approve-canary');
        $autoApprove = (bool) $this->option('auto-approve');
        $once = $this->option('once') || $approval !== null;

        if (! is_numeric($this->option('min-free-gb')) || $minimumFree < 0 || ! is_numeric($this->option('reserved-headroom-gb'))) {
            $this->components->error('Use a non-negative numeric disk floor and numeric reserved headroom.');

            return self::FAILURE;
        }

        if (is_string($raised) && trim($raised) !== '') {
            $this->latch($dispatch, $directory, $snapshot, [$raised]);
            $this->observePause($watch, $dispatch, $directory);
            $this->components->error($raised);

            return self::FAILURE;
        }

        try {
            $presence = $once ? null : $dispatch->claimWatcher($directory, $snapshot);
        } catch (RuntimeException $exception) {
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        }

        try {
            return $this->observe($watch, $dispatch, $queued, $snapshot, $directory, $interval, $minimumFree, $headroom, $approval, $once, $autoApprove);
        } finally {
            if ($presence !== null) {
                fclose($presence);
            }
        }
    }

    private function observe(
        HistoricRerunWatch $watch,
        HistoricRoundDispatch $dispatch,
        QueuedRunJobs $queued,
        HistoricRerunSnapshot $snapshot,
        string $directory,
        int $interval,
        float $minimumFree,
        float $headroom,
        mixed $approval,
        bool $once,
        bool $autoApprove = false,
    ): int {
        $state = $this->state($watch, $dispatch, $snapshot, $directory.'/watch-state.json');
        $statusPath = $directory.'/watch-status.json';

        while (true) {
            try {
                $previous = $dispatch->read($statusPath);
                $exceptions = ($previous['dispatch']['snapshot_sha256'] ?? null) === $snapshot->fileSha256 ? ($previous['exceptions'] ?? []) : [];
                $result = $watch->check($snapshot, $state, $minimumFree, $exceptions, $headroom);
                if ($result['stops'] !== []) {
                    $this->latch($dispatch, $directory, $snapshot, $result['stops']);
                }

                $latched = $this->observePause($watch, $dispatch, $directory);
                $result['pause'] = $latched;
                $approvalProblem = $this->publish($dispatch, $queued, $directory, $snapshot, $result, $interval, $approval, $autoApprove);
            } catch (Throwable $exception) {
                $dispatch->locked($directory, function () use ($dispatch, $statusPath, $exception): void {
                    $status = $dispatch->read($statusPath);
                    $status['dispatch']['expires_at'] = 0;
                    $status['watch_error'] = ['at' => now()->toIso8601String(), 'message' => $exception->getMessage()];
                    $dispatch->write($statusPath, $status);
                });
                report($exception);
                $this->observePause($watch, $dispatch, $directory);
                $this->components->warn('Watcher check failed. New dispatch is withheld.');

                if ($once) {
                    return self::FAILURE;
                }

                sleep(min($interval, 30));

                continue;
            }

            foreach ($result['stops'] as $stop) {
                $this->components->error($stop);
            }
            if ($approvalProblem !== null) {
                $this->components->error($approvalProblem);

                return self::FAILURE;
            }
            $stages = [];
            foreach ($result['progress']['runs'] as $stage => $count) {
                $stages[] = "{$stage} {$count}";
            }
            $this->components->info(sprintf(
                '%s %s. %s. %d warning(s).',
                $result['progress']['checked_at'],
                $latched === [] ? 'no stop' : 'stop latched',
                implode(', ', $stages),
                count($result['warnings']),
            ));

            if ($once) {
                return $latched === [] ? self::SUCCESS : self::FAILURE;
            }

            $storageNeedsRecheck = array_any($result['exceptions'], static fn (array $exception): bool => $exception['active'] && $exception['action'] === 'hold' && in_array($exception['kind'], ['disk_probe', 'capacity_unavailable', 'reserved_headroom'], true));
            sleep($storageNeedsRecheck || ($latched['errors'] ?? []) !== [] ? min($interval, 30) : $interval);
        }
    }

    /** @param list<string> $stops */
    private function latch(HistoricRoundDispatch $dispatch, string $directory, HistoricRerunSnapshot $snapshot, array $stops): void
    {
        $dispatch->locked($directory, function () use ($dispatch, $directory, $snapshot, $stops): void {
            $path = $directory.'/watch-stop.json';
            $existing = $dispatch->read($path);
            $dispatch->write($path, [
                ...$existing,
                'snapshot_sha256' => $existing['snapshot_sha256'] ?? $snapshot->fileSha256,
                'latched_at' => $existing['latched_at'] ?? now()->toIso8601String(),
                'stops' => array_values(array_unique([...($existing['stops'] ?? []), ...$stops])),
            ]);
            $canaryPath = $directory.'/watch-canary.json';
            $canary = $dispatch->read($canaryPath);
            if (($canary['approved_stages'] ?? []) !== []) {
                $dispatch->write($canaryPath, [...$canary, 'approved_stages' => []]);
            }
            if ($existing === []) {
                Log::error('Corpus re-run watch latched a stop', ['stops' => $stops]);
            }
        });
    }

    /** @return array<string, mixed> */
    private function observePause(HistoricRerunWatch $watch, HistoricRoundDispatch $dispatch, string $directory): array
    {
        return $dispatch->locked($directory, function () use ($watch, $dispatch, $directory): array {
            $path = $directory.'/watch-stop.json';
            if (! is_file($path)) {
                return [];
            }

            $status = [...$dispatch->read($path), ...$watch->pauseWorkers(), 'verified_at' => now()->toIso8601String()];
            $dispatch->write($path, $status);

            return $status;
        });
    }

    /**
     * @param  array{stops: list<string>, warnings: list<string>, exceptions: array<string, array<string, mixed>>, held_stages: array<string, bool>, excluded_runs: list<int>, member_stages: array<int, string>, progress: array<string, mixed>, pause: array<string, mixed>}  $result
     */
    private function publish(HistoricRoundDispatch $dispatch, QueuedRunJobs $queued, string $directory, HistoricRerunSnapshot $snapshot, array $result, int $interval, mixed $approval, bool $autoApprove = false): ?string
    {
        return $dispatch->locked($directory, function () use ($dispatch, $queued, $directory, $snapshot, $result, $interval, $approval, $autoApprove): ?string {
            $statusPath = $directory.'/watch-status.json';
            $current = $dispatch->read($statusPath);
            if (($current['dispatch']['snapshot_sha256'] ?? null) === $snapshot->fileSha256
                && ($current['progress']['check_started_ms'] ?? 0) > $result['progress']['check_started_ms']) {
                return $approval === null ? null : 'A newer watcher check took precedence. Check the latest status and record the approval again.';
            }

            $path = $directory.'/watch-canary.json';
            $selection = $dispatch->read($path);
            $problem = null;
            $approved = [];
            $canaryId = null;
            if (($selection['snapshot_sha256'] ?? null) === $snapshot->fileSha256 && is_int($selection['run_id'] ?? null)) {
                $canaryId = $selection['run_id'];
                $approved = $selection['approved_stages'] ?? [];
                // A chain still running is not a fault: "pending" withholds a new approval but keeps those given.
                if (in_array($canaryId, $result['excluded_runs'], true) || $result['pause'] !== [] || $this->canaryHasFailure($canaryId, $result['exceptions'], pendingCounts: false)) {
                    $approved = [];
                }
                $named = $approval !== null && (string) $canaryId === (string) $approval;
                if ($named || ($autoApprove && $approval === null)) {
                    $completed = $this->settledStage($dispatch, $queued, $directory, $snapshot, $result, $selection, $canaryId);
                    if ($completed !== null) {
                        $approved = array_values(array_unique([...$approved, $completed]));
                    } elseif ($named) {
                        $problem = 'Canary approval withheld. The canary must settle on this snapshot and clear its exceptions.';
                    }
                } elseif ($approval !== null) {
                    $problem = 'Approval must name the dispatched canary for this snapshot.';
                }

                if ($approved !== ($selection['approved_stages'] ?? [])) {
                    $dispatch->write($path, [...$selection, 'approved_stages' => $approved]);
                }
            } elseif ($approval !== null) {
                $problem = 'Dispatch the named canary before recording approval.';
            }

            $dispatch->write($statusPath, [...$result, 'dispatch' => [
                'snapshot_sha256' => $snapshot->fileSha256,
                'expires_at' => strtotime($result['progress']['checked_at']) + $interval * 2,
                'expanded' => $approved !== [],
                'canary_run_id' => $canaryId,
                'approved_stages' => $approved,
                'held_stages' => $result['held_stages'],
                'excluded_runs' => $result['excluded_runs'],
            ]]);

            return $problem;
        });
    }

    /**
     * The canary's dispatched stage, once it has settled on this snapshot's code with nothing open
     * against it; null while it has not. An operator's approval and the watcher's own ask the same.
     *
     * @param  array<string, mixed>  $result
     * @param  array<string, mixed>  $selection
     */
    private function settledStage(HistoricRoundDispatch $dispatch, QueuedRunJobs $queued, string $directory, HistoricRerunSnapshot $snapshot, array $result, array $selection, int $canaryId): ?string
    {
        $completed = match ($result['member_stages'][$canaryId] ?? null) {
            'cut' => 'cut',
            'detected' => 'detection',
            'transcribed_only' => 'transcription',
            default => null,
        };

        if (! $dispatch->watcherIsRunning($directory, $snapshot) || in_array($canaryId, $result['excluded_runs'], true)
            || $completed === null || $completed !== ($selection['dispatched_stage'] ?? null) || $result['held_stages'][$completed] || $result['pause'] !== []
            || $this->canaryHasFailure($canaryId, $result['exceptions'])
            || $queued->naming($canaryId) !== [] || ! $this->hasCanaryEvidence($canaryId, $snapshot, $completed)) {
            return null;
        }

        return $completed;
    }

    /** @param array<string, array<string, mixed>> $exceptions */
    private function canaryHasFailure(int $runId, array $exceptions, bool $pendingCounts = true): bool
    {
        $actions = $pendingCounts ? ['pending', 'isolate', 'pause'] : ['isolate', 'pause'];

        foreach ($exceptions as $exception) {
            if ($exception['active'] && in_array($runId, $exception['members'], true)
                && (in_array($exception['action'], $actions, true) || ($exception['kind'] === 'job_failed' && ! ($exception['evidence']['acknowledged'] ?? false)))) {
                return true;
            }
        }

        return false;
    }

    private function hasCanaryEvidence(int $canaryId, HistoricRerunSnapshot $snapshot, string $stage): bool
    {
        $run = MediaProcessingLog::find($canaryId);
        if ($run === null || HistoricImportNestedJob::query()->where('media_processing_log_id', $canaryId)
            ->whereIn('state', ['queued', 'running', 'retryable', 'failed'])->exists()) {
            return false;
        }

        foreach (array_reverse($run->corpusRerunStamps()) as $stamp) {
            $complete = match ($stage) {
                'cut' => ($stamp['extraction_snapshot_file_sha256'] ?? null) === $snapshot->fileSha256
                    && ($stamp['extraction_dispatched_at'] ?? null) !== null,
                'detection' => ($stamp['snapshot_file_sha256'] ?? null) === $snapshot->fileSha256
                    && ($stamp['media_recorded_at'] ?? null) !== null,
                'transcription' => ($stamp['snapshot_file_sha256'] ?? null) === $snapshot->fileSha256
                    && ($stamp['transcribed_at'] ?? null) !== null,
                default => false,
            };
            if ($complete && $snapshot->workersRanItsCode($stamp)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array{started_at: string, missing_at_start: list<string>, acknowledged?: list<string>, parked?: list<int>}
     */
    private function state(HistoricRerunWatch $watch, HistoricRoundDispatch $dispatch, HistoricRerunSnapshot $snapshot, string $path): array
    {
        $stored = $dispatch->read($path);

        if (($stored['membership_sha256'] ?? null) === $snapshot->membershipSha256
            && ($stored['snapshot_sha256'] ?? $snapshot->fileSha256) === $snapshot->fileSha256) {
            return [
                'started_at' => (string) $stored['started_at'],
                'missing_at_start' => array_values((array) $stored['missing_at_start']),
                'acknowledged' => array_values(array_filter((array) ($stored['acknowledged'] ?? []), 'is_string')),
                'parked' => array_values(array_filter((array) ($stored['parked'] ?? []), 'is_int')),
            ];
        }

        $state = $watch->begin($snapshot);
        $dispatch->write($path, [...$state, 'snapshot_sha256' => $snapshot->fileSha256, 'membership_sha256' => $snapshot->membershipSha256]);

        return $state;
    }
}
