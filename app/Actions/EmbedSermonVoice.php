<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\Sermon;
use App\Models\ServiceSection;
use App\Models\SpeakerEmbedding;
use App\Services\Preacher\EcapaSpeakerIdentificationService;
use App\Support\MediaAssetPath;
use Illuminate\Support\Facades\Storage;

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
     * Whether a usable embedding already exists for this audio hash.
     */
    public function isCurrent(Sermon|ServiceSection $subject, string $hash): bool
    {
        $existing = SpeakerEmbedding::query()
            ->where($this->keyFor($subject))
            ->where('model_version', EcapaSpeakerIdentificationService::MODEL_VERSION)
            ->first();

        return $existing !== null && $existing->audio_sha256 === $hash && $existing->status !== SpeakerEmbedding::STATUS_FAILED;
    }

    /**
     * Run the encoder and store the row; returns its status.
     *
     * @param  array{disk: string, path: string}  $located
     */
    public function embed(Sermon|ServiceSection $subject, array $located, string $hash): string
    {
        $result = $this->encoder->extractEmbedding($located['path'], $located['disk']);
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
