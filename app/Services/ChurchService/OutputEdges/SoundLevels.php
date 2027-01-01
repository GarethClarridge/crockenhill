<?php

declare(strict_types=1);

namespace App\Services\ChurchService\OutputEdges;

use App\Services\ChurchService\Structure\DeadFeedInsideSection;

/** A run's sound levels and the level below which a sample counts as silence, with the questions the edge rules ask of them. */
final class SoundLevels
{
    /** Known RMS logs sample at least every 0.1 s. Missing frames cannot prove silence. */
    public const MAXIMUM_SAMPLE_GAP = 0.1;

    /** Seconds below the threshold that count as the silence a song ends at. */
    public const SONG_END_SILENCE_SECONDS = 1.0;

    /** Seconds of the silence kept after the last sound, so the fade is not clipped. */
    public const SONG_END_SILENCE_TAIL = 0.3;

    /**
     * Seconds below the levels threshold that make the same text two words: the congregation's Amen
     * answers the preacher's after a quiet (1202: 0.38 s, 1133: 0.72 s; both ruled right ending
     * before it), while one Amen heard by two decodes has none (1070).
     */
    private const SAME_WORD_QUIET = 0.1;

    /**
     * An end on the next word's decoded onset moves into a quiet this many decibels under the sound
     * beside the cut: a decode dates a word from its first clear sound, so its onset is already
     * heard there (1288, 928, 1340, 1303; operator 10-29). Ends whose words run together dip
     * 12.6 dB or less and have no quiet to end in; the four heard ones dip 21.7 dB or more.
     */
    public const ONSET_DIP_DECIBELS = 20.0;

    /** How far before such an end its quiet is looked for. */
    public const ONSET_DIP_REACH = 0.25;

    /** Decibels over the speech threshold at which the next word's sound counts as up at the cut. */
    public const ONSET_HEARD_ABOVE = 10.0;

    /** The shortest quiet an unresolved song end may sit in: a pause between phrases. */
    public const SONG_END_QUIET_SECONDS = 0.25;

    /**
     * How long live audio that reaches the run's threshold must last to count as sound. A quiet word
     * and a noise in a dead feed cannot be told apart by level: 1025's clipped last word (0.51 s,
     * peak −46 dB, 4 frames above a −51 dB threshold) matches the noises in 1023's dead stretch
     * (0.4 s, peak −45 dB, 1 frame above −49 dB), so both are kept and no word is lost (2026-10-15).
     */
    public const HEARD_SECONDS = 0.1;

    /** @param  list<array{time: float, rms: float}>  $samples  In time order */
    public function __construct(public readonly array $samples, public readonly float $threshold) {}

    /**
     * The levels as the classes outside this family take them.
     *
     * @return array{samples: list<array{time: float, rms: float}>, threshold: float}
     */
    public function toArray(): array
    {
        return ['samples' => $this->samples, 'threshold' => $this->threshold];
    }

    public function levelAt(float $time): ?float
    {
        $near = $this->between($time - 0.1, $time + 0.1);
        usort($near, static fn (array $a, array $b): int => abs($a['time'] - $time) <=> abs($b['time'] - $time));

        return $near[0]['rms'] ?? null;
    }

    public function quietestBetween(float $from, float $to): ?float
    {
        $quietest = null;
        foreach ($this->between($from, $to) as $sample) {
            $quietest = $quietest === null || $sample['rms'] < $quietest['rms'] ? $sample : $quietest;
        }

        return $quietest['time'] ?? null;
    }

    /**
     * The loudest level within 0.05 s of a time: one level alone can fall between two sounds of the same word.
     */
    public function loudestNear(float $time): ?float
    {
        $near = array_column($this->between($time - EdgeTimings::CUE_BOUNDARY_TOLERANCE, $time + EdgeTimings::CUE_BOUNDARY_TOLERANCE), 'rms');

        return $near === [] ? null : max($near);
    }

    /**
     * Whether the sound is up at a time: the nearest level, within 0.1 s, is clear of the speech threshold.
     */
    public function soundIsUp(float $time): bool
    {
        $nearest = $this->levelAt($time);

        return $nearest !== null && is_finite($nearest) && $nearest >= $this->threshold + self::ONSET_HEARD_ABOVE;
    }

