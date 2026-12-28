<?php

declare(strict_types=1);

namespace Tests\Support;

use RuntimeException;

/**
 * Two captures of the archive set side by side ({@see PlannedRun}): the same recordings, planned by different code.
 *
 * A run is compared only when both captures read the same rows and files, so every difference reported is the code's. What
 * could not be compared is listed, never counted as unchanged. Two captures of the same code must show no change at all;
 * that is the parity a refactor is held to, and the proof that a difference elsewhere is not noise.
 *
 * It says what moved. Whether a moved cut is better is for an ear or an earlier ruling, which it lists beside the change.
 *
 * @phpstan-type Span array{start_time: float, end_time: float}
 */
final class PlannedRunComparison
{
    /** The kinds of change a listener could hear. */
    private const array AUDIBLE = ['cut', 'mp3_cut', 'fade', 'voice_removal'];

    /**
     * @param  array{header: array<string, mixed>, runs: array<int, string>}  $before  Each run's record as captured, in JSON
     * @param  array{header: array<string, mixed>, runs: array<int, string>}  $after
     * @param  list<array<string, mixed>>  $rulings
     * @return array<string, mixed>
     */
    public static function of(array $before, array $after, array $rulings = []): array
    {
        $rulings = self::rulingsByOutput($rulings);
        $report = [
            'before' => $before['header'], 'after' => $after['header'],
            'same_code' => $before['header']['revision'] === $after['header']['revision'],
            'same_settings' => $before['header']['settings_sha256'] === $after['header']['settings_sha256'],
            'left' => array_values(array_diff($before['header']['members'], $after['header']['members'])),
            'joined' => array_values(array_diff($after['header']['members'], $before['header']['members'])),
            'not_captured' => [], 'inputs_changed' => [],
            'runs' => 0, 'outputs' => 0, 'outcomes' => ['before' => [], 'after' => []],
            'changes' => [], 'gathering' => [],
        ];

        foreach (array_intersect($before['header']['members'], $after['header']['members']) as $run) {
            if (! isset($before['runs'][$run], $after['runs'][$run])) {
                $report['not_captured'][] = $run;

                continue;
            }

            $was = json_decode($before['runs'][$run], true, flags: JSON_THROW_ON_ERROR);
            $is = json_decode($after['runs'][$run], true, flags: JSON_THROW_ON_ERROR);

            if (isset($was['error']) || isset($is['error'])) {
                $report['not_captured'][] = $run;

                continue;
            }

            if (($changed = self::changedInputs($was, $is)) !== []) {
                $report['inputs_changed'][$run] = $changed;

                continue;
            }

            $report['runs']++;

            if ($was['would_gather'] !== $is['would_gather']) {
                $report['gathering'][] = ['run' => $run, 'no_longer' => self::without($was['would_gather'], $is['would_gather']), 'newly' => self::without($is['would_gather'], $was['would_gather'])];
            }

            foreach (array_unique([...array_keys($was['outputs']), ...array_keys($is['outputs'])]) as $key) {
                $report['outputs']++;
                $old = $was['outputs'][$key] ?? throw new RuntimeException("Run {$run} gained {$key} on the same rows");
                $new = $is['outputs'][$key] ?? throw new RuntimeException("Run {$run} lost {$key} on the same rows");

                foreach (['before' => $old, 'after' => $new] as $side => $output) {
                    $name = $output['outcome'].($output['waiting'] ? ', section waiting for review' : '');
                    $report['outcomes'][$side][$output['type']][$name] = ($report['outcomes'][$side][$output['type']][$name] ?? 0) + 1;
                }

                if ($old !== $new) {
                    $report['changes'][] = self::change($is, $key, $old, $new, $rulings[$run][$key] ?? []);
                }
            }
        }

        $report['complete'] = $report['not_captured'] === [] && $report['inputs_changed'] === [] && $report['left'] === [] && $report['joined'] === [];
        $report['unchanged'] = $report['complete'] && $report['changes'] === [] && $report['gathering'] === [];

        return $report;
    }

    /**
     * What each capture says of its outputs that are not simply ready, with the reason, so that a count can be traced.
     *
     * @param  array<int, string>  $runs
     * @return array<string, array<string, int>>
     */
    public static function reasons(array $runs): array
    {
        $reasons = [];

        foreach ($runs as $run) {
            foreach (json_decode($run, true, flags: JSON_THROW_ON_ERROR)['outputs'] ?? [] as $output) {
                // A missing window's message names its own times; the class of it is the outcome.
                $name = $output['outcome'] === 'missing_evidence' ? 'missing_evidence' : trim($output['outcome'].': '.($output['reason'] ?? ''), ': ');
                $reasons[$output['type']][$name] = ($reasons[$output['type']][$name] ?? 0) + 1;

                if (($output['unread'] ?? []) !== [] && $output['outcome'] !== 'missing_evidence') {
                    $reasons[$output['type']]['planned without evidence a rule looked for'] = ($reasons[$output['type']]['planned without evidence a rule looked for'] ?? 0) + 1;
                }
            }
        }

        foreach ($reasons as &$counts) {
            arsort($counts);
        }

        return $reasons;
    }

