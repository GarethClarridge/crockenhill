<?php

declare(strict_types=1);

namespace App\Services\Media;

use App\Exceptions\RecordedVideoOutputMismatch;
use App\Models\MediaProcessingLog;
use App\Models\Sermon;
use App\Support\MediaProcessingVersion;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class RecordedVideoOutput
{
    /** @return array<string, mixed> */
    public function provenance(MediaProcessingLog $run): array
    {
        return $this->metadataProvenance($run->processing_id, $run->processing_metadata?->toArray() ?? []);
    }

    /**
     * @param  array<string, mixed>  $provenance
     * @return array{disk: string, path: string, size: int, sha256: string, provenance: array<string, mixed>}
     */
    public function record(MediaProcessingLog $run, string $key, string $disk, string $path, array $provenance): array
    {
        $output = ['disk' => $disk, 'path' => $path, ...$this->fileIdentity($disk, $path), 'provenance' => $provenance];
        $run->writeProcessingMetadata(function (array $metadata) use ($run, $key, $output, $provenance): array {
            if ($this->metadataProvenance($run->processing_id, $metadata) !== $provenance) {
                throw new RecordedVideoOutputMismatch('recorded_video_provenance_mismatch');
            }
            $metadata['media_outputs'][$key] = $output;

            return $metadata;
        });

        return $output;
    }

    /** @return array{disk: string, path: string, size: int, sha256: string, provenance: array<string, mixed>} */
    public function verified(MediaProcessingLog $run, string $key): array
    {
        $output = ($run->processing_metadata?->toArray() ?? [])['media_outputs'][$key] ?? null;
        if (! is_array($output) || ! is_string($output['disk'] ?? null) || ! is_string($output['path'] ?? null)
            || ! is_int($output['size'] ?? null) || ! is_string($output['sha256'] ?? null)) {
            throw new RecordedVideoOutputMismatch('recorded_video_output_missing');
        }
        if (! is_array($output['provenance'] ?? null) || $this->canonicalKeys($output['provenance']) !== $this->provenance($run)) {
            throw new RecordedVideoOutputMismatch('recorded_video_provenance_mismatch');
        }
        $identity = $this->fileIdentity($output['disk'], $output['path']);
        if ($identity['size'] !== $output['size']) {
            throw new RecordedVideoOutputMismatch('recorded_video_size_mismatch');
        }
        if (! hash_equals($output['sha256'], $identity['sha256'])) {
            throw new RecordedVideoOutputMismatch('recorded_video_hash_mismatch');
        }

        return $output;
    }

    /**
     * Verify destination bytes before a database transaction. Older outputs stay unrecorded.
     * A recompose may have changed current provenance; custody preserves the original evidence.
     * `$targetPath` is given when the move also renames the file, as publication does.
     *
     * @return array{run_id: int, key: string, output: array<string, mixed>, target_disk: string, target_path: string}|null
     */
    public function prepareRelocation(MediaProcessingLog $run, string $key, string $sourceDisk, string $targetDisk, string $path, ?string $targetPath = null): ?array
    {
        $targetPath ??= $path;
        $metadata = ($run->fresh() ?? $run)->processing_metadata?->toArray() ?? [];
        if (! array_key_exists($key, $metadata['media_outputs'] ?? [])) {
            return null;
        }
        $output = $metadata['media_outputs'][$key];
        if (! is_array($output)
            || (($output['path'] ?? null) !== $path && ! $this->recordedFileIsGone($output, [$sourceDisk, $targetDisk]))
            || ! in_array($output['disk'] ?? null, [$sourceDisk, $targetDisk], true)
            || ! is_int($output['size'] ?? null) || ! is_string($output['sha256'] ?? null)
            || ! is_array($output['provenance'] ?? null)) {
            throw new RecordedVideoOutputMismatch('recorded_video_custody_mismatch');
        }
        $identity = $this->fileIdentity($targetDisk, $targetPath);
        if ($identity['size'] !== $output['size']) {
            throw new RecordedVideoOutputMismatch('recorded_video_size_mismatch');
        }
        if (! hash_equals($output['sha256'], $identity['sha256'])) {
            throw new RecordedVideoOutputMismatch('recorded_video_hash_mismatch');
        }

        return ['run_id' => $run->id, 'key' => $key, 'output' => $output, 'target_disk' => $targetDisk, 'target_path' => $targetPath];
    }

    /**
     * Bind only the identity whose destination was verified; perform no storage I/O under lock.
     *
     * @param  array{run_id: int, key: string, output: array<string, mixed>, target_disk: string, target_path: string}|null  $relocation
     */
    public function commitRelocation(?array $relocation): void
    {
        if ($relocation === null) {
            return;
        }
        DB::transaction(function () use ($relocation): void {
            $locked = MediaProcessingLog::query()->whereKey($relocation['run_id'])->lockForUpdate()->firstOrFail();
            $metadata = $locked->processing_metadata?->toArray() ?? [];
            $current = $metadata['media_outputs'][$relocation['key']] ?? null;
            if (! is_array($current) || $this->canonicalKeys($current) !== $this->canonicalKeys($relocation['output'])) {
                throw new RecordedVideoOutputMismatch('recorded_video_custody_mismatch');
            }
            $metadata['media_outputs'][$relocation['key']] = [...$current, 'disk' => $relocation['target_disk'], 'path' => $relocation['target_path']];
            $locked->forceFill(['processing_metadata' => $metadata])->save();
        });
    }

    /**
     * The record a sermon's video is held under: `sermon` only for the run's own sermon. A talk is
     * keyed by its section; one whose section link was cleared by re-detection is keyed by the
     * section whose record still names its file, and has no record (null) when none does.
     */
    public function keyForSermonVideo(MediaProcessingLog $run, Sermon $sermon, string $path): ?string
    {
        if ($run->sermon_id !== null && $run->sermon_id === $sermon->id) {
            return 'sermon';
        }

        $section = $sermon->publishedServiceSection;
        if ($section !== null) {
            return 'section_'.$section->id;
        }

        foreach (array_keys(($run->fresh() ?? $run)->processing_metadata?->toArray()['media_outputs'] ?? []) as $key) {
            if (is_string($key) && str_starts_with($key, 'section_') && $this->names($run, $key, $path)) {
                return $key;
            }
        }

        return null;
    }

    /** Whether the run's record for this key describes the file at this path. */
    public function names(MediaProcessingLog $run, string $key, string $path): bool
    {
        $metadata = ($run->fresh() ?? $run)->processing_metadata?->toArray() ?? [];

        return ($metadata['media_outputs'][$key]['path'] ?? null) === $path;
    }

    /**
     * A moved talk's new cut is recorded beside its release, under `talk_replacement_`. Publishing it
     * makes that record the section's own; the release's file stays where it is, no longer recorded.
     */
    public function adoptTalkReplacement(MediaProcessingLog $run, int $sectionId): void
    {
        $run->writeProcessingMetadata(static function (array $metadata) use ($sectionId): array {
            $key = 'talk_replacement_'.$sectionId;
            if (isset($metadata['media_outputs'][$key])) {
                $metadata['media_outputs']['section_'.$sectionId] = $metadata['media_outputs'][$key];
                unset($metadata['media_outputs'][$key]);
            }

            return $metadata;
        });
    }

    /**
     * Where a recorded candidate may be read from when it is published: promotion can have moved a
     * held candidate to quarantine, and publication verifies the copy's bytes either way.
     */
    public function candidateDiskFor(MediaProcessingLog $run, string $key, string $sectionDisk): string
    {
        $metadata = ($run->fresh() ?? $run)->processing_metadata?->toArray() ?? [];
        $recorded = $metadata['media_outputs'][$key]['disk'] ?? null;
        $historic = [config('media-processing.storage.historic_staging_disk'), config('media-processing.storage.historic_quarantine_disk')];

        return is_string($recorded) && in_array($recorded, $historic, true) ? $recorded : $sectionDisk;
    }

    /**
     * Whether the file a record names is on none of these disks. Its identity is its bytes, so a
     * record whose file was moved without it (canary 991, 2026-12-05) may follow another path whose
     * bytes match, which the caller then verifies; a record whose file still exists may not.
     *
     * @param  array<mixed>  $output
     * @param  list<string>  $disks
     */
    private function recordedFileIsGone(array $output, array $disks): bool
    {
        $path = $output['path'] ?? null;
        if (! is_string($path) || $path === '') {
            return false;
        }

        foreach ($disks as $disk) {
            if (Storage::disk($disk)->exists($path)) {
                return false;
            }
        }

        return true;
    }

    /** @return array{size: int, sha256: string} */
    private function fileIdentity(string $disk, string $path): array
    {
        $filesystem = Storage::disk($disk);
        if (! $filesystem->exists($path)) {
            throw new RecordedVideoOutputMismatch('recorded_video_file_missing');
        }
        $stream = $filesystem->readStream($path);
        if (! is_resource($stream)) {
            throw new RecordedVideoOutputMismatch('recorded_video_file_unreadable');
        }
        try {
            $hash = hash_init('sha256');
            $size = hash_update_stream($hash, $stream);

            return ['size' => $size, 'sha256' => hash_final($hash)];
        } finally {
            fclose($stream);
        }
    }

    /**
     * Bind stable dispatch and selection facts; storage and promotion may consume replacement markers.
     *
     * @param  array<string, mixed>  $metadata
     * @return array<string, mixed>
     */
    private function metadataProvenance(string $processingId, array $metadata): array
    {
        $rounds = $metadata['corpus_rerun'] ?? [];
        $round = $rounds === [] ? [] : end($rounds);

        return $this->canonicalKeys([
            'processing_id' => $processingId,
            'round' => Arr::only($round, ['snapshot_file_sha256', 'code_revision', 'dispatched_at', 'extraction_dispatched_at']),
            'projection' => $metadata['service_structure_projection'] ?? null,
            'segments' => $metadata['trim']['segments'] ?? [],
            'media_processing' => MediaProcessingVersion::signature(),
        ]);
    }

    /**
     * Normalise JSON object keys without changing the order of selected spans.
     *
     * @param  array<array-key, mixed>  $values
     * @return array<array-key, mixed>
     */
    private function canonicalKeys(array $values): array
    {
        foreach ($values as $key => $value) {
            if (is_array($value)) {
                $values[$key] = $this->canonicalKeys($value);
            }
        }
        if (! array_is_list($values)) {
            ksort($values);
        }

        return $values;
    }
}