    /**
     * Whether sound is up at a time and nothing between the kept word's end and it was quiet: speech
     * running on from one word into the next.
     */
    public function soundRunsOnInto(float $floor, float $time): bool
    {
        $rms = static fn (array $sample): float => is_finite($sample['rms']) ? $sample['rms'] : -999.0;
        $at = array_reduce(array_filter($this->samples, static fn (array $sample): bool => abs($sample['time'] - $time) <= 0.1),
            static fn (?array $carry, array $sample): array => $carry === null || abs($sample['time'] - $time) < abs($carry['time'] - $time) ? $sample : $carry);
        if ($at === null || $rms($at) < $this->threshold + self::ONSET_HEARD_ABOVE) {
            return false;
        }
        $beside = array_map($rms, array_values(array_filter($this->samples, static fn (array $sample): bool => $sample['time'] >= $floor - self::ONSET_DIP_REACH && $sample['time'] <= $time)));

        return $beside === [] || max($beside) - min($beside) < self::ONSET_DIP_DECIBELS;
    }

    /**
     * The first sample after $from whose sound is up at least {@see self::ONSET_DIP_DECIBELS} over the
     * quietest sample since, and clear of the speech threshold: the next word's sound rising out of
     * the pause. Null when no word rises in the stretch.
     */
    public function nextWordSoundStart(float $from, float $to): ?float
    {
        $quietest = INF;
        foreach ($this->between($from, $to) as $sample) {
            $rms = is_finite($sample['rms']) ? $sample['rms'] : -999.0;
            if ($quietest !== INF && $rms >= $this->threshold + self::ONSET_HEARD_ABOVE && $rms - $quietest >= self::ONSET_DIP_DECIBELS) {
                return (float) $sample['time'];
            }
            $quietest = min($quietest, $rms);
        }

        return null;
    }

    /**
     * The quietest whole second between two times, by the loudest frame in it, and how far it falls
     * below the median of the 30 s before it. Seconds with no finite frame are not candidates.
     *
     * @return array{time: float, level: float, depth: float}|null
     */
    public function quietestSecond(float $from, float $until): ?array
    {
        $loudest = [];
        foreach ($this->samples as $sample) {
            if (is_finite($sample['rms']) && $sample['time'] >= floor($from) - 30 && $sample['time'] < $until + 1) {
                $second = (int) floor($sample['time']);
                $loudest[$second] = max($loudest[$second] ?? -INF, $sample['rms']);
            }
        }
        $quietest = null;
        for ($second = (int) floor($from); $second <= (int) floor($until); $second++) {
            if (isset($loudest[$second]) && ($quietest === null || $loudest[$second] < $loudest[$quietest])) {
                $quietest = $second;
            }
        }
        if ($quietest === null) {
            return null;
        }
        $before = array_values(array_filter(array_map(static fn (int $second): ?float => $loudest[$second] ?? null, range($quietest - 30, $quietest - 1)), is_float(...)));
        if ($before === []) {
            return null;
        }
        sort($before);

        return ['time' => $quietest + 0.5, 'level' => $loudest[$quietest], 'depth' => $before[intdiv(count($before), 2)] - $loudest[$quietest]];
    }

    /**
     * Whether every sound level in the stretch is under the speech threshold, and the stretch is covered.
     */
    public function quietThroughout(float $from, float $to): bool
    {
        $samples = $this->between($from, $to);

        return $samples !== [] && ! array_any($samples, fn (array $sample): bool => ! is_finite($sample['rms']) ? false : $sample['rms'] >= $this->threshold);
    }

    /** Whether anything sounds between two times. A stretch the levels do not cover may; one shorter than they measure does not. */
    public function soundBetween(float $from, float $to): bool
    {
        return $to - $from > self::MAXIMUM_SAMPLE_GAP ? ! $this->quietThroughout($from, $to)
            : array_any($this->between($from, $to), fn (array $sample): bool => $sample['rms'] >= $this->threshold);
    }

    /**
     * Whether the levels fall below their threshold for {@see self::SAME_WORD_QUIET} or longer between two times.
     */
    public function quietBetween(float $from, float $to): bool
    {
        $quietFrom = null;
        foreach ($this->between($from, $to) as $sample) {
            if (is_finite($sample['rms']) && $sample['rms'] >= $this->threshold) {
                $quietFrom = null;

                continue;
            }
            $quietFrom ??= $sample['time'];
            if ($sample['time'] - $quietFrom >= self::SAME_WORD_QUIET) {
                return true;
            }
        }

        return false;
    }

    /**
     * Where the sound at a time began: its first level over the threshold since a quiet of {@see self::SAME_WORD_QUIET}
     * or longer. The time itself where it is quiet; null where no such quiet parts it from $from.
     */
    public function soundBegan(float $from, float $time): ?float
    {
        $began = $time;
        foreach (array_reverse($this->between($from, $time)) as $sample) {
            if (is_finite($sample['rms']) && $sample['rms'] >= $this->threshold) {
                $began = $sample['time'];
            } elseif ($began - $sample['time'] >= self::SAME_WORD_QUIET) {
                return $began;
            }
        }

        return null;
    }

