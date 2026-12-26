<?php

declare(strict_types=1);

/**
 * Project the musical edits from replay.php without reading a recording or database.
 * Pipe the resulting JSONL to a private file and pass it to summarise.py.
 */
use App\Support\CodeRevision;
use Tests\Support\MusicalBoundaryCandidate;
use Tests\Support\MusicalEditReplay;
use Tests\Support\SongOwnershipCandidate;

require __DIR__.'/../../vendor/autoload.php';

$revision = CodeRevision::current(dirname(__DIR__, 2)) ?? throw new RuntimeException('Unknown revision');
$hashes = [];
foreach ([SongOwnershipCandidate::class, MusicalBoundaryCandidate::class] as $class) {
    $hashes[$class] = hash_file('sha256', (new ReflectionClass($class))->getFileName());
}
while (($line = fgets(STDIN)) !== false) {
    $row = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
    if (isset($row['missing'])) {
        echo $line;

        continue;
    }
    if ($row['revision'] !== $revision || array_diff_assoc($hashes, $row['candidates']) || ! isset($row['seconds']['repeat'])) {
        throw new RuntimeException('Replay the baseline and music observations with this revision first');
    }
    $started = microtime(true);
    $row = MusicalEditReplay::project($row);
    $row['seconds']['music'] = microtime(true) - $started;
    echo json_encode($row, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION)."\n";
}
