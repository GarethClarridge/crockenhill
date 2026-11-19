<?php

declare(strict_types=1);

namespace App\Services\Media\Audio;

use App\Exceptions\VideoProcessingException;
use Symfony\Component\Process\Process;

/**
 * How strongly mains hum stands out in one part of a recording, harmonic by
 * harmonic, so the speech treatment can notch exactly the harmonics that are
 * there (audio-only plan §12.3 step 1).
 *
 * The part's sound is decoded mono at a low rate and averaged over evenly
 * spaced long segments (Welch). Each harmonic of 50 Hz up to 200 Hz is found
 * as the strongest bin within a search width relative to its frequency, so a
 * tape played off speed is still found, and is scored in dB against the
 * median of the bins either side of it. Long segments keep the measure on the
 * scale the threshold was fitted on (one transform over a 45 s clip): a tone
 * gains on broadband noise as the transform lengthens.
 */
class MainsHumScan
{
    public const float MAINS_HZ = 50.0;

    public const int HARMONICS = 4;

    private const int SAMPLE_RATE = 2000;

    /** 2^16 samples at 2 kHz: 32.8 s per segment, 0.03 Hz per bin. */
    private const int SEGMENT_SAMPLES = 65536;

    private const int MAX_SEGMENTS = 8;

    /** Search either side of a harmonic, as a share of its frequency (±1 Hz at 50 Hz). */
    private const float SEARCH_FRACTION = 0.02;

    /** The neighbours begin this far beyond the search width and run this far (4–12 Hz at 50 Hz). */
    private const float SIDE_GAP_HZ = 3.0;

    private const float SIDE_SPAN_HZ = 8.0;

    /**
     * @return array{harmonics: list<array{nominal_hz: float, found_hz: float, prominence_db: float}>, segments: int, seconds: float}
     *
     * @throws VideoProcessingException when the part cannot be decoded
     */
    public function scan(string $input, float $start, float $duration): array
    {
        $decoded = $this->decode($input, $start, $duration);

        try {
            $count = intdiv((int) filesize($decoded), 2);
            $segments = $this->segmentStarts($count);
            $power = array_fill(0, intdiv(self::SEGMENT_SAMPLES, 2) + 1, 0.0);
            $handle = fopen($decoded, 'rb');

            if ($handle === false) {
                throw new VideoProcessingException('Could not read the decoded part to measure its hum.');
            }

            try {
                foreach ($segments as $offset) {
                    $spectrum = $this->powerSpectrum($this->windowed($this->segment($handle, $offset)));

                    foreach ($spectrum as $bin => $value) {
                        $power[$bin] += $value;
                    }
                }
            } finally {
                fclose($handle);
            }
        } finally {
            @unlink($decoded);
        }

        $binHz = self::SAMPLE_RATE / self::SEGMENT_SAMPLES;
        $harmonics = [];

        for ($harmonic = 1; $harmonic <= self::HARMONICS; $harmonic++) {
            $nominal = self::MAINS_HZ * $harmonic;
            $search = max(1.0, self::SEARCH_FRACTION * $nominal);
            [$peakBin, $peak] = $this->strongest($power, $nominal - $search, $nominal + $search, $binHz);
            $sides = [
                ...array_slice($power, (int) ceil(($nominal - $search - self::SIDE_GAP_HZ - self::SIDE_SPAN_HZ) / $binHz), (int) round(self::SIDE_SPAN_HZ / $binHz)),
                ...array_slice($power, (int) floor(($nominal + $search + self::SIDE_GAP_HZ) / $binHz), (int) round(self::SIDE_SPAN_HZ / $binHz)),
            ];
            $side = $this->median($sides);

            $harmonics[] = [
                'nominal_hz' => $nominal,
                'found_hz' => round($peakBin * $binHz, 2),
                'prominence_db' => round($side > 0.0 && $peak > 0.0 ? 10 * log10($peak / $side) : 0.0, 1),
            ];
        }

        return [
            'harmonics' => $harmonics,
            'segments' => count($segments),
            'seconds' => round($count / self::SAMPLE_RATE, 2),
        ];
    }

    /**
     * One narrow notch at each harmonic found at or above the threshold, centred where it was found.
     *
     * @param  array{harmonics: list<array{nominal_hz: float, found_hz: float, prominence_db: float}>}  $scan
     * @return list<string>
     */
    public static function notchFilters(array $scan, float $thresholdDb): array
    {
        $filters = [];

        foreach ($scan['harmonics'] as $harmonic) {
            if ($harmonic['prominence_db'] >= $thresholdDb) {
                $filters[] = sprintf('bandreject=f=%.2F:width_type=q:w=30', $harmonic['found_hz']);
            }
        }

        return $filters;
    }

