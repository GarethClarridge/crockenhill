<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Data\SpeakerNamingVerdict;
use App\Enums\PreacherSource;
use App\Models\Sermon;
use App\Models\SpeakerEmbedding;
use App\Services\Preacher\SpeakerNaming;
use App\Services\Preacher\SpeakerNamingRule;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;

/**
 * Preview and measure the speaker-naming rule (video plan §4.1f W12 steps 5–6).
 *
 * Read-only: it names nobody. By default it tallies the verdict for every recording whose
 * preacher is not confirmed (a placeholder or a model's guess). With `--measure` it runs the
 * rule over recordings whose name IS confirmed and scores it against that name, split by how
 * often the speaker is heard: the pastor-like few, regular preachers, and visitors (step 6).
 * A recording never vouches for itself: the voice library skips its own day.
 *
 * Applying a verdict is a separate, later step. Not a one-shot: step 6 and the weekly pipeline
 * reuse this report.
 */
class NameSpeakersCommand extends Command
{
    /** A speaker with at least this many confirmed recordings is dominant (the pastor-like few). */
    private const int DOMINANT_RECORDINGS = 50;

    /** A speaker with at least this many is a regular preacher; fewer is a visitor. */
    private const int REGULAR_RECORDINGS = 5;

    protected $signature = 'speakers:name
        {--measure : Score the rule against confirmed names instead of previewing unnamed recordings}
        {--detail : Include every recording\'s verdict and evidence in the JSON report}
        {--json= : Write the report to this path as JSON}';

    protected $description = 'Preview or measure the speaker-naming rule; never writes a name.';

    public function handle(SpeakerNaming $naming, SpeakerNamingRule $rule): int
    {
        $measure = (bool) $this->option('measure');
        $cohortOf = $measure ? $this->cohortLookup() : [];

        $report = $this->emptyReport();
        $conflicts = [];
        $verdicts = [];
        $detail = (bool) $this->option('detail');

        $this->recordings($measure)->lazyById(200)->each(function (Sermon $sermon) use ($naming, $rule, $measure, $cohortOf, $detail, &$report, &$conflicts, &$verdicts): void {
            $evidence = $naming->evidenceForSermon($sermon);
            $verdict = $rule->decide($evidence['written'], $evidence['voice']);
            $cohort = $measure ? ($cohortOf[$sermon->preacher_id] ?? 'visitor') : 'unnamed';

            foreach (['all', $cohort] as $bucket) {
                $report = $this->tally($report, $bucket, $verdict, $evidence['voice'], $measure ? $sermon->preacher_id : null);
            }

            if ($detail) {
                $verdicts[] = [
                    'sermon_id' => $sermon->id,
                    'date' => $sermon->date->toDateString(),
                    'service' => $sermon->service?->value,
                    'tagged_preacher_id' => $sermon->preacher_id,
                    'outcome' => $verdict->outcome,
                    'basis' => $verdict->basis,
                    'preacher_id' => $verdict->preacherId,
                    'proposals' => $verdict->proposals,
                    'voice_similarity' => $verdict->voiceSimilarity,
                    'voice' => $evidence['voice'],
                    'written_preacher_ids' => array_values(array_unique(array_merge(...array_column($evidence['written'], 'preacher_ids') ?: [[]]))),
                    'written_exact' => array_column($evidence['written'], 'exact_service'),
                ];
            }

            if ($verdict->outcome === SpeakerNamingVerdict::CONFLICT) {
                $conflicts[] = ['sermon_id' => $sermon->id, 'date' => $sermon->date->toDateString(), 'tagged' => $sermon->preacher_id, 'proposals' => $verdict->proposals];
            }
        });

        $output = $report['all'] + ['conflicts' => $conflicts, 'cohorts' => array_diff_key($report, ['all' => true])];
        if ($detail) {
            $output['verdicts'] = $verdicts;
        }

        $this->renderTable($output, $measure);

        $path = $this->option('json');
        if (is_string($path) && $path !== '') {
            file_put_contents($path, json_encode($output, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
            $this->info("Report written to {$path}");
        }

        return self::SUCCESS;
    }

    /**
     * @return Builder<Sermon>
     */
    private function recordings(bool $measure): Builder
    {
        $confirmed = [PreacherSource::Id3->value, PreacherSource::Manual->value];

        return Sermon::query()
            ->when(
                $measure,
                fn (Builder $query) => $query
                    ->whereNotNull('preacher_id')
                    ->whereIn('preacher_source', $confirmed)
                    ->whereIn('id', SpeakerEmbedding::query()->select('sermon_id')->where('status', SpeakerEmbedding::STATUS_EMBEDDED)),
                fn (Builder $query) => $query->where(fn (Builder $inner) => $inner
                    ->whereNull('preacher_source')
                    ->orWhereNotIn('preacher_source', $confirmed)),
            )
            ->orderBy('id');
    }

    /**
     * @return array<int, string> preacher id => cohort
     */
    private function cohortLookup(): array
    {
        $counts = Sermon::query()
            ->whereNotNull('preacher_id')
            ->whereIn('preacher_source', [PreacherSource::Id3->value, PreacherSource::Manual->value])
            ->selectRaw('preacher_id, count(*) as recordings')
            ->groupBy('preacher_id')
            ->pluck('recordings', 'preacher_id');

        return $counts->map(fn (int $count): string => match (true) {
            $count >= self::DOMINANT_RECORDINGS => 'dominant',
            $count >= self::REGULAR_RECORDINGS => 'regular',
            default => 'visitor',
        })->all();
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function emptyReport(): array
    {
        return ['all' => $this->emptyBucket()];
    }

    /**
     * @return array<string, mixed>
     */
    private function emptyBucket(): array
    {
        return [
            'recordings' => 0,
            'outcomes' => [
                SpeakerNamingVerdict::NAMED => 0,
                SpeakerNamingVerdict::PROPOSAL => 0,
                SpeakerNamingVerdict::CONFLICT => 0,
                SpeakerNamingVerdict::WAITS => 0,
            ],
            'basis' => [],
            'named' => ['correct' => 0, 'wrong' => 0],
            'voice_top1' => ['correct' => 0, 'n' => 0],
        ];
    }

    /**
     * @param  array<string, array<string, mixed>>  $report
     * @param  list<array{preacher_id: int, similarity: float}>  $voice
     * @return array<string, array<string, mixed>>
     */
    private function tally(array $report, string $bucket, SpeakerNamingVerdict $verdict, array $voice, ?int $truth): array
    {
        $report[$bucket] ??= $this->emptyBucket();
        $report[$bucket]['recordings']++;
        $report[$bucket]['outcomes'][$verdict->outcome]++;
        $report[$bucket]['basis'][$verdict->basis] = ($report[$bucket]['basis'][$verdict->basis] ?? 0) + 1;

        if ($truth !== null) {
            if ($verdict->outcome === SpeakerNamingVerdict::NAMED) {
                $report[$bucket]['named'][$verdict->preacherId === $truth ? 'correct' : 'wrong']++;
            }

            if ($voice !== []) {
                $report[$bucket]['voice_top1']['n']++;
                $report[$bucket]['voice_top1']['correct'] += $voice[0]['preacher_id'] === $truth ? 1 : 0;
            }
        }

        return $report;
    }

    /**
     * @param  array<string, mixed>  $output
     */
    private function renderTable(array $output, bool $measure): void
    {
        $rows = [['all', ...$this->row($output, $measure)]];
        foreach ($output['cohorts'] as $name => $bucket) {
            $rows[] = [$name, ...$this->row($bucket, $measure)];
        }

        $this->table(
            ['group', 'recordings', 'named', 'proposal', 'conflict', 'waits', ...($measure ? ['named wrong', 'voice top-1'] : [])],
            $rows,
        );
        $this->info($measure ? 'Measurement over confirmed names. Nothing written.' : 'Preview over unnamed recordings. Nothing written.');
    }

    /**
     * @param  array<string, mixed>  $bucket
     * @return list<int|string>
     */
    private function row(array $bucket, bool $measure): array
    {
        $row = [
            $bucket['recordings'],
            $bucket['outcomes'][SpeakerNamingVerdict::NAMED],
            $bucket['outcomes'][SpeakerNamingVerdict::PROPOSAL],
            $bucket['outcomes'][SpeakerNamingVerdict::CONFLICT],
            $bucket['outcomes'][SpeakerNamingVerdict::WAITS],
        ];

        if ($measure) {
            $row[] = $bucket['named']['wrong'];
            $row[] = "{$bucket['voice_top1']['correct']}/{$bucket['voice_top1']['n']}";
        }

        return $row;
    }
}
