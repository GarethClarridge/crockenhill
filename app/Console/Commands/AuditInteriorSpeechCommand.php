<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Data\ChurchServiceTranscript;
use App\Models\MediaProcessingLog;
use App\Services\ChurchService\Structure\InteriorSpeechAudit;
use App\Services\ChurchService\Structure\InteriorSpeechCoverage;
use Illuminate\Console\Command;

/**
 * Records, on each eligible run, which sound lies in the stretches inside the service that no
 * section holds (D25, audio-only plan §14.5c A2). Observational: it holds nothing and fails nothing.
 *
 * Eligible runs have sections, are not superseded (X1, X4) and have no recorded exclusion; pass
 * `--except` for runs whose hand-edited structure is never recomposed (X7: 942, 974, 1363).
 * Lists the totals unless `--execute` is given.
 *
 * Deletion trigger: delete this command when A6 records the audit in detection and the answer
 * path, or at A6's acceptance measurement, whichever comes first.
 */
class AuditInteriorSpeechCommand extends Command
{
    protected $signature = 'service:audit-interior-speech
        {--except=* : Run ids to leave out}
        {--run= : Audit only this run id}
        {--execute : Record the audit on each run; without it, only list the totals}';

    protected $description = 'Record the sound inside the uncovered gaps of each run (D25 A2)';

    public function handle(InteriorSpeechAudit $audit, InteriorSpeechCoverage $coverage): int
    {
        $except = array_map('intval', (array) $this->option('except'));
        $totals = array_fill_keys(InteriorSpeechAudit::BUCKETS, 0);
        $runs = 0;

        MediaProcessingLog::query()
            ->notSuperseded()
            ->whereHas('serviceSections')
            ->when($this->option('run') !== null, fn ($query) => $query->whereKey((int) $this->option('run')))
            ->orderBy('id')
            ->chunkById(50, function ($logs) use ($audit, $coverage, $except, &$totals, &$runs): void {
                foreach ($logs as $log) {
                    if (in_array($log->id, $except, true) || $log->isExcluded()) {
                        continue;
                    }

                    $result = $audit->audit(
                        array_values($log->serviceSections()->get(['start_time', 'end_time'])
                            ->map(static fn ($section): array => [(float) $section->start_time, (float) $section->end_time])->all()),
                        $this->cues($log),
                        $coverage->timelineFor($log),
                    );
                    $runs++;

                    foreach ($result['buckets'] as $bucket => $count) {
                        $totals[$bucket] += $count;
                    }

                    if ($this->option('execute')) {
                        $metadata = $log->processing_metadata?->toArray() ?? [];
                        $metadata['interior_speech_audit'] = [...$result, 'audited_at' => now()->toIso8601String()];
                        $log->forceFill(['processing_metadata' => $metadata])->save();
                    }
                }
            });

        $this->table(['Bucket', 'Gaps'], array_map(static fn (string $bucket): array => [$bucket, $totals[$bucket]], InteriorSpeechAudit::BUCKETS));
        $this->info(sprintf('%d runs %s.', $runs, $this->option('execute') ? 'recorded' : 'audited (nothing recorded; pass --execute)'));

        return self::SUCCESS;
    }

    /** @return list<array<string, mixed>> */
    private function cues(MediaProcessingLog $log): array
    {
        $raw = $log->storedServiceTranscriptContents();
        $decoded = is_string($raw) ? json_decode($raw, true) : null;

        return is_array($decoded) ? array_values(array_filter(ChurchServiceTranscript::fromArray($decoded)->withSuspectBlocksUnobservable($log->recordedTranscriptSuspectBlocks() ?? [])->cues, 'is_array')) : [];
    }
}
