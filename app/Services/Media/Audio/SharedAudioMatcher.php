<?php

declare(strict_types=1);

namespace App\Services\Media\Audio;

/**
 * Whether two recordings hold the same audio, from their loudness envelopes (one byte per 100 ms,
 * see {@see LoudnessEnvelope}), at any offset between them (video plan W19, check 1).
 *
 * Coarse: a 120 s stretch of the first, at 1 s resolution, is searched across the whole of the
 * second for its best-correlating position. Fine: three 20 s probes at 100 ms, 45 s apart, are
 * searched within 5 s of that position. The recordings share audio when at least two probes
 * correlate at {@see self::THRESHOLD} or higher and land within {@see self::MAX_SPREAD_SECONDS}
 * of each other. The coarse stretch is tried from 45% of the recording, then from 20%.
 *
 * The threshold was 0.75 in the brief, measured on 7,917 pairs whose voices were already 0.95 alike.
 * Measured 2026-11-27 over all 788,140 pairs of the 1,256 local recordings with no voice filter, 0.75
 * matched 62 pairs, nearly all spurious (a few recordings correlate at 0.75 to 0.87 with many others);
 * 0.90 matches 3, each with at least two probes at 0.91 or more at one offset. The highest second-best probe
 * among all other pairs is 0.863, so the margin is narrow.
 */
class SharedAudioMatcher
{
    public const float THRESHOLD = 0.90;

    public const int PROBES_REQUIRED = 2;

    public const float MAX_SPREAD_SECONDS = 8.0;

    /** Starting points of the coarse stretch, as a share of the first recording. */
    private const array STARTS = [0.45, 0.2];

    /** Fine probe offsets from the coarse start, in 100 ms steps (0 s, 45 s, 90 s). */
    private const array PROBE_OFFSETS = [0, 450, 900];

    private const int COARSE_STRETCH = 120;

    private const int COARSE_MINIMUM = 60;

    private const int PROBE_LENGTH = 200;

    private const int SEARCH_RADIUS = 50;

    /**
     * @param  string  $first  one byte per 100 ms
     * @param  string  $second  one byte per 100 ms
     * @return array{probes: list<array{r: float, offset_seconds: float}>}|null null when they do not share audio;
     *                                                                          `offset_seconds` is how much later in the second recording the same sound is
     */
    public function match(string $first, string $second): ?array
    {
        $match = $this->probedFrom($first, $second);

        if ($match !== null) {
            return $match;
        }

        $reverse = $this->probedFrom($second, $first);

        if ($reverse === null) {
            return null;
        }

        return ['probes' => array_map(static fn (array $probe): array => ['r' => $probe['r'], 'offset_seconds' => -$probe['offset_seconds']], $reverse['probes'])];
    }

    /**
     * Probes are taken from the first recording only, so when only part of the first is the second's audio
     * they can all land in the rest; {@see match()} therefore probes from each side in turn. Sermon 347, a
     * Good Friday address recorded over sermon 201's tape, matches only from 201's side.
     *
     * @return array{probes: list<array{r: float, offset_seconds: float}>}|null
     */
    private function probedFrom(string $first, string $second): ?array
    {
        $firstFine = array_values(unpack('C*', $first) ?: []);
        $secondFine = array_values(unpack('C*', $second) ?: []);
        $firstCoarse = $this->coarse($firstFine);
        $secondCoarse = $this->coarse($secondFine);

        foreach (self::STARTS as $start) {
            $at = (int) (count($firstCoarse) * $start);
            $length = min(self::COARSE_STRETCH, count($firstCoarse) - $at, count($secondCoarse));

            if ($length < self::COARSE_MINIMUM) {
                continue;
            }

            [, $position] = $this->best(array_slice($firstCoarse, $at, $length), $secondCoarse, 0, count($secondCoarse) - $length);
            $lag = ($position - $at) * 10;
            $probes = [];

            foreach (self::PROBE_OFFSETS as $offset) {
                $from = $at * 10 + $offset;

                if ($from + self::PROBE_LENGTH > count($firstFine)) {
                    continue;
                }

                [$r, $found] = $this->best(
                    array_slice($firstFine, $from, self::PROBE_LENGTH),
                    $secondFine,
                    max(0, $from + $lag - self::SEARCH_RADIUS),
                    min(count($secondFine) - self::PROBE_LENGTH, $from + $lag + self::SEARCH_RADIUS),
                );
                $probes[] = ['r' => round($r, 3), 'offset_seconds' => ($found - $from) / 10];
            }

            $agreeing = array_values(array_filter($probes, static fn (array $probe): bool => $probe['r'] >= self::THRESHOLD));

            if (count($agreeing) >= self::PROBES_REQUIRED) {
                $offsets = array_column($agreeing, 'offset_seconds');

                if (max($offsets) - min($offsets) <= self::MAX_SPREAD_SECONDS) {
                    return ['probes' => $probes];
                }
            }
        }

        return null;
    }

    /**
     * @param  list<int>  $fine
     * @return list<float>
     */
    private function coarse(array $fine): array
    {
        $coarse = [];

        foreach (array_chunk($fine, 10) as $chunk) {
            if (count($chunk) === 10) {
                $coarse[] = array_sum($chunk) / 10;
            }
        }

        return $coarse;
    }

    /**
     * The position in $haystack, from $low to $high, where $probe correlates best (Pearson), and that
     * correlation. A flat stretch has no correlation and is skipped.
     *
     * @param  list<int|float>  $probe
     * @param  list<int|float>  $haystack
     * @return array{0: float, 1: int}
     */
    private function best(array $probe, array $haystack, int $low, int $high): array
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
}
