<?php

declare(strict_types=1);

namespace App\Services\Media;

use App\Exceptions\VideoProcessingException;
use Symfony\Component\Process\Process;

/**
 * Checks an audio-only cut holds exactly the sound selected for it.
 *
 * A video cut's timing is checked against its picture; an audio-only cut has
 * none, so its decoded samples are counted and compared with the sum of the
 * spans it was cut from. The tolerance is one MP3 frame at each outer end plus
 * a sample per span for trim rounding: a dropped or doubled stretch of sound is
 * far outside it, and the old video duration is never a stand-in.
 */
class AudioOutputChecker
{
    public const int MP3_FRAME_SAMPLES = 1152;

    /**
     * @param  list<array{start_time: float, end_time: float}>  $spans
     * @return array{passed: bool, expected_samples: int, observed_samples: int, sample_rate: int, tolerance_samples: int}
     *
     * @throws VideoProcessingException when the file cannot be decoded or holds the wrong length of sound
     */
    public function check(string $output, array $spans, int $sampleRate): array
    {
        $expectedSeconds = array_sum(array_map(static fn (array $span): float => $span['end_time'] - $span['start_time'], $spans));
        $expected = (int) round($expectedSeconds * $sampleRate);
        $observed = $this->decodedSamples($output);
        $tolerance = 2 * self::MP3_FRAME_SAMPLES + count($spans);

        if (abs($observed - $expected) > $tolerance) {
            throw new VideoProcessingException(sprintf(
                'Audio check: the cut holds %d samples, %d expected from its spans within %d',
                $observed,
                $expected,
                $tolerance,
            ));
        }

        return [
            'passed' => true,
            'expected_samples' => $expected,
            'observed_samples' => $observed,
            'sample_rate' => $sampleRate,
            'tolerance_samples' => $tolerance,
        ];
    }

    /**
     * Every sample the file decodes to, per channel, read from FFmpeg's own count.
     */
    public function decodedSamples(string $path): int
    {
        $process = new Process([
            (string) config('media-processing.ffmpeg.ffmpeg_path', '/usr/bin/ffmpeg'),
            '-nostdin', '-v', 'info', '-i', $path,
            '-map', '0:a:0', '-af', 'astats=measure_perchannel=none', '-f', 'null', '-',
        ]);
        $process->setTimeout(1800);
        $process->run();

        if (! $process->isSuccessful() || preg_match('/Number of samples:\s*(\d+)/', $process->getErrorOutput(), $match) !== 1) {
            throw new VideoProcessingException("Audio check: [{$path}] could not be decoded: ".trim(substr($process->getErrorOutput(), -500)));
        }

        return (int) $match[1];
    }
}
