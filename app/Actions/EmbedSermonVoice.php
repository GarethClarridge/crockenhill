<?php

declare(strict_types=1);

namespace App\Actions;

use App\Data\SpeakerEmbeddingResult;
use App\Models\Sermon;
use App\Models\ServiceSection;
use App\Models\SpeakerEmbedding;
use App\Services\Media\Audio\ServiceArtifactStorage;
use App\Services\Preacher\EcapaSpeakerIdentificationService;
use App\Support\MediaAssetPath;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Embeds one sermon's own audio with ECAPA and stores the row (video plan §4.1f W12 step 4).
 *
 * Shared by `speakers:embed` and the weekly `IdentifySpeaker` job so both read the same audio, hash
 * it the same way and keep an embedding only while its audio hash still matches.
 */
class EmbedSermonVoice
{
    public function __construct(private readonly EcapaSpeakerIdentificationService $encoder) {}

    /**
     * Where the sermon's audio is: its own asset disk, then the default sermon disk, then any extra disk.
     *
     * @return array{disk: string, path: string}|null
     */
    public function locate(Sermon $sermon, ?string $extraDisk = null): ?array
    {
        $path = (string) $sermon->audio_file_path;

        if ($path === '') {
            return null;
        }

        $disks = array_values(array_unique(array_filter([$sermon->asset_disk, MediaAssetPath::disk(), $extraDisk])));

        foreach ($disks as $disk) {
            if (Storage::disk($disk)->exists($path)) {
                return ['disk' => $disk, 'path' => $path];
            }
        }

        return null;
    }

    /**
     * What an embedding is bound to. A whole file is hashed; a window of a run's audio is bound to that
     * audio's size and modification time and to the window itself, since the cut is made fresh each time.
     *
     * @param  array{disk: string, path: string, from?: float, to?: float}  $located
     */
    public function hashLocated(array $located): string
    {
        if (isset($located['from'], $located['to'])) {
            $storage = Storage::disk($located['disk']);

            return hash('sha256', implode('|', ['window', $located['disk'], $located['path'], $storage->size($located['path']), $storage->lastModified($located['path']), $located['from'], $located['to']]));
        }

        return $this->hash($located['disk'], $located['path']);
    }

    public function hash(string $disk, string $path): string
    {
        $stream = Storage::disk($disk)->readStream($path);
        $context = hash_init('sha256');

        if (is_resource($stream)) {
            hash_update_stream($context, $stream);
            fclose($stream);
        }

        return hash_final($context);
    }

    /**
     * Where a talk section's own audio is: its asset disk, then the default sermon disk.
     *
     * @return array{disk: string, path: string}|null
     */
    public function locateSection(ServiceSection $section): ?array
    {
        $path = trim((string) $section->extracted_audio_path);

        if ($path === '') {
            return null;
        }

        foreach (array_values(array_unique(array_filter([$section->asset_disk, MediaAssetPath::disk()]))) as $disk) {
            if (Storage::disk($disk)->exists($path)) {
                return ['disk' => $disk, 'path' => $path];
            }
        }

        return null;
    }

    /**
     * A talk's time window inside its run's whole-service audio, for a section whose own cut file is
     * gone or was never made. The whole-service audio is a durable artifact; the cut is not.
     *
     * @return array{disk: string, path: string, from: float, to: float}|null
     */
    public function locateInRunAudio(ServiceSection $section): ?array
    {
        if ((float) $section->end_time <= (float) $section->start_time) {
            return null;
        }

        $audio = collect(ServiceArtifactStorage::recordedFor($section->processingLog))->firstWhere('kind', 'audio');

        if (! is_array($audio) || ! Storage::disk($audio['disk'])->exists($audio['path'])) {
            return null;
        }

        return ['disk' => $audio['disk'], 'path' => $audio['path'], 'from' => (float) $section->start_time, 'to' => (float) $section->end_time];
    }

