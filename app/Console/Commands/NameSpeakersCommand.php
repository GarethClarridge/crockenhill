<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\ApplySpeakerNaming;
use App\Data\SpeakerNamingVerdict;
use App\Enums\PreacherSource;
use App\Models\Sermon;
use App\Models\ServiceSection;
use App\Models\SpeakerEmbedding;
use App\Services\Preacher\EcapaSpeakerIdentificationService;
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
 * The per-bar table and the talk figures are asked of {@see SpeakerNamingRule} itself, over the
 * evidence {@see SpeakerNaming} gathers for it, so they describe the rule that names. `talks`
 * scores talks whose speaker a person confirmed, and again with that speaker taken out of the
 * library: how often is someone it has never heard named as somebody else?
 *
 * Applying a verdict is a separate, later step. Not a one-shot: step 6 and the weekly pipeline
 * reuse this report.
 */
class NameSpeakersCommand extends Command
{
    /** @var list<float> */
    private const array BARS = [0.80, 0.85, 0.90, 0.93, 0.95, 0.97];

    /** A speaker with at least this many confirmed recordings is dominant (the pastor-like few). */
    private const int DOMINANT_RECORDINGS = 50;

    /** A speaker with at least this many is a regular preacher; fewer is a visitor. */
    private const int REGULAR_RECORDINGS = 5;

