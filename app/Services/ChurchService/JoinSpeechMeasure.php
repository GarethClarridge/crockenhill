<?php

declare(strict_types=1);

namespace App\Services\ChurchService;

/**
 * What the sound and the words say about the stretch either side of a join (audio-only plan §14.5b, J5).
 *
 * The levels are a denoised, high-passed stretch ({@see JoinDenoisedLevels}), so a speech run is where a
 * voice is, and a gap with no run and no decoded word holds no speech. This is evidence about a join,
 * recorded on the run and never a cut: it places nothing and a flag from it never holds the run (D2).
 *
 * A cut is "in" a word only when a voiced run carries on past it *and* a decoded word holds it ({@see self::END_INSIDE},
 * {@see self::START_INSIDE}): continuous sound across a word boundary is not a cut word.
 *
 * A run is a stretch at or above the window's 90th-percentile level less {@see self::RELATIVE_DB}, lasting
 * {@see self::MINIMUM_RUN} seconds, with a single quiet frame bridged. A run is voiced when a decoded word
 * (padded, since whisper.cpp emits zero-length words) overlaps it.
 *
 * Ported from `storage/scratch/join-check-20261121/analyse.py`, which measured the 192 edited joins at
 * 25 dB and 0.3 s (the choice that kept 241's dead stretch apart from its noise).
 */
final class JoinSpeechMeasure
{
    public const float RELATIVE_DB = 25.0;

    public const float MINIMUM_RUN = 0.3;

    /** A word must run this far past a cut for the cut to be called inside it. */
    public const float CARRY = 0.15;

    public const float WORD_PADDING = 0.25;

    /**
     * A decoded word holds an end cut when it began this far before it. Voice runs on across a cut that falls
     * between two words (the join page's runs 967, 1049 and 1300, heard fine); the cuts heard as cut words
     * (2279, 1277, 1239) were 0.09 s or more into one. Word times are only good to about 0.05 s.
     */
    public const float END_INSIDE = 0.05;

    /**
     * The same for a start cut, wider because a word's own onset blurs forward: run 041's start sat 0.06 s into a
     * word and was heard fine, run 1293's 0.20 s into "every" was not. Two heard start defects (1106, 1016) are not
     * caught: one cut at a word's onset and one was a sentence that began mid-way, which is C3's, not a cut word.
     */
    public const float START_INSIDE = 0.08;

    /** A word that holds a cut must also run this far past it, on the far side. */
    public const float FAR_SIDE = 0.02;

    /** With no sound or word to stop at, how far from a cut dead air is counted. */
    private const float REACH = 30.0;

    /** A level below this is digital silence. */
    public const float SILENCE_DB = -998.0;

    /**
     * Speech runs: frames at or above the window's p90 less the margin, at least a minimum long.
     *
     * @param  list<array{0: float, 1: float}>  $levels  (time, dB) per frame; digital silence is {@see self::SILENCE_DB} or lower
     * @return list<array{0: float, 1: float}>
     */
    public static function speechRuns(array $levels): array
    {
        $audible = [];
        foreach ($levels as [, $db]) {
            if ($db > self::SILENCE_DB) {
                $audible[] = $db;
            }
        }
        if ($audible === [] || count($levels) < 2) {
            return [];
        }
        sort($audible);
        $threshold = $audible[(int) (0.9 * (count($audible) - 1))] - self::RELATIVE_DB;
        $frame = $levels[1][0] - $levels[0][0];
        $runs = [];
        $current = null;
        $missed = 0;
        foreach ($levels as [$time, $db]) {
            if ($db >= $threshold) {
                $current = $current === null ? [$time, $time + $frame] : [$current[0], $time + $frame];
                $missed = 0;
            } elseif ($current !== null && ++$missed > 1) {
                if ($current[1] - $current[0] >= self::MINIMUM_RUN) {
                    $runs[] = $current;
                }
                $current = null;
                $missed = 0;
            }
        }
        if ($current !== null && $current[1] - $current[0] >= self::MINIMUM_RUN) {
            $runs[] = $current;
        }

        return $runs;
    }

    /**
     * @param  list<array{start: float, end: float, levels: list<array{0: float, 1: float}>, words: list<array{start: float, end: float, word: string}>}>  $windows  the stretches around the end cut and the start cut
     * @return array{dead_words: float, dead_speech: float, dead_both: float, dead_end: float, dead_start: float, end_cuts_in: bool, start_cuts_in: bool, word_over_end: bool}
     */
    public static function measure(float $end, float $start, array $windows): array
    {
        $words = [];
        $runs = [];
        foreach ($windows as $window) {
            foreach ($window['words'] as $word) {
                if (preg_match('/[\p{L}\p{N}]/u', $word['word']) === 1) {
                    $words[] = [$word['start'], $word['end']];
                }
            }
            foreach (self::speechRuns($window['levels']) as $run) {
                $runs[] = $run;
            }
        }
        $low = INF;
        $high = -INF;
        foreach ($windows as $window) {
            $low = min($low, $window['start']);
            $high = max($high, $window['end']);
        }
        $voiced = array_values(array_filter($runs, static fn (array $run): bool => array_any(
            $words,
            static fn (array $word): bool => min($run[1], $word[1] + self::WORD_PADDING) > max($run[0], $word[0] - self::WORD_PADDING),
        )));
        $lastBefore = static function (float $time, array $items) use ($low): float {
            $ends = [];
            foreach ($items as [$itemStart, $itemEnd]) {
                if ($itemStart < $time) {
                    $ends[] = min($itemEnd, $time);
                }
            }

            return $ends === [] ? max($low, $time - self::REACH) : max($ends);
        };
        $firstAfter = static function (float $time, array $items) use ($high): float {
            $starts = [];
            foreach ($items as [$itemStart, $itemEnd]) {
                if ($itemEnd > $time) {
                    $starts[] = max($itemStart, $time);
                }
            }

            return $starts === [] ? min($high, $time + self::REACH) : min($starts);
        };
        $dead = static fn (array $items): float => round(($end - $lastBefore($end, $items)) + ($firstAfter($start, $items) - $start), 2);
        $joined = $end !== $start;

        return [
            'dead_words' => $dead($words),
            'dead_speech' => $dead($runs),
            'dead_both' => $dead($voiced),
            'dead_end' => round($end - $lastBefore($end, $voiced), 2),
            'dead_start' => round($firstAfter($start, $voiced) - $start, 2),
            'end_cuts_in' => $joined && array_any($voiced, static fn (array $run): bool => $run[0] < $end - 0.02 && $run[1] >= $end + self::CARRY)
                && array_any($words, static fn (array $word): bool => $word[0] < $end - self::END_INSIDE && $word[1] > $end + self::FAR_SIDE),
            'start_cuts_in' => $joined && array_any($voiced, static fn (array $run): bool => $run[0] <= $start - self::CARRY && $run[1] > $start + 0.02)
                && array_any($words, static fn (array $word): bool => $word[0] < $start - self::START_INSIDE && $word[1] > $start + self::FAR_SIDE),
            'word_over_end' => $joined && array_any($words, static fn (array $word): bool => $word[0] < $end - 0.05 && $word[1] > $end + self::CARRY),
        ];
    }
}
