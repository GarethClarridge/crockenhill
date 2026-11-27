<?php

declare(strict_types=1);

namespace App\Services\Media\Audio;

/**
 * Whether two song sections play the same recording (register S18), from their loudness envelopes
 * (one byte per 100 ms, {@see LoudnessEnvelope}).
 *
 * A recording played in two services has the same envelope at one fixed offset; a congregation
 * singing the same hymn again does not, because its pace, verses and room differ. Three 20 s probes
 * are taken from one section at 25%, 50% and 75% of its length. Each is found in the other section
 * at 1 s resolution, then within {@see self::FINE_RADIUS} at 100 ms. The sections play the same
 * recording when two probes correlate at {@see self::THRESHOLD} or more and land within
 * {@see self::MAX_SPREAD_SECONDS} of each other. Each side is probed in turn, so a fragment of a
 * recording matches the whole.
 *
 * Measured 2026-11-27 (`storage/scratch/s18-recorded-songs-20261127/`) over every pair of 1,061 song
 * clips: at 0.90 all 113 matching pairs are the same song, the filler playlist and the songs played
 * during the singing ban; below 0.86 different songs begin to pair at implausible offsets. A
 * recording played only once in the corpus is not found, and need not be (operator 11-27).
 */
final class PlayedRecordingMatcher
{
    public const float THRESHOLD = 0.90;

    public const int PROBES_REQUIRED = 2;

    public const float MAX_SPREAD_SECONDS = 1.0;

    /** A section is probed only when it is at least 40 s long (two probes' worth). */
    public const int MINIMUM_PROBED_WINDOWS = 400;

    private const int PROBE_LENGTH = 200;

    /** 1.5 s either side of the coarse position, in 100 ms steps. */
    private const int FINE_RADIUS = 15;

    private const array PROBE_AT = [0.25, 0.5, 0.75];

    /**
     * @param  string  $first  one byte per 100 ms
     * @param  string  $second  one byte per 100 ms
     * @return array{offset_seconds: float, probes: list<array{r: float, offset_seconds: float}>}|null null
     *                                                                                                 when they do not play the same recording; `offset_seconds` is how much later in the second the same sound is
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

        return [
            'offset_seconds' => -$reverse['offset_seconds'],
            'probes' => array_map(static fn (array $probe): array => ['r' => $probe['r'], 'offset_seconds' => -$probe['offset_seconds']], $reverse['probes']),
        ];
    }

    /**
     * @return array{offset_seconds: float, probes: list<array{r: float, offset_seconds: float}>}|null
     */
    private function probedFrom(string $first, string $second): ?array
    {
        if (strlen($first) < self::MINIMUM_PROBED_WINDOWS || strlen($second) < self::PROBE_LENGTH) {
            return null;
        }

        $firstFine = array_values(unpack('C*', $first) ?: []);
        $secondFine = array_values(unpack('C*', $second) ?: []);
        $secondCoarse = EnvelopeCorrelation::coarse($secondFine);
        $probeSeconds = intdiv(self::PROBE_LENGTH, 10);
        $probes = [];

        foreach (self::PROBE_AT as $share) {
            $from = (int) (count($firstFine) * $share) - intdiv(self::PROBE_LENGTH, 2);
            $probe = array_slice($firstFine, $from, self::PROBE_LENGTH);
            [, $coarse] = EnvelopeCorrelation::best(EnvelopeCorrelation::coarse($probe), $secondCoarse, 0, count($secondCoarse) - $probeSeconds);
            [$r, $found] = EnvelopeCorrelation::best(
                $probe,
                $secondFine,
                max(0, $coarse * 10 - self::FINE_RADIUS),
                min(count($secondFine) - self::PROBE_LENGTH, $coarse * 10 + self::FINE_RADIUS),
            );
            $probes[] = ['r' => round($r, 3), 'offset_seconds' => ($found - $from) / 10];
        }

        $agreeing = array_values(array_filter($probes, static fn (array $probe): bool => $probe['r'] >= self::THRESHOLD));

        if (count($agreeing) < self::PROBES_REQUIRED) {
            return null;
        }

        $offsets = array_column($agreeing, 'offset_seconds');

        if (max($offsets) - min($offsets) > self::MAX_SPREAD_SECONDS) {
            return null;
        }

        sort($offsets);

        return ['offset_seconds' => $offsets[intdiv(count($offsets), 2)], 'probes' => $probes];
    }
}
