<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\RedetectForCorpusRerun;
use App\Models\MediaProcessingLog;
use App\Services\ChurchService\Structure\EnsembleReviewGate;
use App\Services\HistoricMedia\CorpusRerunGuard;
use App\Services\HistoricMedia\HistoricRerunSnapshot;
use App\Services\HistoricMedia\HistoricRoundDispatch;
use App\Support\PrivateEvidenceFile;
use Illuminate\Console\Command;
use RuntimeException;

/**
 * Re-detect the members of a snapshotted corpus re-run batch (plan §4.0, Tier B).
 *
 * The snapshot written by `historic-import:rerun-snapshot` is the batch: only its runs can be
 * dispatched, and only on the commit it was taken on. Dry-run by default, and each invocation
 * dispatches at most `--max` runs; runs already re-run on this commit are refused, so the
 * command is re-run to continue a batch. Afterwards, `historic-import:rerun-diff` on the same
 * snapshot reports what changed.
 *
 * Each dispatch is a detection round: no media is cut. `historic-import:rerun-extract` cuts it
 * once the round's commit is frozen.
 *
 * Complete the plan's dispatch preflight (queues, worker code, mounts, disk) first; this
 * command checks each run, not the workers that will process it.
 *
 * Delete once the corpus re-run's batches are accepted, alongside its other instruments.
 */
class RedetectForCorpusRerunCommand extends Command
{
    protected $signature = 'historic-import:rerun-redetect
        {snapshot : The batch snapshot written by historic-import:rerun-snapshot}
        {runs?* : A subset of the snapshot\'s runs; required unless --all}
        {--all : Every member of the snapshot except those whose banked draws still fit, when no runs are named}
        {--max=10 : The most runs one invocation will dispatch}
        {--canary : Dispatch just the explicitly named canary run}
        {--execute : Dispatch; without this option the command is a dry run}';

    protected $description = 'Re-detect the members of a corpus re-run batch from structure detection, deferring media';

    public function handle(RedetectForCorpusRerun $redetector, EnsembleReviewGate $ensembleGate, CorpusRerunGuard $guard, HistoricRoundDispatch $dispatch): int
    {
        $execute = (bool) $this->option('execute');
        $canary = (bool) $this->option('canary');
        $max = (int) $this->option('max');

        try {
            $path = PrivateEvidenceFile::resolve($this->argument('snapshot'), 'The re-run snapshot');
            $snapshot = HistoricRerunSnapshot::fromFile($path);
            $named = (array) $this->argument('runs') !== [];
            $runIds = $snapshot->select((array) $this->argument('runs'), (bool) $this->option('all'));
        } catch (RuntimeException $exception) {
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        }

        if ($canary && ($this->option('all') || count($runIds) !== 1)) {
            $this->components->error('--canary requires exactly one named run.');

            return self::FAILURE;
        }

        if ($max < 1) {
            $this->components->error('--max must be at least 1.');

            return self::FAILURE;
        }

        if (! $execute) {
            $this->warn('DRY RUN: nothing will be written or dispatched.');
        } else {
            $this->warn('This re-opens completed runs: each leaves `completed` while it is re-detected. No media is cut.');
        }

        $rows = [];
        $counts = ['ready' => 0, 'dispatched' => 0, 'refused' => 0];

        foreach ($runIds as $runId) {
            if ($max <= $counts['dispatched'] + ($execute ? 0 : $counts['ready'])) {
                $rows[] = [$runId, 'not reached', sprintf('--max=%d reached', $max)];

                continue;
            }

            $run = MediaProcessingLog::find($runId);

            $result = $run instanceof MediaProcessingLog
                ? $redetector->execute($run, $snapshot, false)
                : ['outcome' => 'refused', 'reason' => 'run not found'];

            // Left unnamed, the batch took the full pass's 37 recompose-routed runs too, throwing
            // their banked draws away (2026-10-10). Draws that still fit are recomposed; re-detecting
            // such a run takes naming it. A run re-transcribed on this snapshot is not recomposed,
            // whatever text it got back, so it is never skipped (Codex review, 2026-10-13).
            if ($result['outcome'] === 'ready' && ! $named && $run instanceof MediaProcessingLog
                && $guard->transcriptionRoundOn($run, $snapshot) === null && $this->banksCurrentDraws($run, $ensembleGate)) {
                $result = ['outcome' => 'refused', 'reason' => 'its banked draws still fit the run: recompose it (historic-import:rerun-recompose), or name it to re-detect'];
            } elseif ($result['outcome'] === 'ready' && $execute && $run instanceof MediaProcessingLog) {
                $result = $dispatch->attempt(dirname($path), $snapshot, 'detection', $runId, $canary, fn (): array => $redetector->execute($run, $snapshot, true));
            }

            $counts[$result['outcome']]++;
            $rows[] = [$runId, $result['outcome'], $result['reason']];
        }

        $this->table(['Run', 'Outcome', 'Reason'], $rows);
        $this->line(sprintf(
            '%d %s, %d refused, %d not reached. Snapshot membership %s at %s.',
            $execute ? $counts['dispatched'] : $counts['ready'],
            $execute ? 'dispatched' : 'ready',
            $counts['refused'],
            count($runIds) - array_sum($counts),
            $snapshot->membershipSha256,
            $snapshot->gitCommit ?? 'an unknown commit',
        ));

        return self::SUCCESS;
    }

    private function banksCurrentDraws(MediaProcessingLog $run, EnsembleReviewGate $ensembleGate): bool
    {
        $bank = $run->processing_metadata?->raw['service_structure_ensemble'] ?? null;
        $latest = is_array($bank) && $bank !== [] ? end($bank) : null;

        return is_array($latest) && $ensembleGate->inputIsCurrent($run, $latest);
    }
}