    /**
     * Decode the part to a temporary raw file rather than into memory.
     *
     * Only the sampled segments are ever read back: the whole decode as a PHP float array cost
     * about 400 MiB for a 45-minute part and exhausted the 512 MiB worker limit at 70 minutes
     * (implementation review finding 7, 2026-11-19).
     *
     * @return string the path of the decoded mono s16le samples
     */
    private function decode(string $input, float $start, float $duration): string
    {
        $output = tempnam(sys_get_temp_dir(), 'hum-scan-');

        if ($output === false) {
            throw new VideoProcessingException('Could not create a file to decode the part into.');
        }

        $process = new Process([
            (string) config('media-processing.ffmpeg.ffmpeg_path', '/usr/bin/ffmpeg'),
            '-v', 'error', '-nostdin', '-y',
            '-ss', sprintf('%.3F', $start), '-t', sprintf('%.3F', $duration), '-i', $input,
            '-map', '0:a:0', '-ac', '1', '-ar', (string) self::SAMPLE_RATE,
            '-f', 's16le', '-c:a', 'pcm_s16le', $output,
        ]);
        $process->setTimeout(1800);
        $process->run();

        if (! $process->isSuccessful()) {
            @unlink($output);

            throw new VideoProcessingException('Could not decode the part to measure its hum: '.trim($process->getErrorOutput()));
        }

        return $output;
    }

    /**
     * One segment's samples from the decoded file, as many as remain when the part is shorter.
     *
     * @param  resource  $handle
     * @return list<float>
     */
    private function segment($handle, int $offset): array
    {
        if (fseek($handle, $offset * 2) !== 0) {
            return [];
        }

        $bytes = fread($handle, self::SEGMENT_SAMPLES * 2);
        $values = is_string($bytes) && $bytes !== '' ? unpack('s*', $bytes) : false;

        return $values === false ? [] : array_map(static fn (int $value): float => $value / 32768, array_values($values));
    }

    /**
     * Evenly spaced segment starts across the part; a part shorter than one segment is one zero-padded segment.
     *
     * @return list<int>
     */
    private function segmentStarts(int $count): array
    {
        if ($count <= self::SEGMENT_SAMPLES) {
            return [0];
        }

        $segments = min(self::MAX_SEGMENTS, intdiv($count, self::SEGMENT_SAMPLES));
        $room = $count - self::SEGMENT_SAMPLES;

        return array_map(
            static fn (int $index): int => $segments === 1 ? 0 : intdiv($room * $index, $segments - 1),
            range(0, $segments - 1),
        );
    }

    /**
     * @param  list<float>  $samples  one segment, zero-padded when short
     * @return list<float>
     */
    private function windowed(array $samples): array
    {
        $n = self::SEGMENT_SAMPLES;
        $segment = [];

        for ($i = 0; $i < $n; $i++) {
            $segment[] = ($samples[$i] ?? 0.0) * (0.5 - 0.5 * cos(2 * M_PI * $i / ($n - 1)));
        }

        return $segment;
    }

    /**
     * |X(k)|² for k = 0 … n/2, by an iterative radix-2 transform.
     *
     * @param  list<float>  $real
     * @return list<float>
     */
    private function powerSpectrum(array $real): array
    {
        $n = count($real);
        $imag = array_fill(0, $n, 0.0);

        for ($i = 1, $j = 0; $i < $n; $i++) {
            $bit = $n >> 1;

            for (; ($j & $bit) !== 0; $bit >>= 1) {
                $j ^= $bit;
            }

            $j ^= $bit;

            if ($i < $j) {
                [$real[$i], $real[$j]] = [$real[$j], $real[$i]];
            }
        }

        for ($length = 2; $length <= $n; $length <<= 1) {
            $angle = -2 * M_PI / $length;
            $half = $length >> 1;
            $stepReal = cos($angle);
            $stepImag = sin($angle);

            for ($blockStart = 0; $blockStart < $n; $blockStart += $length) {
                $wReal = 1.0;
                $wImag = 0.0;

                for ($k = 0; $k < $half; $k++) {
                    $a = $blockStart + $k;
                    $b = $a + $half;
                    $tReal = $real[$b] * $wReal - $imag[$b] * $wImag;
                    $tImag = $real[$b] * $wImag + $imag[$b] * $wReal;
                    $real[$b] = $real[$a] - $tReal;
                    $imag[$b] = $imag[$a] - $tImag;
                    $real[$a] += $tReal;
                    $imag[$a] += $tImag;
                    $next = $wReal * $stepReal - $wImag * $stepImag;
                    $wImag = $wReal * $stepImag + $wImag * $stepReal;
                    $wReal = $next;
                }
            }
        }

        $power = [];

        for ($k = 0; $k <= $n >> 1; $k++) {
            $power[] = $real[$k] * $real[$k] + $imag[$k] * $imag[$k];
        }

        return $power;
    }

    /**
     * @param  array<int, float>  $power
     * @return array{int, float}
     */
    private function strongest(array $power, float $fromHz, float $toHz, float $binHz): array
    {
        $best = (int) round($fromHz / $binHz);

        for ($bin = $best; $bin <= (int) round($toHz / $binHz); $bin++) {
            if (($power[$bin] ?? 0.0) > ($power[$best] ?? 0.0)) {
                $best = $bin;
            }
        }

        return [$best, $power[$best] ?? 0.0];
    }

    /**
     * @param  list<float>  $values
     */
    private function median(array $values): float
    {
        if ($values === []) {
            return 0.0;
        }

        sort($values);
        $middle = intdiv(count($values), 2);

        return count($values) % 2 === 1 ? $values[$middle] : ($values[$middle - 1] + $values[$middle]) / 2;
    }
}
