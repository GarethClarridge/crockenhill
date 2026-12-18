<?php

declare(strict_types=1);

namespace App\Services\Media\Audio;

/**
 * Where a stretch of one loudness envelope ({@see LoudnessEnvelope}) best lines up with another,
 * shared by {@see SharedAudioMatcher} and {@see PlayedRecordingMatcher}.
 */
final class EnvelopeCorrelation
{
    /**
     * The position in $haystack, from $low to $high, where $probe correlates best (Pearson), and that
     * correlation. A flat stretch has no correlation and is skipped.
     *
     * @param  list<int|float>  $probe
     * @param  list<int|float>  $haystack
     * @return array{0: float, 1: int}
     */
    public static function best(array $probe, array $haystack, int $low, int $high): array
    {
        $n = count($probe);
        $best = [-1.0, $low];

        if ($high < $low || $n === 0) {
            return $best;
        }

        $mean = array_sum($probe) / $n;
        $centred = array_map(static fn (int|float $value): float => $value - $mean, $probe);
        $norm = sqrt(array_sum(array_map(static fn (float $value): float => $value * $value, $centred))) ?: 1.0;

        $total = 0.0;
        $squares = 0.0;
        for ($k = 0; $k < $n; $k++) {
            $value = $haystack[$low + $k];
            $total += $value;
            $squares += $value * $value;
        }

        for ($i = $low; $i <= $high; $i++) {
            $variance = $squares - $total * $total / $n;

            if ($variance > 1e-9) {
                $dot = 0.0;
                for ($k = 0; $k < $n; $k++) {
                    $dot += $centred[$k] * $haystack[$i + $k];
                }

                $r = $dot / ($norm * sqrt($variance));

                if ($r > $best[0]) {
                    $best = [$r, $i];
                }
            }

            if ($i + $n < count($haystack)) {
                $leaving = $haystack[$i];
                $entering = $haystack[$i + $n];
                $total += $entering - $leaving;
                $squares += $entering * $entering - $leaving * $leaving;
            }
        }

        return $best;
    }

    /**
     * One value per second: the mean of each whole ten 100 ms windows.
     *
     * @param  list<int>  $fine
     * @return list<float>
     */
    public static function coarse(array $fine): array
    {
        $coarse = [];

        foreach (array_chunk($fine, 10) as $chunk) {
            if (count($chunk) === 10) {
                $coarse[] = array_sum($chunk) / 10;
            }
        }

        return $coarse;
    }
}
