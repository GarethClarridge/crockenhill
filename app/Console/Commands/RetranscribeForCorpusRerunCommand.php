<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\RetranscribeForCorpusRerun;
use App\Models\MediaProcessingLog;
use App\Services\HistoricMedia\HistoricRerunSnapshot;
use App\Services\HistoricMedia\HistoricRoundDispatch;
use App\Support\PrivateEvidenceFile;
use Illuminate\Console\Command;
use RuntimeException;

/**
 * Re-transcribe the members of a snapshotted corpus re-run batch (plan §4.0, Tier A).
 *
 * The same batch discipline as `historic-import:rerun-redetect`: the snapshot is the batch, the
 * commit is pinned, each invocation dispatches at most `--max` runs and a run already re-run on
 * this commit is refused. A member is dispatched only on its grounds, a live transcript-loss
 * hold on the text it holds now or a `new_better` listening route on that text (frozen into the
 * snapshot by `rerun-snapshot --routing`). Each run costs a full Whisper pass and stops before
 * detection: re-detect it with `historic-import:rerun-redetect` on this snapshot or a later one,
 * then cut the media with `historic-import:rerun-extract`, both on the frozen commit.
 *
 * Complete the plan's dispatch preflight (queues, worker code, mounts, disk) first; this
 * command checks each run, not the workers that will process it.
 *
 * Delete once the corpus re-run's batches are accepted, alongside its other instruments.
 */
class RetranscribeForCorpusRerunCommand extends Command
{
    protected $signature = 'historic-import:rerun-retranscribe
        {snapshot : The batch snapshot written by historic-import:rerun-snapshot}
        {runs?* : A subset of the snapshot\'s runs; required unless --all}
        {--all : Every member of the snapshot, when no runs are named}
        {--max=10 : The most runs one invocation will dispatch}
        {--canary : Dispatch just the explicitly named canary run}
        {--execute : Dispatch; without this option the command is a dry run}';

    protected $description = 'Re-transcribe the transcript-loss and listening-routed members of a corpus re-run batch, leaving detection to Tier B (Tier A)';

    public function handle(RetranscribeForCorpusRerun $retranscriber, HistoricRoundDispatch $dispatch): int
    {
        $execute = (bool) $this->option('execute');
        $canary = (bool) $this->option('canary');
        $max = (int) $this->option('max');

        try {
            $path = PrivateEvidenceFile::resolve($this->argument('snapshot'), 'The re-run snapshot');
            $snapshot = HistoricRerunSnapshot::fromFile($path);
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
            $this->warn('This re-opens completed runs from full-service transcription: each is transcribed again and re-detected; media is deferred to rerun-extract.');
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
                ? ($execute
                    ? $dispatch->attempt(dirname($path), $snapshot, 'transcription', $runId, $canary, fn (): array => $retranscriber->execute($run, $snapshot, true))
                    : $retranscriber->execute($run, $snapshot, false))
                : ['outcome' => 'refused', 'reason' => 'run not found'];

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
}
