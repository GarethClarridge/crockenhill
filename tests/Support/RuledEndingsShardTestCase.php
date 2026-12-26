<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Exceptions\OutputEdgeTimingsMissing;
use App\Models\MediaProcessingLog;
use App\Models\ServiceSection;
use App\Services\ChurchService\CueSafeExtractionPlan;
use App\Services\ChurchService\OutputEdges\OutputEdgeEvidence;
use App\Services\ChurchService\SongMusicEdit;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Integration\Services\ChurchService\RuledEndingsRegressionTest;

abstract class RuledEndingsShardTestCase extends RuledEndingsTestCase
{
    protected const SHARD = 0;

    /** @var list<array{section:int,status:string}> */
    private array $music = [];

    private string $variant;

    private float $started;

    private string $capturePath;

    private string $captureName = '';

    private ?OutputEdgeEvidence $evidence = null;

    /** @return array<string, array{string}> */
    public static function fixtures(): array
    {
        return RuledEndingsShards::fixtures(static::SHARD);
    }

    #[Test]
    #[DataProvider('fixtures')]
    public function a_captured_runs_edges_keep_their_rulings(string $path): void
    {
        $this->variant = (string) getenv('EDGE_REPLAY_VARIANT');
        if ($this->variant !== '') {
            config(['media-processing.evidence_song_edges' => false]);
            $this->assertNotSame('', (string) getenv('EDGE_REPLAY_RUN'));
            $this->assertContains($this->variant, [...array_keys(EdgeReplayReport::VARIANTS), 'music']);
            if ($this->variant === 'music') {
                $this->app->instance(SongMusicEdit::class, new SongMusicEdit(true, function (int $section, string $status): void {
                    $this->music[] = ['section' => $section, 'status' => $status];
                }));
            }
            if (isset(EdgeReplayReport::VARIANTS[$this->variant])) {
                [$rule, $candidate] = EdgeReplayReport::VARIANTS[$this->variant];
                $this->app->singleton($rule, $candidate);
            }
        }
        $this->started = microtime(true);
        $this->capturePath = $path;
        $capture = json_decode((string) gzdecode((string) file_get_contents($path)), true, flags: JSON_THROW_ON_ERROR);
        $this->captureName = basename($path, '.json.gz');

        $this->checkCapture($capture);
    }

    /**
     * Every song, talk and reading of a capture is planned from one reading of its evidence. The sermon still goes through
     * the resolver, which composes it from the rebuilt run; {@see RuledEndingsRegressionTest} plans sections that way too.
     *
     * @return array<string, mixed>
     */
    protected function planForRuling(MediaProcessingLog $log, ?int $sectionId): array
    {
        if ($sectionId === null) {
            return parent::planForRuling($log, null);
        }

        $this->evidence ??= OutputEdgeEvidence::of($log->fresh() ?? $log);
        $section = $this->evidence->sections()->firstOrFail(static fn (ServiceSection $section): bool => $section->id === $sectionId);

        return app(CueSafeExtractionPlan::class)->forSection($section, evidence: $this->evidence);
    }

    protected function afterRulings(MediaProcessingLog $log): void
    {
        $capture = $this->captureName;
        $plans = [];
        foreach ($log->serviceSections()->whereIn('section_type', ['song', 'short_talk', 'bible_reading'])->orderBy('start_time')->orderBy('id')->get() as $section) {
            $plans['section:'.$section->id] = $this->planOrRefusal($log, $section->id);
        }
        $plans['sermon'] = $this->planOrRefusal($log, null);

        $actual = RuledEndingPlanSnapshots::normalise($plans);
        if ((string) getenv('EDGE_REPLAY_RUN') !== '' && RuledEndingPlanSnapshots::updating()) {
            $this->fail('Replay cannot update snapshots.');
        }
        if (RuledEndingPlanSnapshots::updating()) {
            RuledEndingPlanSnapshots::write($capture, $plans);
        }
        $recorded = RuledEndingPlanSnapshots::read($capture);
        $this->assertNotNull($recorded, $capture.': no plan snapshot; see RuledEndingPlanSnapshots');
        [$rule, $candidate] = EdgeReplayReport::VARIANTS[$this->variant] ?? [null, $this->variant === 'music' ? SongMusicEdit::class : null];
        $assessments = $rule === null ? $this->music : app($rule)->assessments;
        EdgeReplayReport::export($this->capturePath, $log->id, $recorded, $actual, microtime(true) - $this->started, [
            'variant' => $this->variant,
            'candidate_sha256' => $candidate === null ? null : hash_file('sha256', (string) (new \ReflectionClass($candidate))->getFileName()),
            'assessments' => $assessments,
        ]);
        $differences = RuledEndingPlanSnapshots::differences($recorded, $actual);
        $this->assertSame([], $differences, $capture.': '.count($differences)." differences from the recorded plans\n".implode("\n", array_slice($differences, 0, 20)));
    }

    /**
     * A capture trimmed to one edge has no evidence for its other outputs; which evidence each asks for is recorded.
     *
     * @return array<string, mixed>
     */
    private function planOrRefusal(MediaProcessingLog $log, ?int $sectionId): array
    {
        try {
            return $this->plannedOutput($log, $sectionId);
        } catch (OutputEdgeTimingsMissing $exception) {
            return ['refused' => $exception->getMessage(), 'window' => $exception->window];
        }
    }
}
