<?php

declare(strict_types=1);

namespace Tests\Integration\Services\ChurchService;

use App\Services\ChurchService\CueSafeExtractionPlan;
use App\Services\ChurchService\OutputEdges\OutputEdgeEvidence;
use App\Services\ChurchService\SongMusicEdit;
use App\Services\Media\Audio\SustainedNotesTrack;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\EdgeReplayReport;
use Tests\Support\RuledEndingPlanSnapshots;
use Tests\Support\RuledEndingsTestCase;

/**
 * Private, explicitly invoked supplement to the historical shards. Capture one song per service
 * with --current --song-replay into storage/scratch/edge-replays/song-inputs, then run
 * vendor/bin/sail artisan test --compact scripts/ruled-endings/SongCaptureReplayTest.php.
 * Compare all proposed outputs with their frozen baseline, including the original mix.
 */
final class SongCaptureReplayTest extends RuledEndingsTestCase
{
    private const DIR = __DIR__.'/../../storage/scratch/edge-replays/';

    /** @return iterable<string, array{string, array<string,mixed>, array<string,string>,array<string,mixed>}> */
    public static function captures(): iterable
    {
        $targets = [];
        foreach (file(self::DIR.'review-v6.csv', FILE_IGNORE_NEW_LINES) as $line) {
            [$run, , , $key, $variant] = str_getcsv($line, escape: '');
            if (is_numeric($run)) {
                $targets[$run][$key] = $variant;
            }
        }
        $answers = [];
        $key = json_decode(file_get_contents(self::DIR.'../edge-review-20261226/key.json'), true, flags: JSON_THROW_ON_ERROR);
        $pairs = array_column($key, null, 'id');
        $review = json_decode(file_get_contents(self::DIR.'../edge-review-20261226/answers.json'), true, flags: JSON_THROW_ON_ERROR);
        foreach ($review['answers'] as $answer) {
            $pair = $pairs[$answer['id']];
            [, $section, $edge] = explode('-', $answer['id']);
            $answers[$answer['run']]['section:'.$section][$edge] = [$pair, $answer];
        }
        if (count($review['answers']) !== 33 || array_diff_key($answers, $targets)) {
            throw new \RuntimeException('Incomplete listening manifest');
        }
        foreach ($answers as $run => $sections) {
            if (array_diff_key($sections, $targets[$run])) {
                throw new \RuntimeException("Missing listening target for {$run}");
            }
        }
        // The private captures cover only a subset of the second page.
        $second = json_decode(file_get_contents(self::DIR.'../edge-review-20261226b/answers.json'), true, flags: JSON_THROW_ON_ERROR);
        $pairs = array_column(json_decode(file_get_contents(self::DIR.'../edge-review-20261226b/key.json'), true, flags: JSON_THROW_ON_ERROR), null, 'id');
        if (count($second['answers']) !== 27 || count($pairs) !== 27) {
            throw new \RuntimeException('Incomplete second listening manifest');
        }
        foreach ($second['answers'] as $answer) {
            [, $section, $edge] = explode('-', $answer['id']);
            if (isset($targets[$answer['run']]['section:'.$section])) {
                $answers[$answer['run']]['section:'.$section][$edge] = [$pairs[$answer['id']], $answer];
            }
        }
        $stream = fopen(self::DIR.'project-v6.jsonl', 'r');
        while (($line = fgets($stream)) !== false) {
            $row = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
            $id = $row['run'];
            if (! isset($targets[$id])) {
                continue;
            }
            $files = glob(self::DIR."song-inputs/guard-*-{$id}-s*.json.gz");
            if (count($files) !== 1) {
                throw new \RuntimeException("Expected one song capture for {$id}");
            }
            yield "service-{$id}" => [$files[0], array_intersect_key($row['baseline'], $targets[$id]), $targets[$id], $answers[$id] ?? []];
            unset($targets[$id]);
        }
        fclose($stream);
        if ($targets !== []) {
            throw new \RuntimeException('Incomplete baseline');
        }
    }