    protected $signature = 'speakers:name
        {--measure : Score the rule against confirmed names instead of previewing unnamed recordings}
        {--from= : With --measure, score only recordings dated on or after this day (YYYY-MM-DD); the library stays whole}
        {--exclude= : With --measure, a JSON file listing sermon ids to leave out of the scoring}
        {--apply : Write each named verdict onto its sermon as an automatic name (needs --undo, not with --measure)}
        {--undo= : With --apply, the JSON file that records what each written sermon held before}
        {--sermon=* : Only these sermon ids}
        {--detail : Include every recording\'s verdict and evidence in the JSON report}
        {--json= : Write the report to this path as JSON}';

    protected $description = 'Preview or measure the speaker-naming rule; never writes a name.';

    public function handle(SpeakerNaming $naming, SpeakerNamingRule $rule, ApplySpeakerNaming $applier): int
    {
        $measure = (bool) $this->option('measure');
        $apply = (bool) $this->option('apply');
        $undoPath = is_string($this->option('undo')) ? (string) $this->option('undo') : '';

        if ($apply && ($measure || $undoPath === '' || ! is_dir(dirname($undoPath)))) {
            $this->error('--apply needs --undo=<file in an existing folder> and cannot be combined with --measure.');

            return self::FAILURE;
        }

        $applied = 0;
        $undo = [];
        $sermonIds = array_values(array_map(intval(...), (array) $this->option('sermon')));
        $counts = $measure ? $this->recordingCounts() : [];
        $cohortOf = array_map(fn (int $count): string => $this->cohortFor($count), $counts);
        $minCommon = $rule->commonSpeakerRecordings();
        $bars = array_fill_keys(array_map('strval', self::BARS), ['named' => 0, 'correct' => 0, 'wrong' => 0, 'open_set_n' => 0, 'open_set_false' => 0]);

        $report = $this->emptyReport();
        $conflicts = [];
        $verdicts = [];
        $detail = (bool) $this->option('detail');

        $this->recordings($measure, $this->fromDate(), $this->excludedIds(), $sermonIds)->lazyById(200)->each(function (Sermon $sermon) use ($naming, $rule, $applier, $measure, $apply, $undoPath, $cohortOf, $counts, $minCommon, $detail, &$report, &$conflicts, &$verdicts, &$bars, &$applied, &$undo): void {
            $evidence = $naming->evidenceForSermon($sermon);
            $verdict = $rule->decide($evidence['written'], $evidence['voice']);
            $cohort = $measure ? ($cohortOf[$sermon->preacher_id] ?? 'visitor') : 'unnamed';

            foreach (['all', $cohort] as $bucket) {
                $report = $this->tally($report, $bucket, $verdict, $evidence['voice'], $measure ? $sermon->preacher_id : null);
            }

            if ($apply && $verdict->outcome === SpeakerNamingVerdict::NAMED && $verdict->preacherId !== null && ($before = $applier->name($sermon, $verdict)) !== null) {
                $undo[] = $before;
                $applied++;
                file_put_contents($undoPath, json_encode($undo, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
            }

            if ($measure) {
                $bars = $this->scoreBars($bars, $sermon, $evidence['voice'], $naming, $rule, $counts, $minCommon);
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
        if ($apply) {
            $output['applied'] = $applied;
        }
        if ($measure) {
            $output['voice_alone'] = ['min_recordings' => $minCommon, 'bars' => $this->formatBars($bars)];
            // --from, --exclude and --sermon choose sermons, so they say nothing about talks.
            $output['talks'] = $this->scoreTalks($naming, $rule);
        }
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

    private function fromDate(): ?string
    {
        $from = $this->option('from');

        return is_string($from) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) === 1 ? $from : null;
    }

    /**
     * @return list<int>
     */
    private function excludedIds(): array
    {
        $path = $this->option('exclude');

        if (! is_string($path) || $path === '' || ! is_file($path)) {
            return [];
        }

        $decoded = json_decode((string) file_get_contents($path), true);

        return is_array($decoded) ? array_values(array_map(intval(...), $decoded)) : [];
    }

    /**
     * @param  list<int>  $excluded
     * @param  list<int>  $only
     * @return Builder<Sermon>
     */
    private function recordings(bool $measure, ?string $from = null, array $excluded = [], array $only = []): Builder
    {
        $confirmed = [PreacherSource::Id3->value, PreacherSource::Manual->value];

        return Sermon::query()
            ->when($only !== [], fn (Builder $query) => $query->whereIn('id', $only))
            ->when(
                $measure,
                fn (Builder $query) => $query
                    ->whereNotNull('preacher_id')
                    ->whereIn('preacher_source', $confirmed)
                    ->when($from !== null, fn (Builder $inner) => $inner->whereDate('date', '>=', $from))
                    ->when($excluded !== [], fn (Builder $inner) => $inner->whereNotIn('id', $excluded))
                    ->whereIn('id', SpeakerEmbedding::query()->select('sermon_id')->where('status', SpeakerEmbedding::STATUS_EMBEDDED)),
                fn (Builder $query) => $query->where(fn (Builder $inner) => $inner
                    ->whereNull('preacher_source')
                    ->orWhereNotIn('preacher_source', $confirmed)),
            )
            ->orderBy('id');
    }

    /**
     * @return array<int, int> preacher id => confirmed recordings
     */
    private function recordingCounts(): array
    {
        return Sermon::query()
            ->whereNotNull('preacher_id')
            ->whereIn('preacher_source', [PreacherSource::Id3->value, PreacherSource::Manual->value])
            ->selectRaw('preacher_id, count(*) as recordings')
            ->groupBy('preacher_id')
            ->pluck('recordings', 'preacher_id')
            ->map(fn (mixed $count): int => (int) $count)
            ->all();
    }

    private function cohortFor(int $count): string
    {
        return match (true) {
            $count >= self::DOMINANT_RECORDINGS => 'dominant',
            $count >= self::REGULAR_RECORDINGS => 'regular',
            default => 'visitor',
        };
    }

    /**
     * Score every bar for one confirmed recording.
     *
     * Precision: where the rule's voice-alone test would pass at the bar, was it right?
     * Open set: for a recording whose speaker is not common, rank with their own record removed
     * (the library has never heard them) and count how often someone else still passes.
     *
     * @param  array<string, array<string, int>>  $bars
     * @param  list<array{preacher_id: int, similarity: float, recordings: int}>  $voice
     * @param  array<int, int>  $counts
     * @return array<string, array<string, int>>
     */
    private function scoreBars(array $bars, Sermon $sermon, array $voice, SpeakerNaming $naming, SpeakerNamingRule $rule, array $counts, int $minCommon): array
    {
        if ($sermon->preacher_id === null) {
            return $bars;
        }

        $uncommon = ($counts[$sermon->preacher_id] ?? 0) < $minCommon;
        $open = $uncommon ? $naming->evidenceForSermon($sermon, $sermon->preacher_id)['voice'] : [];

        foreach (self::BARS as $bar) {
            $key = (string) $bar;
            if ($rule->voiceAloneQualifies($voice, $bar)) {
                $bars[$key]['named']++;
                $bars[$key][$voice[0]['preacher_id'] === $sermon->preacher_id ? 'correct' : 'wrong']++;
            }
            if ($uncommon) {
                $bars[$key]['open_set_n']++;
                $bars[$key]['open_set_false'] += $rule->voiceAloneQualifies($open, $bar) ? 1 : 0;
            }
        }

        return $bars;
    }

    /**
     * The whole rule, at its ruled bars, over talks whose speaker a person confirmed.
     *
     * @return array{confirmed: int, named: array{correct: int, wrong: int}, open_set_n: int, open_set_false: int, open_set_false_sections: list<int>}
     */
    private function scoreTalks(SpeakerNaming $naming, SpeakerNamingRule $rule): array
    {
        $talks = ['confirmed' => 0, 'named' => ['correct' => 0, 'wrong' => 0], 'open_set_n' => 0, 'open_set_false' => 0, 'open_set_false_sections' => []];

        $embedded = SpeakerEmbedding::query()
            ->whereNotNull('service_section_id')
            ->where('model_version', EcapaSpeakerIdentificationService::MODEL_VERSION)
            ->where('status', SpeakerEmbedding::STATUS_EMBEDDED)
            ->select('service_section_id');

        ServiceSection::query()->whereIn('id', $embedded)->lazyById(200)->each(function (ServiceSection $section) use ($naming, $rule, &$talks): void {
            $reviewed = $section->reviewedTalkSpeaker();
            $truth = $reviewed['preacher_id'] ?? null;

            // An automatic acceptance is the rule's own answer, so it cannot score the rule.
            if (! is_int($truth) || ($reviewed['source'] ?? null) !== PreacherSource::Manual->value) {
                return;
            }

            $talks['confirmed']++;
            $closed = $naming->evidenceForSection($section);
            $verdict = $rule->decide($closed['written'], $closed['voice']);

            if ($verdict->outcome === SpeakerNamingVerdict::NAMED) {
                $talks['named'][$verdict->preacherId === $truth ? 'correct' : 'wrong']++;
            }

            $open = $naming->evidenceForSection($section, $truth);
            $unheard = $rule->decide($open['written'], $open['voice']);
            $talks['open_set_n']++;

            if ($unheard->outcome === SpeakerNamingVerdict::NAMED && $unheard->preacherId !== $truth) {
                $talks['open_set_false']++;
                $talks['open_set_false_sections'][] = $section->id;
            }
        });

        return $talks;
    }

    /**
     * @param  array<string, array<string, int>>  $bars
     * @return array<string, array<string, int>>
     */
    private function formatBars(array $bars): array
    {
        $formatted = [];
        foreach ($bars as $bar => $row) {
            $formatted[number_format((float) $bar, 2)] = $row;
        }

        return $formatted;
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
        if (isset($output['talks'])) {
            $talks = $output['talks'];
            $this->info("Talks confirmed by hand: {$talks['confirmed']}; named right {$talks['named']['correct']}, wrong {$talks['named']['wrong']}; with the speaker unheard, {$talks['open_set_false']}/{$talks['open_set_n']} named as someone else.");
        }

        $this->info(match (true) {
            $measure => 'Measurement over confirmed names. Nothing written.',
            isset($output['applied']) => "Applied: {$output['applied']} sermons named.",
            default => 'Preview over unnamed recordings. Nothing written.',
        });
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
