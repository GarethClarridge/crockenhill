<?php

declare(strict_types=1);

namespace App\Services\Media\Audio;

use App\Models\MediaProcessingLog;
use App\Support\CanonicalJson;
use App\Support\ServiceArtifactDisk;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Writes the durable per-run service artifacts and records them on the log.
 *
 * Every artifact is appended to `processing_metadata['service_artifacts']` as a
 * {kind, disk, path, …} entry rather than to a kind-specific key. Two reasons:
 * the OpenAI transcription path chunks, so `raw` is genuinely a list and no
 * single key can hold it; and both the orphan audit and the delete action need
 * to enumerate what a run produced without knowing the key names in advance.
 */
final class ServiceArtifactStorage
{
    public const METADATA_KEY = 'service_artifacts';

    /**
     * Folder used when the run cannot supply a date.
     *
     * Shared with the historic readiness audit so the writer and the check that
     * rejects it cannot drift apart.
     */
    public const UNRESOLVED_DATE = 'unknown-date';

    /**
     * Synthetic processing IDs standing for one part of a run recorded in parts.
     *
     * A service recorded in parts is transcribed one part at a time, each under its own ID so the
     * transcriber's chunking and logging stay per part. Without this map the artifacts those calls
     * write would look for a row that does not exist: unrecorded, under the unresolved date, and
     * lost to the run. Scoped, they land beside the parent run's artifacts, recorded on its row
     * under a part-prefixed kind (`part-1-raw`, `part-2-audio`) so no reader of the run's own
     * `audio` or `raw` can take one part for the whole service.
     *
     * @var array<string, array{parent: string, ordinal: int, axis_offset_seconds: float}>
     */
    private static array $partScopes = [];

    /**
     * Record artifacts written under `$partProcessingId` on the parent run until {@see self::endPartScope()}.
     */
    public static function beginPartScope(string $partProcessingId, string $parentProcessingId, int $ordinal, float $axisOffsetSeconds): void
    {
        self::$partScopes[$partProcessingId] = [
            'parent' => $parentProcessingId,
            'ordinal' => $ordinal,
            'axis_offset_seconds' => $axisOffsetSeconds,
        ];
    }

    public static function endPartScope(string $partProcessingId): void
    {
        unset(self::$partScopes[$partProcessingId]);
    }

    /**
     * The kind an artifact written under this ID is recorded as.
     */
    private function scopedKind(string $processingId, string $kind): string
    {
        $scope = self::$partScopes[$processingId] ?? null;

        return $scope === null ? $kind : 'part-'.$scope['ordinal'].'-'.$kind;
    }

