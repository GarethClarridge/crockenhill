<?php

declare(strict_types=1);

namespace App\Services\Media;

use App\Data\SourceMediaCapabilities;
use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * Probes a source file for the audio and picture it can supply.
 *
 * Shared by every intake, weekly and historic alike, so the decision whether a
 * run is cut as audio or video rests on what the file holds rather than on how
 * it was submitted.
 */
class SourceMediaCapabilityProbe
{
    /**
     * @throws RuntimeException when the file cannot be probed
     */
    public function probe(string $absolutePath): SourceMediaCapabilities
    {
        if (! is_file($absolutePath) || ! is_readable($absolutePath)) {
            throw new RuntimeException("Source [{$absolutePath}] is not a readable file.");
        }

        $process = new Process([
            (string) config('media-processing.ffmpeg.ffprobe_path', '/usr/bin/ffprobe'),
            '-v', 'error',
            '-print_format', 'json',
            '-show_streams',
            '-show_format',
            $absolutePath,
        ]);
        $process->setTimeout(120);
        $process->run();

        /** @var mixed $data */
        $data = json_decode($process->getOutput(), true);

        if (! $process->isSuccessful() || ! is_array($data) || ! is_array($data['streams'] ?? null)) {
            throw new RuntimeException(sprintf(
                'Source [%s] could not be probed: %s',
                $absolutePath,
                trim($process->getErrorOutput()) ?: 'no stream list',
            ));
        }

        $audio = null;
        $movingPicture = null;
        $attachedPicture = null;

        foreach ($data['streams'] as $stream) {
            if (! is_array($stream)) {
                continue;
            }

            $type = $stream['codec_type'] ?? null;

            if ($type === 'audio' && $audio === null) {
                $audio = $stream;
            }

            if ($type === 'video') {
                $attached = (int) data_get($stream, 'disposition.attached_pic', 0) === 1;

                if ($attached) {
                    $attachedPicture ??= $stream;
                } else {
                    $movingPicture ??= $stream;
                }
            }
        }

        $picture = $movingPicture ?? $attachedPicture;
        $duration = data_get($data, 'format.duration');

        return new SourceMediaCapabilities(
            hasAudio: $audio !== null,
            audioStreamIndex: self::intOrNull($audio['index'] ?? null),
            audioCodec: self::stringOrNull($audio['codec_name'] ?? null),
            audioSampleRate: self::intOrNull($audio['sample_rate'] ?? null),
            audioChannels: self::intOrNull($audio['channels'] ?? null),
            picture: match (true) {
                $movingPicture !== null => SourceMediaCapabilities::PICTURE_MOVING,
                $attachedPicture !== null => SourceMediaCapabilities::PICTURE_ATTACHED_ONLY,
                default => SourceMediaCapabilities::PICTURE_ABSENT,
            },
            pictureStreamIndex: self::intOrNull($picture['index'] ?? null),
            pictureCodec: self::stringOrNull($picture['codec_name'] ?? null),
            durationSeconds: is_numeric($duration) ? (float) $duration : null,
        );
    }

    private static function intOrNull(mixed $value): ?int
    {
        return is_numeric($value) ? (int) $value : null;
    }

    private static function stringOrNull(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }
}
