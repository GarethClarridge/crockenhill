<?php

declare(strict_types=1);

namespace App\Services\ChurchService;

use App\Contracts\ServiceTranscriptionInterface;
use App\Exceptions\OutputEdgeTimingsMissing;
use App\Models\MediaProcessingLog;
use App\Services\Media\Audio\AudioTimeline;

/**
 * Opens a song in the gap between the last word spoken before it and its first note.
 *
 * Talking and music do not overlap at a song's start (operator, 24 December 2026): around 600 starts decoded twice,
 * no sentence both decodes heard went on more than 0.3 s into the music. So a song can open after the last
 * word and before the first note, cutting neither. The first note {@see SongMusicEdges} finds is the first
 * one held clearly, and a soft opening begins up to 1.3 s before it (3163, 176126, 4291).
 *
 * The words come from two overlapping decodes around the start, timed by their aligned ends. One decode alone can
 * write words over music, so a start only waits for a word to finish when both heard it.
 */
class SongStartGap
{
    public const string RULE = 'song-start-gap-v1';

    /** Each decode's reach before and after the start: one whisper chunk, mostly before. */
    private const array REACHES = ['start-14' => [-14.0, 6.0], 'start-11' => [-11.0, 9.0]];

    /** A window with less speech than this has nobody talking in it. */
    private const float TALKING = 0.3;

    /** How far before the first clear note a song opens, when nobody is talking there. */
    private const float SOFT_OPENING = 1.3;

    /** What is left after the last word for its sound to finish. */
    private const float AFTER_WORD = 0.3;

    /** A word still being said at the start finishes within this. */
    private const float FINISHES_WITHIN = 0.25;

    /** @return array<string, array{start: float, end: float, window_rule: string, word_timing: string}> */
    public function windows(float $time, ?float $duration): array
    {
        $wordTiming = app(ServiceTranscriptionInterface::class)->alignedEdgeWordTiming();
        $windows = [];

        foreach (self::REACHES as $name => [$before, $after]) {
            $start = max(0.0, $time + $before);
            $end = min($duration ?? INF, $time + $after);

            if ($end > $start) {
                $windows[$name] = ['start' => $start, 'end' => $end, 'window_rule' => self::RULE, 'word_timing' => $wordTiming];
            }
        }

        return $windows;
    }

    /** Whether the classifier hears anyone talking just before a start, so their last word has to be found. */
    public function isBesideTalking(AudioTimeline $timeline, float $time): bool
    {
        return array_any($timeline->windows, static fn (array $window): bool => $window['speech'] >= self::TALKING
            && $window['end'] > $time - self::SOFT_OPENING - self::AFTER_WORD && $window['start'] < $time + self::FINISHES_WITHIN);
    }

    /**
     * The start in the gap, from the banked decodes; the same start when someone is talking and they are not banked.
     *
     * @param  float  $earliest  The start never goes back past this
     */
    public function start(MediaProcessingLog $log, AudioTimeline $timeline, float $time, float $earliest): float
    {
        if (! $this->isBesideTalking($timeline, $time)) {
            return $this->startFrom([], $time, $earliest);
        }

        $evidence = app(OutputEdgeWordTimings::class);
        $decodes = [];

        try {
            foreach ($this->windows($time, $log->duration) as $window) {
                $decodes[] = $evidence->read($log, $window)['tokens'];
            }
        } catch (OutputEdgeTimingsMissing) {
            return $time;
        }

        return $this->startFrom($decodes, $time, $earliest);
    }

    /** @param  list<list<array{start: float, end: float, word: string, aligned_end?: float}>>  $decodes */
    public function startFrom(array $decodes, float $time, float $earliest): float
    {
        $lastWords = array_map(fn (array $tokens): float => $this->lastWordEnds($tokens, $time + self::FINISHES_WITHIN), $decodes);

        if ($lastWords !== [] && min($lastWords) > $time) {
            return min($lastWords);
        }

        return min($time, max($earliest, $time - self::SOFT_OPENING, max([-INF, ...$lastWords]) + self::AFTER_WORD));
    }

    /**
     * Where the last word to finish by a time ends. The decoder's descriptions of sound ("*music*") are not words.
     *
     * @param  list<array{start: float, end: float, word: string, aligned_end?: float}>  $tokens
     */
    private function lastWordEnds(array $tokens, float $by): float
    {
        $ends = [-INF];

        foreach (OutputEdgeWordTimings::withoutSoundDescriptions($tokens) as $token) {
            $end = $token['aligned_end'] ?? $token['end'];

            if ($end <= $by && preg_match('/[\p{L}\p{N}]/u', $token['word']) === 1) {
                $ends[] = $end;
            }
        }

        return max($ends);
    }
}
