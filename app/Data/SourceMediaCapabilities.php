<?php

declare(strict_types=1);

namespace App\Data;

use InvalidArgumentException;

/**
 * What one source file can actually supply, measured by probing it.
 *
 * An MP3's embedded cover art is reported by ffprobe as a video stream; it is
 * an attached picture, not moving picture, so it gives the source no video
 * capability. A probe that fails is an error for the caller, never a source
 * recorded as having no picture or no audio.
 */
final readonly class SourceMediaCapabilities
{
    public const int SCHEMA_VERSION = 1;

    public const string PICTURE_MOVING = 'moving_picture';

    public const string PICTURE_ATTACHED_ONLY = 'attached_picture_only';

    public const string PICTURE_ABSENT = 'absent';

    /**
     * @param  self::PICTURE_*  $picture
     */
    public function __construct(
        public bool $hasAudio,
        public ?int $audioStreamIndex,
        public ?string $audioCodec,
        public ?int $audioSampleRate,
        public ?int $audioChannels,
        public string $picture,
        public ?int $pictureStreamIndex,
        public ?string $pictureCodec,
        public ?float $durationSeconds,
    ) {
        if (! in_array($picture, [self::PICTURE_MOVING, self::PICTURE_ATTACHED_ONLY, self::PICTURE_ABSENT], true)) { // @phpstan-ignore function.alreadyNarrowedType (Guard callers outside static analysis.)
            throw new InvalidArgumentException("Unknown picture capability [{$picture}].");
        }
    }

    public function hasMovingPicture(): bool
    {
        return $this->picture === self::PICTURE_MOVING;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'schema_version' => self::SCHEMA_VERSION,
            'audio' => [
                'present' => $this->hasAudio,
                'stream_index' => $this->audioStreamIndex,
                'codec' => $this->audioCodec,
                'sample_rate' => $this->audioSampleRate,
                'channels' => $this->audioChannels,
            ],
            'picture' => [
                'disposition' => $this->picture,
                'stream_index' => $this->pictureStreamIndex,
                'codec' => $this->pictureCodec,
            ],
            'duration_seconds' => $this->durationSeconds,
        ];
    }

    public static function fromArray(mixed $value): ?self
    {
        if (! is_array($value) || ($value['schema_version'] ?? null) !== self::SCHEMA_VERSION) {
            return null;
        }

        $audio = is_array($value['audio'] ?? null) ? $value['audio'] : [];
        $picture = is_array($value['picture'] ?? null) ? $value['picture'] : [];
        $disposition = $picture['disposition'] ?? null;

        if (! in_array($disposition, [self::PICTURE_MOVING, self::PICTURE_ATTACHED_ONLY, self::PICTURE_ABSENT], true)) {
            return null;
        }

        return new self(
            hasAudio: ($audio['present'] ?? false) === true,
            audioStreamIndex: is_int($audio['stream_index'] ?? null) ? $audio['stream_index'] : null,
            audioCodec: is_string($audio['codec'] ?? null) ? $audio['codec'] : null,
            audioSampleRate: is_int($audio['sample_rate'] ?? null) ? $audio['sample_rate'] : null,
            audioChannels: is_int($audio['channels'] ?? null) ? $audio['channels'] : null,
            picture: $disposition,
            pictureStreamIndex: is_int($picture['stream_index'] ?? null) ? $picture['stream_index'] : null,
            pictureCodec: is_string($picture['codec'] ?? null) ? $picture['codec'] : null,
            durationSeconds: is_numeric($value['duration_seconds'] ?? null) ? (float) $value['duration_seconds'] : null,
        );
    }
}
