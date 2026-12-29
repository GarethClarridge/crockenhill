<?php

declare(strict_types=1);

/**
 * Says where each spoken output in a capture opens, which rule put it there, what protects it and the moves before that.
 * Reads a capture made by capture-archive.sh and nothing else.
 *
 *     vendor/bin/sail php scripts/ruled-endings/trace-opening.php NAME RUN...    # those recordings, in words
 *     vendor/bin/sail php scripts/ruled-endings/trace-opening.php NAME           # the archive, counted by rule
 *
 * Exits 1 when a start has no move that explains it.
 */

use Tests\Support\OpeningTrace;

require __DIR__.'/../../vendor/autoload.php';

$name = basename($argv[1] ?? '');
$wanted = array_map(intval(...), array_slice($argv, 2));
$paths = $name === '' ? [] : (glob(dirname(__DIR__, 2)."/storage/scratch/edge-archive/{$name}/*.jsonl") ?: []);
if ($paths === []) {
    fwrite(STDERR, "Name a capture in storage/scratch/edge-archive.\n");
    exit(2);
}

$counts = [];
$unexplained = [];
foreach ($paths as $path) {
    foreach (file($path, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
        $run = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
        if (! isset($run['run']) || ($wanted !== [] && ! in_array($run['run'], $wanted, true))) {
            continue;
        }
        foreach ($run['outputs'] ?? [] as $key => $output) {
            $trace = $output['type'] === 'song' ? null : OpeningTrace::of($output);
            if ($trace === null) {
                continue;
            }
            $placedBy = $trace['placed_by'] ?? 'NOTHING EXPLAINS IT';
            $counts[$output['type']][$placedBy] = ($counts[$output['type']][$placedBy] ?? 0) + 1;
            if ($trace['placed_by'] === null) {
                $unexplained[] = "{$run['run']} {$key}";
            }
            if ($wanted !== []) {
                echo "{$run['run']} {$key} ({$output['type']}) opens at ".sprintf('%.2f', $trace['start']).": {$placedBy}\n";
                foreach ($trace['moves'] as $move) {
                    echo '    '.($move['to'] === null ? '(not kept)' : sprintf('%.2f', $move['to']))."  {$move['reason']}\n";
                }
                foreach ($trace['protections'] as $protection) {
                    echo "    protected: {$protection}\n";
                }
            }
        }
    }
}

if ($wanted === []) {
    foreach ($counts as $type => $reasons) {
        arsort($reasons);
        echo "{$type}\n";
        foreach ($reasons as $reason => $count) {
            echo sprintf("    %4d  %s\n", $count, $reason);
        }
    }
}
if ($unexplained !== []) {
    echo 'No move explains: '.implode(', ', $unexplained)."\n";
}

exit($unexplained === [] ? 0 : 1);