    /**
     * The stretches of the recording in one set of spans and not in the other.
     *
     * @param  list<Span>  $spans
     * @param  list<Span>  $without
     * @return list<Span>
     */
    public static function uncovered(array $spans, array $without): array
    {
        $left = [];

        foreach ($spans as $span) {
            $pieces = [$span];

            foreach ($without as $hole) {
                $kept = [];

                foreach ($pieces as $piece) {
                    $kept[] = ['start_time' => $piece['start_time'], 'end_time' => min($piece['end_time'], max($piece['start_time'], $hole['start_time']))];
                    $kept[] = ['start_time' => max($piece['start_time'], min($piece['end_time'], $hole['end_time'])), 'end_time' => $piece['end_time']];
                }

                $pieces = array_filter($kept, static fn (array $piece): bool => $piece['end_time'] - $piece['start_time'] > 0.0005);
            }

            $left = [...$left, ...array_values($pieces)];
        }

        return $left;
    }

    /**
     * @param  array<string, mixed>  $was
     * @param  array<string, mixed>  $is
     * @return list<string>
     */
    private static function changedInputs(array $was, array $is): array
    {
        $changed = array_values(array_filter(['source_sha256', 'rows_sha256'], static fn (string $input): bool => $was[$input] !== $is[$input]));
        // Other code may read a file the first did not; that is its doing. The same file must hold the same bytes.
        $files = array_any(array_keys(array_intersect_key($was['reads'], $is['reads'])), static fn (string $file): bool => $was['reads'][$file] !== $is['reads'][$file]);

        return $files ? [...$changed, 'files'] : $changed;
    }

    /**
     * @param  array<string, mixed>  $run
     * @param  array<string, mixed>  $old
     * @param  array<string, mixed>  $new
     * @param  list<array<string, mixed>>  $rulings
     * @return array<string, mixed>
     */
    private static function change(array $run, string $key, array $old, array $new, array $rulings): array
    {
        $video = static fn (array $output): array => $output['final']['segments'] ?? [];
        $mp3 = static fn (array $output): array => $output['final']['audio_segments'] ?? $video($output);
        $of = static fn (string $path): bool => data_get($old, $path) !== data_get($new, $path);
        $kinds = array_keys(array_filter([
            'cut' => $video($old) !== $video($new),
            'mp3_cut' => $mp3($old) !== $mp3($new) && ($video($old) === $video($new) || $mp3($new) !== $video($new)),
            'fade' => $of('plan.audio_fade_out'),
            'voice_removal' => $of('plan.audio_voice_removal'),
            'outcome' => $of('outcome') || $of('reason') || $of('also_held'),
            'ending' => $of('ending'),
            'answer_identity' => $of('answer_keys'),
            'unread_evidence' => $of('unread'),
            'planned_cut' => $of('plan.segments') || $of('plan.audio_segments'),
        ]));
        $added = self::uncovered($mp3($new), $mp3($old));
        $lost = $mp3($old) !== [] && $mp3($new) === [];

        return [
            'run' => $run['run'], 'service' => $run['service'], 'output' => $key, 'type' => $new['type'],
            // Nothing above moved, but the record did: the audit a refactor must also keep.
            'kinds' => $kinds === [] ? ['record'] : $kinds,
            'outcome' => [$old['outcome'], $new['outcome']], 'reason' => [$old['reason'] ?? null, $new['reason'] ?? null],
            'before' => $old['final'] ?? null, 'after' => $new['final'] ?? null,
            'removed' => self::uncovered($mp3($old), $mp3($new)), 'added' => $added,
            'reaches_into' => array_values(array_filter($run['sections'], static fn (array $section): bool => ! in_array($section['id'], $new['cut_from'], true)
                && array_any($added, static fn (array $span): bool => $span['start_time'] < $section['end_time'] && $span['end_time'] > $section['start_time']))),
            'operator_edges' => array_intersect_key($run['operator_edges'], array_flip($new['cut_from'])),
            'rulings' => $rulings,
            'coverage_lost' => $lost,
            'listen' => ! $lost && array_intersect($kinds, self::AUDIBLE) !== [],
            'differences' => RuledEndingPlanSnapshots::differences($old, $new),
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $from
     * @param  list<array<string, mixed>>  $these
     * @return list<array<string, mixed>>
     */
    private static function without(array $from, array $these): array
    {
        return array_values(array_filter($from, static fn (array $item): bool => ! in_array($item, $these, true)));
    }

    /**
     * Leads for a listener, not approvals: a ruling was made on one cut, and may be another reviewer's or a model's.
     *
     * @param  list<array<string, mixed>>  $rulings
     * @return array<int, array<string, list<array<string, mixed>>>>
     */
    private static function rulingsByOutput(array $rulings): array
    {
        $byOutput = [];

        foreach ($rulings as $ruling) {
            $key = $ruling['output'] === 'sermon' ? 'sermon' : (isset($ruling['section_id']) ? 'section:'.$ruling['section_id'] : null);

            if ($key !== null && ! ($ruling['superseded'] ?? false)) {
                $byOutput[(int) $ruling['run']][$key][] = ['by' => $ruling['answer_source'] ?? 'operator',
                    ...array_intersect_key($ruling, array_flip(['id', 'edge', 'expect', 'heard', 'ruled_time']))];
            }
        }

        return $byOutput;
    }
}
