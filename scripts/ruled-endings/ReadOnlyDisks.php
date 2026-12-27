<?php

declare(strict_types=1);

/*
 * A replay's guard (10-29 night): every configured disk replaced by a copy whose adapter reads through and refuses
 * every write, delete, move and copy. "Rolled back" covers the database only: a replay inside the staging context
 * deleted 126 real clips through the section sync's cleanupExtractedAssets(). Laravel's `read-only` disk option needs
 * league/flysystem-read-only, which is not installed, so this decorates the adapter itself.
 */

use Illuminate\Filesystem\FilesystemAdapter as IlluminateDisk;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\Config;
use League\Flysystem\FileAttributes;
use League\Flysystem\Filesystem;
use League\Flysystem\FilesystemAdapter;

final class RefusingWritesAdapter implements FilesystemAdapter
{
    public function __construct(private readonly FilesystemAdapter $inner, private readonly string $disk, private readonly ?Closure $snapshot = null) {}

    private function refuse(string $operation, string $path): never
    {
        throw new RuntimeException("Replay guard: refused {$operation} on disk {$this->disk}: {$path}");
    }

    public function fileExists(string $path): bool
    {
        return $this->inner->fileExists($path);
    }

    public function directoryExists(string $path): bool
    {
        return $this->inner->directoryExists($path);
    }

    public function read(string $path): string
    {
        if ($this->snapshot !== null) {
            return ($this->snapshot)($this->disk, $path, fn (): string => $this->inner->read($path));
        }

        return $this->inner->read($path);
    }

    public function readStream(string $path)
    {
        if ($this->snapshot !== null) {
            $contents = $this->read($path);
            $stream = fopen('php://memory', 'w+b');
            fwrite($stream, $contents);
            rewind($stream);

            return $stream;
        }

        return $this->inner->readStream($path);
    }

    public function visibility(string $path): FileAttributes
    {
        return $this->inner->visibility($path);
    }

    public function mimeType(string $path): FileAttributes
    {
        return $this->inner->mimeType($path);
    }

    public function lastModified(string $path): FileAttributes
    {
        return $this->inner->lastModified($path);
    }

    public function fileSize(string $path): FileAttributes
    {
        return $this->inner->fileSize($path);
    }

    public function listContents(string $path, bool $deep): iterable
    {
        return $this->inner->listContents($path, $deep);
    }

    public function write(string $path, string $contents, Config $config): void
    {
        $this->refuse('write', $path);
    }

    public function writeStream(string $path, $contents, Config $config): void
    {
        $this->refuse('write', $path);
    }

    public function delete(string $path): void
    {
        $this->refuse('delete', $path);
    }

    public function deleteDirectory(string $path): void
    {
        $this->refuse('delete directory', $path);
    }

    public function createDirectory(string $path, Config $config): void
    {
        $this->refuse('create directory', $path);
    }

    public function setVisibility(string $path, string $visibility): void
    {
        $this->refuse('set visibility', $path);
    }

    public function move(string $source, string $destination, Config $config): void
    {
        $this->refuse('move', $source);
    }

    public function copy(string $source, string $destination, Config $config): void
    {
        $this->refuse('copy', $source);
    }
}

/** Replace every configured disk with its write-refusing copy; returns the disks guarded. */
function guardEveryDisk(?Closure $snapshot = null): array
{
    $guarded = [];
    foreach (array_keys(config('filesystems.disks')) as $name) {
        try {
            $disk = Storage::disk($name);
        } catch (Throwable) {
            continue; // a disk this machine cannot build is one nothing can write to either
        }
        if (! $disk instanceof IlluminateDisk) {
            continue;
        }
        $config = config("filesystems.disks.{$name}");
        $adapter = new RefusingWritesAdapter($disk->getAdapter(), $name, $snapshot);
        Storage::set($name, new IlluminateDisk(new Filesystem($adapter, $config), $adapter, $config));
        $guarded[] = $name;
    }

    return $guarded;
}
