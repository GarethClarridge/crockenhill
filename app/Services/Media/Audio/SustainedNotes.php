<?php

declare(strict_types=1);

namespace App\Services\Media\Audio;

use App\Jobs\ClassifyServiceAudio;
use App\Models\MediaProcessingLog;
use App\Services\ChurchService\PrepareOutputEdgeEvidence;
use App\Services\ChurchService\SongMusicEdges;
use App\Services\Processing\StorageAdapterHelper;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

/**
 * Measures and banks a service's {@see SustainedNotesTrack}, once for the whole recording.
 *
 * {@see PrepareOutputEdgeEvidence} banks it before any song is planned and {@see SongMusicEdges}
 * reads it. A reader never measures: a run without one keeps the cuts it had.
 */
class SustainedNotes
{
    public const string ARTIFACT_KIND = 'sustained-notes';

    public const string RULE = 'sustained-notes-v1';

    /** A 100-minute service took under 30 s on the Mac (23 December). */
    private const int TIMEOUT_SECONDS = 900;

    public function __construct(
        private ServiceArtifactStorage $artifacts,
        private StorageAdapterHelper $storage,
    ) {}

    /** The run's banked track, or null when it has none measured by this rule from its current audio. */
    public function read(MediaProcessingLog $log): ?SustainedNotesTrack
    {
        $audio = ClassifyServiceAudio::recordedAudio($log);
        $entry = array_find(array_reverse(ServiceArtifactStorage::recordedFor($log)), static fn (array $entry): bool => $entry['kind'] === self::ARTIFACT_KIND);

        if ($entry === null || $audio === null) {
            return null;
        }

        try {
            $payload = json_decode((string) Storage::disk($entry['disk'])->get($entry['path']), true);
        } catch (Throwable) {
            return null;
        }

        return is_array($payload) && ($payload['rule'] ?? null) === self::RULE && ($payload['audio'] ?? null) === $audio['path']
            ? SustainedNotesTrack::fromArray($payload)
            : null;
    }

    /** @return array{measured: bool, compute_seconds: float} */
    public function prepare(MediaProcessingLog $log): array
    {
        if ($this->read($log) !== null) {
            return ['measured' => false, 'compute_seconds' => 0.0];
        }

        $audio = ClassifyServiceAudio::recordedAudio($log);

        if ($audio === null) {
            throw new RuntimeException('sustained_notes_source_missing: no archived service audio');
        }

        $started = microtime(true);
        $local = $this->storage->downloadToTemp($audio['path'], $audio['disk'], 'local', 'temp/sustained-notes');

        try {
            $result = Process::timeout(self::TIMEOUT_SECONDS)->run(['python3', base_path('scripts/measure_sustained_notes.py'), $local]);
        } finally {
            if ($this->storage->isS3CompatibleDisk(Storage::disk($audio['disk']))) {
                $this->storage->cleanupTempFile($local);
            }
        }

        if (! $result->successful()) {
            throw new RuntimeException('Held notes could not be measured: '.trim($result->errorOutput()));
        }

        $payload = json_decode($result->output(), true);

        if (! is_array($payload) || SustainedNotesTrack::fromArray($payload) === null) {
            throw new RuntimeException('Measuring held notes returned no track.');
        }

        $this->artifacts->putJson($log->processing_id, self::ARTIFACT_KIND, [
            'rule' => self::RULE, 'audio' => $audio['path'], ...$payload, 'recorded_at' => now()->toIso8601String(),
        ]);

        return ['measured' => true, 'compute_seconds' => microtime(true) - $started];
    }
}
