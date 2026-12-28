<?php

declare(strict_types=1);

/**
 * Compares two captures made by capture-archive.sh. The whole comparison goes to standard output as JSON and a summary to
 * standard error. Exits 1 when any recording could not be compared, and with --parity when anything changed at all.
 *
 *     vendor/bin/sail php scripts/ruled-endings/compare-archive.php [--parity] BEFORE AFTER > storage/scratch/comparison.json
 */

use Tests\Support\PlannedRunComparison;

require __DIR__.'/../../vendor/autoload.php';

$arguments = array_slice($argv, 1);
$parity = in_array('--parity', $arguments, true);
$names = array_values(array_diff($arguments, ['--parity']));
if (count($names) !== 2) {
    fwrite(STDERR, "Name two captures.\n");
    exit(2);
}

$load = static function (string $name): array {
    $header = null;
    $runs = [];

    foreach (glob(dirname(__DIR__, 2).'/storage/scratch/edge-archive/'.basename($name).'/*.jsonl') ?: throw new RuntimeException("No capture called {$name}") as $path) {
        $file = fopen($path, 'r');
        $first = json_decode((string) fgets($file), true, flags: JSON_THROW_ON_ERROR)['header'];
        if ($header !== null && $header !== $first) {
            throw new RuntimeException("The code, settings or membership changed while {$name} was captured");
        }
        $header = $first;
        while (($line = fgets($file)) !== false) {
            preg_match('/\A\{"run":(\d+)/', $line, $id) || throw new RuntimeException("Unreadable line in {$path}");
            isset($runs[(int) $id[1]]) && throw new RuntimeException("Run {$id[1]} was captured twice in {$name}");
            // A shard that was stopped leaves a line with no end; its run then counts as not captured.
            if (str_ends_with($line, "}\n")) {
                $runs[(int) $id[1]] = $line;
            }
        }
        fclose($file);
    }

    return ['header' => $header, 'runs' => $runs];
};

[$before, $after] = array_map($load, $names);
$rulings = json_decode((string) file_get_contents(dirname(__DIR__, 2).'/tests/Fixtures/Rulings/edge-rulings.json'), true, flags: JSON_THROW_ON_ERROR)['rulings'];
$report = PlannedRunComparison::of($before, $after, $rulings);
echo json_encode([...$report, 'reasons' => ['before' => PlannedRunComparison::reasons($before['runs']), 'after' => PlannedRunComparison::reasons($after['runs'])]],
    JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION | JSON_PRETTY_PRINT)."\n";

$say = static fn (string $line): int|false => fwrite(STDERR, $line."\n");
$kinds = array_count_values(array_merge([], ...array_column($report['changes'], 'kinds')));
$say(sprintf('%d recordings and %d outputs compared. %s code, %s settings.', $report['runs'], $report['outputs'], $report['same_code'] ? 'Same' : 'Different', $report['same_settings'] ? 'same' : 'DIFFERENT'));
$say(sprintf('Not compared: %d not captured, %d with changed inputs, %d left the archive, %d joined it.', count($report['not_captured']), count($report['inputs_changed']), count($report['left']), count($report['joined'])));
$say(sprintf('Changed: %d outputs %s; %d recordings would gather different evidence.', count($report['changes']), json_encode($kinds, JSON_THROW_ON_ERROR), count($report['gathering'])));
$say(sprintf('To hear: %d. Coverage lost: %d.', count(array_filter(array_column($report['changes'], 'listen'))), count(array_filter(array_column($report['changes'], 'coverage_lost')))));

exit($report['complete'] && (! $parity || $report['unchanged']) ? 0 : 1);