    /**
     * Cut a located window to a temporary 16 kHz mono file on the local disk and return its path there.
     * The caller deletes it.
     *
     * @param  array{disk: string, path: string, from: float, to: float}  $located
     */
    public function cutWindow(array $located): string
    {
        $local = Storage::disk('local');
        $source = null;

        if (config("filesystems.disks.{$located['disk']}.driver") === 'local') {
            $absolute = Storage::disk($located['disk'])->path($located['path']);
        } else {
            $source = 'temp/speaker-identification/'.Str::uuid().'.src';
            $local->makeDirectory(dirname($source));
            $stream = Storage::disk($located['disk'])->readStream($located['path']);

            if (! is_resource($stream) || $local->writeStream($source, $stream) === false) {
                throw new \RuntimeException('Unable to read the run audio.');
            }

            fclose($stream);
            $absolute = $local->path($source);
        }

        $window = 'temp/speaker-identification/'.Str::uuid().'.wav';
        $local->makeDirectory(dirname($window));

        try {
            $result = Process::timeout(300)->run([
                'ffmpeg', '-y', '-loglevel', 'error',
                '-ss', (string) $located['from'], '-t', (string) ($located['to'] - $located['from']),
                '-i', $absolute, '-vn', '-ac', '1', '-ar', '16000', $local->path($window),
            ]);

            if ($result->failed() || ! $local->exists($window)) {
                throw new \RuntimeException('ffmpeg could not cut the window: '.mb_substr(trim($result->errorOutput()), 0, 200));
            }
        } finally {
            if ($source !== null) {
                $local->delete($source);
            }
        }

        return $window;
    }

    /**
     * Whether a usable embedding already exists for this audio hash.
     */
    public function isCurrent(Sermon|ServiceSection $subject, string $hash): bool
    {
        $existing = SpeakerEmbedding::query()
            ->where($this->keyFor($subject))
            ->where('model_version', EcapaSpeakerIdentificationService::MODEL_VERSION)
            ->first();

        // A voice stored before its audible share was measured is made again: naming refuses it.
        return $existing !== null && $existing->audio_sha256 === $hash && $existing->status !== SpeakerEmbedding::STATUS_FAILED
            && ($existing->status !== SpeakerEmbedding::STATUS_EMBEDDED || $existing->audible_share !== null);
    }

    /**
     * Run the encoder and store the row; returns its status.
     *
     * @param  array{disk: string, path: string, from?: float, to?: float}  $located
     */
    public function embed(Sermon|ServiceSection $subject, array $located, string $hash): string
    {
        $window = null;

        try {
            if (isset($located['from'], $located['to'])) {
                try {
                    $window = $this->cutWindow($located);
                } catch (\RuntimeException $exception) {
                    // A cut that cannot be made is a fact about this audio and is recorded as a failed embedding.
                    // An encoder exception is not caught: the weekly job tells transient failures from permanent ones.
                    $result = SpeakerEmbeddingResult::failed($exception->getMessage());
                }
            }

            $result ??= $window !== null
                ? $this->encoder->extractEmbedding($window, 'local')
                : $this->encoder->extractEmbedding($located['path'], $located['disk']);
        } finally {
            if ($window !== null) {
                Storage::disk('local')->delete($window);
            }
        }

        $status = match (true) {
            $result->success => SpeakerEmbedding::STATUS_EMBEDDED,
            $result->insufficientAudio => SpeakerEmbedding::STATUS_INSUFFICIENT_AUDIO,
            default => SpeakerEmbedding::STATUS_FAILED,
        };

        SpeakerEmbedding::query()->updateOrCreate(
            $this->keyFor($subject) + ['model_version' => EcapaSpeakerIdentificationService::MODEL_VERSION],
            [
                'provider' => EcapaSpeakerIdentificationService::PROVIDER,
                'audio_sha256' => $hash,
                'status' => $status,
                'embedding' => $result->success ? $result->embedding : null,
                'window_count' => $result->windowCount,
                'duration_used' => $result->success ? $result->durationUsed : null,
                'audible_share' => $result->success ? $result->audibleShare : null,
                'error' => $result->success ? null : mb_substr((string) $result->errorMessage, 0, 255),
            ],
        );

        return $status;
    }

    /**
     * The column that ties a row to its recording: a sermon, or a talk's section.
     *
     * @return array<string, int>
     */
    private function keyFor(Sermon|ServiceSection $subject): array
    {
        return $subject instanceof Sermon ? ['sermon_id' => $subject->id] : ['service_section_id' => $subject->id];
    }
}
