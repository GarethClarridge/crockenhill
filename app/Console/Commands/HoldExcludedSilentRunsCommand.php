<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\RecordSermonWithoutRecording;
use App\Jobs\AnalyzeSegments;
use App\Models\MediaProcessingLog;
use App\Services\Processing\MediaProcessingRunTransitionService;
use App\Services\Processing\ProcessingNotificationRouter;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Hold for review the archive recordings the pipeline excluded as silent before it held them (#1632).
 *
 * Decided by the maintainer on 1 January 2027, to match what {@see AnalyzeSegments} now does with a new one.
 * The exclusion is kept beside the run as rescinded. A run a person closed as silent, one another recording
 * has replaced and one excluded for any other reason are left alone. Once held, a run is unresolved in the
 * import's accounting until a person answers it or closes it with `historic-import:exclude-run`.
 *
 * Deletion trigger. Delete once it has been applied to the maintainer's import database and a second
 * run there reports none to hold.
 */
class HoldExcludedSilentRunsCommand extends Command
{
    private const string NOTE = 'Held for review instead: decided by the maintainer on 1 January 2027 (#1632).';

    protected $signature = 'historic-import:hold-excluded-silent
                            {--apply : Hold the runs (default: dry run)}';

    protected $description = 'Hold for review the archive recordings that were excluded as silent';

    public function handle(
        MediaProcessingRunTransitionService $transitions,
        RecordSermonWithoutRecording $sermonRecords,
        ProcessingNotificationRouter $notifications,
    ): int {
        $apply = (bool) $this->option('apply');
        $totals = ['hold' => 0, 'closed by a person' => 0, 'replaced' => 0, 'not finished' => 0, 'no import operation' => 0, 'failed' => 0];

        $runIds = MediaProcessingLog::query()
            ->where('processing_metadata->exclusion->reason', MediaProcessingLog::EXCLUSION_REASON_SOURCE_AUDIO_SILENT)
            ->orderBy('id')
            ->pluck('id');

        foreach ($runIds as $runId) {
            try {
                [$outcome, $run] = DB::transaction(function () use ($runId, $apply, $transitions, $sermonRecords, $notifications): array {
                    $run = MediaProcessingLog::query()->whereKey($runId)->lockForUpdate()->firstOrFail();
                    $outcome = $this->outcomeFor($run);

                    if ($apply && $outcome === 'hold') {
                        $this->hold($run, $transitions, $sermonRecords, $notifications);
                    }

                    return [$outcome, $run];
                });
            } catch (Throwable $exception) {
                $totals['failed']++;
                $this->error("Run {$runId} was not changed: {$exception->getMessage()}");

                continue;
            }

            $totals[$outcome]++;
            $this->line(sprintf(
                'Run %d (%s, %s %s): %s',
                $run->id,
                $run->processing_id,
                $run->extracted_date?->format('Y-m-d') ?? 'undated',
                $run->extracted_service->value ?? '',
                $outcome === 'hold' ? ($apply ? 'held for review' : 'would be held for review') : "left alone, {$outcome}",
            ));
        }

        $otherReasons = MediaProcessingLog::query()->excluded()->whereNotIn('id', $runIds)->count();

        $this->newLine();
        $this->line("Excluded as silent: {$runIds->count()}");
        $this->line(($apply ? 'Held for review: ' : 'To hold for review: ').$totals['hold']);
        $this->line("Left alone: {$totals['closed by a person']} closed by a person, {$totals['replaced']} replaced, {$totals['not finished']} not finished, {$totals['no import operation']} with no import operation");
        $this->line("Excluded for other reasons, not touched: {$otherReasons}");

        if (! $apply) {
            $this->warn('DRY RUN: nothing was changed. Run again with --apply to hold them.');
        }

        return $totals['failed'] === 0 ? self::SUCCESS : self::FAILURE;
    }

    /** @return 'hold'|'closed by a person'|'replaced'|'not finished'|'no import operation' */
    private function outcomeFor(MediaProcessingLog $run): string
    {
        return match (true) {
            ($run->exclusionEvidence()['recorded_by'] ?? null) === 'operator' => 'closed by a person',
            $run->isRetired() => 'replaced',
            ! $run->isComplete() && ! $run->isFailed() => 'not finished',
            $run->historic_import_operation_id === null => 'no import operation',
            default => 'hold',
        };
    }

    private function hold(
        MediaProcessingLog $run,
        MediaProcessingRunTransitionService $transitions,
        RecordSermonWithoutRecording $sermonRecords,
        ProcessingNotificationRouter $notifications,
    ): void {
        $evidence = $run->exclusionEvidence() ?? [];

        $run->rescindExclusion(self::NOTE);
        $run->update(['completed_at' => null]);

        (new AnalyzeSegments($run))->holdAsSilent($evidence, $transitions, $sermonRecords, $notifications, copyIsKept: false);
    }
}
