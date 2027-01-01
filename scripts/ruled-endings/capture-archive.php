<?php

declare(strict_types=1);

/**
 * Plans every current whole-service recording on this machine with the code as it stands, and prints one JSON line for
 * each. The first line names every recording that should follow. Started by capture-archive.sh: shard, shards, label, how far
 * to move the saved word timings, or none ({@see DriftedWordTimings}), and the run ids to keep to, if not all.
 */

use App\Models\MediaProcessingLog;
use App\Models\ServiceSection;
use App\Services\ChurchService\OutputEdgeDecodeWindow;
use App\Services\ChurchService\OutputEdgeWordTimings;
use App\Services\DetectorEvaluation\BankedRunInputs;
use App\Support\CodeRevision;
use Illuminate\Support\Facades\DB;
use Tests\Support\DriftedWordTimings;
use Tests\Support\FrozenEdgeReads;
use Tests\Support\PlannedRun;

require __DIR__.'/read-only-session.php';

[, $shard, $shards, $label, $drift] = [...$argv, null, null, null, null, null];
$only = array_map(intval(...), array_slice($argv, 5));
if (! ctype_digit((string) $shard) || ! ctype_digit((string) $shards) || (int) $shard >= (int) $shards || ! array_all(array_slice($argv, 5), static fn (string $id): bool => ctype_digit($id))) {
    throw new InvalidArgumentException('Pass the shard, from 0, the number of shards, a label, a drift and any run ids, each on its own');
}

if ($drift !== 'none') {
    [$direction, $seconds] = explode(':', (string) $drift);
    $app->bind(OutputEdgeWordTimings::class, static fn (): DriftedWordTimings => new DriftedWordTimings($app->make(OutputEdgeDecodeWindow::class), $direction, (float) $seconds));
}

// The trims before extraction record what they measure. Stopped here, so that the read-only session is a backstop.
MediaProcessingLog::saving(static fn (): bool => false);
ServiceSection::saving(static fn (): bool => false);

$members = [];
$leftOut = [];
foreach (MediaProcessingLog::query()->withCount('serviceSections')->orderBy('id')->cursor() as $run) {
    $why = match (true) {
        ! $run->isWholeServiceRun() => 'not a whole service',
        $run->superseded_at !== null => 'superseded',
        $run->isExcluded() => 'excluded',
        $run->service_sections_count === 0 => 'no sections',
        $only !== [] && ! in_array($run->id, $only, true) => 'not asked for',
        default => null,
    };
    if ($why === null) {
        $members[] = $run->id;
    } else {
        $leftOut[$why] = ($leftOut[$why] ?? 0) + 1;
    }
}

$print = static function (array $line): void {
    echo json_encode($line, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION)."\n";
};
if (($unknown = array_diff($only, $members)) !== []) {
    throw new InvalidArgumentException('Not current whole-service recordings: '.implode(', ', $unknown));
}
$print(['header' => [
    'label' => $label, 'revision' => CodeRevision::current() ?? throw new RuntimeException('Unknown revision'),
    'settings_sha256' => hash('sha256', serialize(config('media-processing'))), 'members' => $members, 'left_out' => $leftOut,
]]);

foreach ($members as $position => $id) {
    if ($position % (int) $shards !== (int) $shard) {
        continue;
    }

    $started = microtime(true);
    $reads = new FrozenEdgeReads;
    $app->forgetScopedInstances();
    DB::beginTransaction();

    try {
        $run = MediaProcessingLog::query()->findOrFail($id);
        $record = app(BankedRunInputs::class)->within($run, static function () use ($run, $guardDisks): array {
            $guardDisks();

            return PlannedRun::record($run);
        });
        $print([...$record, 'reads' => $reads->manifest(), 'seconds' => round(microtime(true) - $started, 2)]);
    } catch (Throwable $error) {
        $print(['run' => $id, 'error' => $error::class.': '.$error->getMessage()]);
    } finally {
        DB::rollBack();
    }
}
