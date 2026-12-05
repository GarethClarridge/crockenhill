<?php

declare(strict_types=1);

namespace App\Services\HistoricMedia;

use App\Support\ServiceArtifactDisk;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Probe the storage a frozen rerun shares with its workers.
 * Delete once the corpus re-run's batches are accepted.
 */
class HistoricRoundStorage
{
    public function probe(string $disk): ?string
    {
        $path = '.rerun-watch-probe-'.getmypid();

        try {
            $storage = Storage::disk($disk);

            if (! $storage->put($path, 'probe') || $storage->get($path) !== 'probe') {
                return 'probe file could not be written and read back';
            }

            $storage->delete($path);

            return null;
        } catch (Throwable $exception) {
            return 'probe failed: '.$exception->getMessage();
        }
    }

    public function freeGigabytes(?string $disk = null): ?float
    {
        try {
            $free = disk_free_space(Storage::disk($disk ?? ServiceArtifactDisk::name())->path(''));
        } catch (Throwable) {
            return null;
        }

        return $free === false ? null : $free / 1_000_000_000;
    }
}