    #[Test]
    #[DataProvider('captures')]
    public function replay(string $path, array $baseline, array $targets, array $answers): void
    {
        $capture = json_decode(gzdecode(file_get_contents($path)), true, flags: JSON_THROW_ON_ERROR);
        $log = $this->prepareCapture($capture);
        $notes = SustainedNotesTrack::fromArray($capture['supplementary_notes']);
        self::assertNotNull($notes);
        $counts = [];
        $changed = [];
        foreach (['baseline', ...array_unique(array_values($targets)), 'shared'] as $name) {
            $shared = $name === 'shared';
            config(['media-processing.evidence_song_edges' => $shared]);
            foreach (EdgeReplayReport::VARIANTS as $variant => [$rule, $class]) {
                $this->app->singleton($rule, $variant === $name || ($shared && in_array($variant, ['voice', 'search'], true)) ? $class : $rule);
            }
            $music = [];
            $this->app->instance(SongMusicEdit::class, new SongMusicEdit($shared || $name === 'music', static function (int $id, string $status) use (&$music): void {
                $music[] = ['reason' => $status];
            }));
            $evidence = new OutputEdgeEvidence($log->fresh());
            $evidence->once('notes', static fn () => $notes);
            $planner = app(CueSafeExtractionPlan::class);
            foreach ($targets as $key => $target) {
                if (! $shared && $name !== 'baseline' && $target !== $name) {
                    continue;
                }
                $section = $evidence->sections()->firstWhere('id', (int) substr($key, 8));
                $plan = $planner->forSection($section, evidence: $evidence);
                $actual = RuledEndingPlanSnapshots::normalise(array_intersect_key($plan, array_flip(['segments', 'audio_fade_out', 'audio_voice_removal', 'audio_segments'])));
                $expected = $baseline[$key];
                unset($expected['reason']);
                if ($shared) {
                    foreach ($answers[$key] ?? [] as $edge => [$pair, $answer]) {
                        $this->checkAnswer($edge, $pair, $answer, $actual);
                    }
                } elseif ($name === 'baseline') {
                    self::assertEquals($expected, $actual, $key);
                } else {
                    if ($expected != $actual) {
                        $changed[$name][] = $key;
                    }
                    // Each of the three isolated rules has at least one blind win.
                    // Missing evidence or a no-op must fail even if all old snapshots match.
                    foreach ($answers[$key] ?? [] as $edge => [$pair, $answer]) {
                        if ($answer['preferred'] === 'new' && $pair['experiment'] === $name) {
                            self::assertNotEquals($expected, $actual, $pair['id']);
                            $this->checkAnswer($edge, $pair, $answer, $actual);
                        }
                    }
                }
            }
            if (! $shared && $name !== 'baseline') {
                $observations = $name === 'music' ? $music : app(EdgeReplayReport::VARIANTS[$name][0])->assessments;
                $counts[$name] = array_count_values(array_column($observations, 'reason'));
                self::assertNotEmpty($counts[$name], $name);
            }
        }
        $report = ['run' => $log->id, 'capture' => hash_file('sha256', $path), 'counts' => $counts, 'changed' => $changed];
        fwrite(STDERR, 'SONG_REPLAY '.json_encode($report, JSON_THROW_ON_ERROR)."\n");
    }

    /** @param array<string,mixed> $pair
     * @param  array<string,mixed>  $answer
     * @param  array<string,mixed>  $actual
     */
    private function checkAnswer(string $edge, array $pair, array $answer, array $actual): void
    {
        $alternatives = match ($answer['preferred']) {
            'new', 'new (shorter)' => ['after'],
            'today (shorter)' => ['before'],
            'both' => ['before', 'after'],
        };
        $signature = static fn (array $plan): array => $edge === 'start'
            ? [(float) $plan['segments'][0]['start_time']]
            : [(float) $plan['segments'][0]['end_time'], isset($plan['audio_fade_out']) ? (float) $plan['audio_fade_out'] : null,
                $plan['audio_voice_removal']];
        self::assertTrue(array_any($alternatives, static fn (string $version): bool => json_encode($signature($pair[$version]), JSON_THROW_ON_ERROR) === json_encode($signature($actual), JSON_THROW_ON_ERROR)), $pair['id']);
    }
}