    /**
     * Where the first sound still up after $within began, of those that rise out of a quiet of
     * {@see self::SAME_WORD_QUIET} after $from and last {@see self::HEARD_SECONDS}. A sound already up at $from belongs to what came before.
     */
    public function firstSoundRising(float $from, float $within, float $until): ?float
    {
        $began = null;
        $last = $from;
        foreach ($this->between($from, $until) as $sample) {
            if (! is_finite($sample['rms']) || $sample['rms'] < $this->threshold) {
                continue;
            }
            if ($sample['time'] - $last >= self::SAME_WORD_QUIET) {
                $began = $sample['time'];
            }
            $last = $sample['time'];
            if ($began !== null && $last >= $within && $last - $began >= self::HEARD_SECONDS - 0.0001) {
                return $began;
            }
        }

        return null;
    }

    /**
     * @return list<array{time: float, rms: float}>
     */
    public function between(float $from, float $to): array
    {
        return array_values(array_filter($this->samples, static fn (array $sample): bool => $sample['time'] >= $from && $sample['time'] <= $to));
    }

    /**
     * The runs of consecutive live samples (above the dead feed) that last {@see self::HEARD_SECONDS}
     * and reach the threshold at least once.
     *
     * @param  list<array{time: float, rms: float}>  $samples
     * @return list<array{start: float, end: float}>
     */
    public function heardRuns(array $samples): array
    {
        $runs = [];
        $run = null;
        $heard = fn (array $run): bool => $run['peak'] >= $this->threshold && self::HEARD_SECONDS - 0.0001 <= $run['end'] - $run['start'];

        foreach ($samples as $sample) {
            if (! $this->isDeadFeed($sample['rms'])) {
                $run = $run === null
                    ? ['start' => $sample['time'], 'end' => $sample['time'], 'peak' => $sample['rms']]
                    : [...$run, 'end' => $sample['time'], 'peak' => max($run['peak'], $sample['rms'])];

                continue;
            }

            if ($run !== null && $heard($run)) {
                $runs[] = ['start' => $run['start'], 'end' => $run['end']];
            }
            $run = null;
        }

        if ($run !== null && $heard($run)) {
            $runs[] = ['start' => $run['start'], 'end' => $run['end']];
        }

        return $runs;
    }

    /**
     * Seconds of dead feed between two times: each dead sample counts until the next sample.
     *
     * @param  list<array{time: float, rms: float}>  $samples
     */
    public function deadSeconds(array $samples, float $from, float $to): float
    {
        $seconds = 0.0;

        foreach ($samples as $index => $sample) {
            if ($sample['time'] < $from || $sample['time'] >= $to || ! $this->isDeadFeed($sample['rms'])) {
                continue;
            }

            $seconds += min($samples[$index + 1]['time'] ?? $to, $to) - $sample['time'];
        }

        return $seconds;
    }

    public function isDeadFeed(float $rms): bool
    {
        return $rms <= DeadFeedInsideSection::DROPOUT_LEVEL_DB;
    }

    /**
     * The first quiet between phrases after the last sound, before the bound: where an unresolved
     * song end sits.
     *
     * @return array{start: float, end: float}|null
     */
    public function firstQuiet(float $from, float $until, float $seconds = self::SONG_END_QUIET_SECONDS): ?array
    {
        $runStart = null;
        $previous = null;

        foreach ($this->samples as $sample) {
            if ($sample['time'] < $from) {
                continue;
            }

            if ($sample['time'] > $until) {
                break;
            }

            if ($sample['rms'] < $this->threshold) {
                $runStart ??= $sample['time'];
            } elseif ($runStart !== null) {
                if ($previous - $runStart >= $seconds - 0.0001) {
                    return ['start' => $runStart, 'end' => $previous];
                }

                $runStart = null;
            }

            $previous = $sample['time'];
        }

        return $runStart !== null && $previous - $runStart >= $seconds - 0.0001
            ? ['start' => $runStart, 'end' => $previous] : null;
    }

    /**
     * Where the first second of silence after the last sound starts, plus a short tail, or null.
     */
    public function silenceOnset(float $from, float $until): ?float
    {
        $runStart = null;

        foreach ($this->samples as $sample) {
            if ($sample['time'] < $from) {
                continue;
            }

            if ($sample['rms'] >= $this->threshold) {
                $runStart = null;

                continue;
            }

            $runStart ??= $sample['time'];

            if ($runStart >= $until) {
                return null;
            }

            if (self::SONG_END_SILENCE_SECONDS - 0.0001 <= $sample['time'] - $runStart) {
                return $runStart + self::SONG_END_SILENCE_TAIL;
            }
        }

        return null;
    }
}
