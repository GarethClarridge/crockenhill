<?php

declare(strict_types=1);

namespace App\Services\Media\Video;

use App\Exceptions\VideoProcessingException;

/**
 * One cut's outputs on the temp disk: the video, the public MP3 made from the same
 * treated sound when one was asked for, and the audio treatment report. An
 * audio-only cut has no video: its MP3 is the whole output, checked by its
 * decoded samples (`audioCheck`).
 */
final readonly class ExtractedMedia
{
    /**
     * @param  array<string, mixed>|null  $audio  null for an untreated cut
     * @param  array{passed: bool, expected_samples: int, observed_samples: int, sample_rate: int, tolerance_samples: int}|null  $audioCheck  the sample check of an audio-only cut
     */
    public function __construct(
        public ?string $videoPath,
        public ?string $audioPath = null,
        public ?array $audio = null,
        public ?array $audioCheck = null,
    ) {}

    /**
     * How long an audio-only cut's sound is, from its counted samples.
     *
     * @throws VideoProcessingException for a cut whose samples were not counted
     */
    public function audioOnlySeconds(): float
    {
        if ($this->audioCheck === null || $this->audioCheck['sample_rate'] <= 0) {
            throw new VideoProcessingException('This cut has no sample check to measure it by.');
        }

        return $this->audioCheck['observed_samples'] / $this->audioCheck['sample_rate'];
    }

    public function isAudioOnly(): bool
    {
        return $this->videoPath === null;
    }

    /**
     * The video of a cut that was asked for one.
     *
     * @throws VideoProcessingException for an audio-only cut
     */
    public function requireVideoPath(): string
    {
        return $this->videoPath ?? throw new VideoProcessingException('This cut is audio-only and has no video.');
    }

    /** Parts left as recorded because their loudness could not be measured or corrected. */
    public function untreatedParts(): int
    {
        return count(array_filter($this->audio['parts'] ?? [], static fn (array $part): bool => ($part['untreated_reason'] ?? null) !== null));
    }

    /**
     * Each loudness or peak target a treated part missed in the video or the MP3.
     *
     * @return list<string>
     */
    public function loudnessMisses(): array
    {
        return array_values(array_filter($this->audio['loudness_misses'] ?? [], 'is_string'));
    }

    /**
     * A4: video true peak is a reported target; integrated loudness and the public
     * MP3 ceiling still require review. Unknown report entries remain actionable.
     *
     * @return list<string>
     */
    public function loudnessReviewMisses(): array
    {
        return array_values(array_filter(
            $this->loudnessMisses(),
            static fn (string $miss): bool => preg_match('/^part \d+ video true peak /', $miss) !== 1,
        ));
    }

    /**
     * Each part whose speech stands less than `$marginDb` above the quietest stretch between its words.
     *
     * @return list<string>
     */
    public function speechNearNoise(float $marginDb): array
    {
        $parts = [];

        foreach ($this->audio['parts'] ?? [] as $index => $part) {
            $pause = is_array($part) ? ($part['pause_relative'] ?? null) : null;

            if (is_numeric($pause) && -(float) $pause < $marginDb) {
                $parts[] = sprintf('part %d speech %.1f dB above its pauses', $index + 1, -(float) $pause);
            }
        }

        return $parts;
    }
}