    /**
     * The run whose row records an artifact written under this ID.
     */
    private function owningProcessingId(string $processingId): string
    {
        return self::$partScopes[$processingId]['parent'] ?? $processingId;
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    private function scopedContext(string $processingId, array $context): array
    {
        $scope = self::$partScopes[$processingId] ?? null;

        if ($scope === null) {
            return $context;
        }

        return [
            ...$context,
            'part_ordinal' => $scope['ordinal'],
            'axis_offset_seconds' => $scope['axis_offset_seconds'],
        ];
    }

    /**
     * Repairs use hash-derived kinds and a locked run transaction. Reuse an orphan
     * left by an interrupted transaction, but never replace conflicting evidence.
     *
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $context
     */
    public function putJsonOnce(string $processingId, string $kind, array $payload, array $context = []): string
    {
        $path = $this->pathForKind($processingId, $kind, $context);
        $disk = Storage::disk($this->artifactDisk());
        $bytes = CanonicalJson::encode($payload);
        if ($disk->exists($path)) {
            if ($disk->get($path) !== $bytes) {
                throw new RuntimeException('Conflicting immutable artifact: '.$path);
            }
        } elseif (! $disk->put($path, $bytes, ServiceArtifactDisk::WRITE_OPTIONS)) {
            throw new RuntimeException('Could not write immutable artifact: '.$path);
        }
        if ($disk->get($path) !== $bytes) {
            throw new RuntimeException('Immutable artifact failed read-back verification: '.$path);
        }
        $this->record($processingId, $kind, $this->artifactDisk(), $path, $context);

        return $path;
    }

    /**
     * The kind to write a new artifact under so that no file already on the disk is replaced.
     *
     * {@see self::putJson()} replaces in place, which is right for a retry and wrong for text
     * that must stay as the way back: a re-transcription that took the path of an older
     * `normalized` file would destroy it. When the plain kind's path is free it is returned
     * unchanged; otherwise the kind is suffixed with the time, then with a counter.
     */
    public function unusedKind(string $processingId, string $kind): string
    {
        $disk = Storage::disk($this->artifactDisk());

        if (! $disk->exists($this->pathForKind($processingId, $kind, []))) {
            return $kind;
        }

        $stamped = $kind.'-'.now()->utc()->format('Ymd-His');

        for ($counter = 1; $counter < 1000; $counter++) {
            $candidate = $counter === 1 ? $stamped : $stamped.'-'.$counter;

            if (! $disk->exists($this->pathForKind($processingId, $candidate, []))) {
                return $candidate;
            }
        }

        throw new RuntimeException('No unused artifact path for kind '.$kind);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $context  Provenance recorded alongside the artifact
     */
    public function putJson(string $processingId, string $kind, array $payload, array $context = []): string
    {
        $path = $this->pathForKind($processingId, $kind, $context);

        Storage::disk($this->artifactDisk())->put(
            $path,
            json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            ServiceArtifactDisk::WRITE_OPTIONS,
        );

        $this->record($processingId, $kind, $this->artifactDisk(), $path, $context);

        return $path;
    }

    /**
     * Where this artifact goes, preserving a payload produced by a different model.
     *
     * Re-running transcription with a better model is a normal thing to do, and
     * WP-A2 requires that it not silently destroy what the previous model
     * returned — so a differing `model` earns a suffixed key rather than
     * overwriting. Re-running the *same* model rewrites in place, because that is
     * a retry and two copies of the same thing is just noise.
     *
     * @param  array<string, mixed>  $context
     */
    private function pathForKind(string $processingId, string $kind, array $context): string
    {
        $base = $this->basePath($processingId).'.'.$this->slug($kind);
        $path = $base.'.json';
        $model = $context['model'] ?? null;

        if (! is_string($model)) {
            return $path;
        }

        $log = MediaProcessingLog::query()->where('processing_id', $this->owningProcessingId($processingId))->first();
        $recordedKind = $this->scopedKind($processingId, $kind);
        $conflicting = false;

        foreach ($this->recordedEntries($log) as $entry) {
            if (($entry['kind'] ?? null) !== $recordedKind) {
                continue;
            }

            $recordedModel = $entry['model'] ?? null;

            if (is_string($recordedModel) && $recordedModel !== $model) {
                $conflicting = true;
            }
        }

        if (! $conflicting) {
            return $path;
        }

        return $base.'.'.$this->slug($model).'.json';
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function recordedEntries(?MediaProcessingLog $log): array
    {
        $entries = $log?->processing_metadata?->toArray()[self::METADATA_KEY] ?? null;

        if (! is_array($entries)) {
            return [];
        }

        return array_values(array_filter($entries, 'is_array'));
    }

    /**
     * @param  array<string, mixed>  $context
     */
    public function archiveAudio(string $processingId, string $sourcePath, array $context = []): string
    {
        $path = self::isPartScoped($processingId)
            ? str_replace('service-transcripts/', ServiceArtifactDisk::AUDIO_PREFIX, $this->basePath($processingId)).'.mp3'
            : $this->audioLocation($processingId)['path'];
        $stream = fopen($sourcePath, 'rb');

        if (! is_resource($stream)) {
            throw new RuntimeException("Unable to open compressed service audio: {$sourcePath}");
        }

        try {
            if (Storage::disk($this->artifactDisk())->put($path, $stream, ServiceArtifactDisk::WRITE_OPTIONS) === false) {
                throw new RuntimeException("Unable to archive compressed service audio: {$path}");
            }
        } finally {
            fclose($stream);
        }

        $this->record($processingId, 'audio', $this->artifactDisk(), $path, $context);

        return $path;
    }

    /**
     * A derived file (not JSON) kept with the run's artifacts under its own kind, such as a song
     * end's separated instrument track.
     *
     * @param  array<string, mixed>  $context
     */
    public function putFile(string $processingId, string $kind, string $sourcePath, string $extension, array $context = []): string
    {
        $path = $this->basePath($processingId).'.'.$this->slug($kind).'.'.$extension;
        $stream = fopen($sourcePath, 'rb');

        if (! is_resource($stream)) {
            throw new RuntimeException("Unable to open the artifact to keep: {$sourcePath}");
        }

        try {
            if (Storage::disk($this->artifactDisk())->put($path, $stream, ServiceArtifactDisk::WRITE_OPTIONS) === false) {
                throw new RuntimeException("Unable to keep the artifact: {$path}");
            }
        } finally {
            fclose($stream);
        }

        $this->record($processingId, $kind, $this->artifactDisk(), $path, $context);

        return $path;
    }

    /**
     * Where {@see self::archiveAudio()} writes a run's service audio. The corpus backfill uses it
     * to find audio a run archived but lost the record of, so the two can never disagree.
     *
     * @return array{disk: string, path: string}
     */
    public function audioLocation(string $processingId): array
    {
        return [
            'disk' => $this->artifactDisk(),
            'path' => str_replace('service-transcripts/', 'service-audio/', $this->basePath($processingId)).'.mp3',
        ];
    }

    public function archiveRms(string $processingId, string $temporaryPath): string
    {
        $tempDisk = (string) config('media-processing.storage.temp_disk', 'local');
        $path = $this->basePath($processingId).'.rms.json';
        $stream = Storage::disk($tempDisk)->readStream($temporaryPath);

        if (! is_resource($stream)) {
            throw new RuntimeException("Unable to read generated RMS log: {$temporaryPath}");
        }

        try {
            Storage::disk($this->artifactDisk())->put($path, $stream, ServiceArtifactDisk::WRITE_OPTIONS);
        } finally {
            fclose($stream);
        }

        $this->record($processingId, 'rms', $this->artifactDisk(), $path);

        return $path;
    }

    /**
     * Every artifact a run has recorded, in the order they were written.
     *
     * @return list<array{kind: string, disk: string, path: string}>
     */
    public static function recordedFor(MediaProcessingLog $log): array
    {
        $entries = $log->processing_metadata?->toArray()[self::METADATA_KEY] ?? null;

        if (! is_array($entries)) {
            return [];
        }

        $artifacts = [];

        foreach ($entries as $entry) {
            if (! is_array($entry)) {
                continue;
            }

            $kind = $entry['kind'] ?? null;
            $disk = $entry['disk'] ?? null;
            $path = $entry['path'] ?? null;

            if (is_string($kind) && is_string($disk) && is_string($path) && $path !== '') {
                $artifacts[] = ['kind' => $kind, 'disk' => $disk, 'path' => $path];
            }
        }

        return $artifacts;
    }

    private static function isPartScoped(string $processingId): bool
    {
        return isset(self::$partScopes[$processingId]);
    }

    private function basePath(string $processingId): string
    {
        $owner = $this->owningProcessingId($processingId);
        $log = MediaProcessingLog::query()->where('processing_id', $owner)->first();
        $date = $log?->extracted_date?->format('Y-m-d') ?? self::UNRESOLVED_DATE;
        $service = $log?->extracted_service->value ?? 'other';
        $part = self::isPartScoped($processingId) ? '.part-'.self::$partScopes[$processingId]['ordinal'] : '';

        return "service-transcripts/{$date}/{$service}-{$owner}{$part}";
    }

    private function slug(string $kind): string
    {
        $slug = preg_replace('/[^a-zA-Z0-9_-]+/', '-', $kind);

        return is_string($slug) && $slug !== '' ? $slug : 'artifact';
    }

    private function artifactDisk(): string
    {
        return ServiceArtifactDisk::name();
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function record(string $processingId, string $kind, string $disk, string $path, array $context = []): void
    {
        $context = $this->scopedContext($processingId, $context);
        $kind = $this->scopedKind($processingId, $kind);
        $log = MediaProcessingLog::query()->where('processing_id', $this->owningProcessingId($processingId))->first();

        if ($log === null) {
            return;
        }

        $entry = [
            'kind' => $kind,
            'disk' => $disk,
            'path' => $path,
            'recorded_at' => now()->toIso8601String(),
            ...$context,
        ];

        $log->writeProcessingMetadata(static function (array $metadata) use ($entry, $path): array {
            $artifacts = is_array($metadata[self::METADATA_KEY] ?? null) ? $metadata[self::METADATA_KEY] : [];

            // Re-running a phase rewrites its artifact in place rather than accumulating
            // a second entry pointing at the same key.
            $artifacts = array_values(array_filter(
                $artifacts,
                static fn (mixed $existing): bool => ! is_array($existing) || ($existing['path'] ?? null) !== $path,
            ));

            return [...$metadata, self::METADATA_KEY => [...$artifacts, $entry]];
        });
    }
}
