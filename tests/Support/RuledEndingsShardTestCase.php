<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Exceptions\OutputEdgeTimingsMissing;
use App\Models\MediaProcessingLog;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

abstract class RuledEndingsShardTestCase extends RuledEndingsTestCase
{
    protected const SHARD = 0;

    private string $captureName = '';

    /** @return array<string, array{string}> */
    public static function fixtures(): array
    {
        return RuledEndingsShards::fixtures(static::SHARD);
    }

    #[Test]
    #[DataProvider('fixtures')]
    public function a_captured_runs_edges_keep_their_rulings(string $path): void
    {
        $capture = json_decode((string) gzdecode((string) file_get_contents($path)), true, flags: JSON_THROW_ON_ERROR);
        $this->captureName = basename($path, '.json.gz');

        $this->checkCapture($capture);
    }

    protected function afterRulings(MediaProcessingLog $log): void
    {
        $capture = $this->captureName;
        $plans = [];
        foreach ($log->serviceSections()->whereIn('section_type', ['song', 'short_talk', 'bible_reading'])->orderBy('start_time')->orderBy('id')->get() as $section) {
            $plans['section:'.$section->id] = $this->planOrRefusal($log, $section->id);
        }
        $plans['sermon'] = $this->planOrRefusal($log, null);

        if (RuledEndingPlanSnapshots::updating()) {
            RuledEndingPlanSnapshots::write($capture, $plans);
        }
        $recorded = RuledEndingPlanSnapshots::read($capture);
        $this->assertNotNull($recorded, $capture.': no plan snapshot; see RuledEndingPlanSnapshots');
        $differences = RuledEndingPlanSnapshots::differences($recorded, RuledEndingPlanSnapshots::normalise($plans));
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
