<?php

declare(strict_types=1);

namespace App\Services\ChurchService;

use App\Services\ChurchService\OutputEdges\SoundLevels;
use App\Services\ChurchService\Structure\DeadFeedInsideSection;
use App\Services\Media\Audio\AudioTimeline;
use App\Services\Media\Audio\SustainedNotesTrack;

/**
 * Supply a span attributed to one song by independent evidence
 * (e.g. announcements or aligned lyrics). A rest cannot establish ownership.
 *
 * @phpstan-type Trace array{status: string, start_status: string, end_status: string, first: ?float, last: ?float, safe_from: ?float, safe_until: ?float, attack: ?float, decay: ?float}
 */
class SongMusicTrace
{
    private const array HOLD = ['first' => null, 'last' => null, 'safe_from' => null, 'safe_until' => null, 'attack' => null, 'decay' => null];

    /**
     * Observe complete note frames inside [from, until). First and last name
     * the frames with pitch evidence. The safe limits include only observed
     * quiet adjoining the attack and decay. No editorial padding is applied.
     *
     * @return Trace
     */
    public static function trace(?SustainedNotesTrack $notes, ?AudioTimeline $timeline, ?SoundLevels $levels, float $from, float $until, bool $mixedSpeech = false): array
    {
        if ($notes === null || $timeline === null || $levels === null || $from < 0 || $until <= $from
            || $until > min($notes->audioSeconds, $timeline->audioSeconds, $timeline->end())) {
            return self::hold('missing_evidence');
        }

        $step = $notes->frameSeconds;
        $begin = (int) ceil(round($from / $step, 9));
        $limit = (int) floor(round($until / $step, 9));
        $peaks = [];
        foreach ($levels->between($from, $until) as $sample) {
            $frame = (int) floor(round($sample['time'] / $step, 9));
            if ($frame < $begin || $frame >= $limit) {
                continue;
            }
            $peaks[$frame] = max($peaks[$frame] ?? -INF, $sample['rms']);
        }

        $first = $last = null;
        $notesByFrame = [];
        $speech = [];
        $issues = [];
        $weak = [];
        $barrier = false;
        $multiple = false;
        for ($frame = $begin; $frame < $limit; $frame++) {
            $time = $frame * $step;
            $window = $timeline->windowAt($time);
            if (! isset($peaks[$frame]) || $window === null) {
                $issues[$frame] = 'incomplete_coverage';

                continue;
            }
            $scores = $timeline->windows[$window];
            $mixed = $scores['speech'] >= AudioTimeline::SPEECH_CUTOFF;
            if ($mixed) {
                $speech[$frame] = true;
            }
            $heard = $notes->shareHeard($time, $time + $step) > 0.0;
            if ($peaks[$frame] <= DeadFeedInsideSection::DROPOUT_LEVEL_DB || ! is_finite($peaks[$frame])) {
                $issues[$frame] = 'dropout';
            }
            if ($scores['music'] < AudioTimeline::MUSIC_CUTOFF) {
                if ($heard) {
                    $weak[] = $frame;
                }
                if ($mixed && $first !== null) {
                    $barrier = true;
                }

                continue;
            }
            if (! $heard) {
                continue;
            }
            $multiple = $multiple || $barrier;
            $first ??= $frame;
            $last = $frame;
            $notesByFrame[$frame] = true;
        }
        if ($first === null) {
            return self::hold($issues === [] ? ($weak !== [] ? 'conflicting_music' : 'no_notes') : reset($issues));
        }

        $left = self::quiet($peaks, $speech, $issues, $first, -1, $levels->threshold);
        $right = self::quiet($peaks, $speech, $issues, $last, 1, $levels->threshold);
        // A low music score can hide the greater part of the song (962 §923).
        if ($weak !== [] && $weak[0] < $first) {
            $left = ['status' => 'conflicting_music'];
        }
        if ($weak !== [] && $weak[array_key_last($weak)] > $last) {
            $right = ['status' => 'conflicting_music'];
        }
        // Pitch can persist through the dip before the next speaker. Require
        // quiet near the decoded onset and a fresh rise in the spoken line.
        if ($mixedSpeech && $right['status'] === 'unconfirmed_gap') {
            $gap = $levels->firstQuiet(max($last * $step, $until - SoundLevels::SONG_END_QUIET_SECONDS),
                $until + SoundLevels::SONG_END_SILENCE_TAIL, SoundLevels::SONG_END_QUIET_SECONDS);
            if ($gap !== null && ! array_any($levels->between($gap['start'], $gap['end']),
                static fn (array $sample): bool => $levels->isDeadFeed($sample['rms']))
                && array_any($levels->between($gap['end'], $gap['end'] + SoundLevels::SONG_END_SILENCE_SECONDS),
                    static fn (array $sample): bool => $sample['rms'] >= $levels->threshold + SoundLevels::ONSET_HEARD_ABOVE)) {
                $right = ['status' => 'observed', 'inner' => (int) ceil(round($gap['start'] / $step, 9)), 'outer' => (int) floor(round($gap['end'] / $step, 9)) - 1];
            }
        }
        $status = $multiple ? 'ambiguous_songs' : 'observed';
        foreach ($issues as $frame => $issue) {
            if ($frame < $first || $frame > $last) {
                continue;
            }
            // A single low reading in a rest is not loss of a note.
            if ($issue === 'dropout' && is_finite($peaks[$frame]) && ! isset($notesByFrame[$frame])
                && ! isset($issues[$frame - 1]) && ! isset($issues[$frame + 1])) {
                continue;
            }
            $status = $issue;
            break;
        }
        if ($status === 'observed') {
            foreach ([$left, $right] as $edge) {
                if ($edge['status'] !== 'observed') {
                    $status = $edge['status'];
                    break;
                }
            }
        }

        return [
            'status' => $status,
            'start_status' => $left['status'],
            'end_status' => $right['status'],
            'first' => $first * $step,
            'last' => $last * $step,
            'attack' => isset($left['inner']) ? ($left['inner'] + 1) * $step : null,
            'decay' => isset($right['inner']) ? $right['inner'] * $step : null,
            'safe_from' => isset($left['outer']) ? $left['outer'] * $step : null,
            'safe_until' => isset($right['outer']) ? ($right['outer'] + 1) * $step : null,
        ];
    }

    /** @return Trace */
    private static function hold(string $reason): array
    {
        return ['status' => $reason, 'start_status' => $reason, 'end_status' => $reason, ...self::HOLD];
    }

    /**
     * @param  Trace  $trace
     * @return array{start: float, end: float, fade: float}|null
     */
    public static function edit(array $trace, float $lead, float $tail, float $fade, ?float $fixedStart = null): ?array
    {
        if (($fixedStart === null && ($trace['status'] !== 'observed' || $trace['attack'] === null || $trace['safe_from'] === null))
            || $trace['end_status'] !== 'observed' || $trace['decay'] === null || $trace['safe_until'] === null || min($lead, $tail, $fade) < 0) {
            return null;
        }
        $end = min($trace['safe_until'], $trace['decay'] + $tail);

        return [
            'start' => $fixedStart ?? max($trace['safe_from'], $trace['attack'] - $lead),
            'end' => $end,
            'fade' => min($fade, $end - $trace['decay']),
        ];
    }

    /**
     * Follow a note to the first local minimum below the recording's threshold.
     * A competing speech window, missing frame or dead feed cannot supply a gap.
     *
     * @param  array<int, float>  $peaks
     * @param  array<int, true>  $speech
     * @param  array<int, string>  $issues
     * @return array{status: string, inner?: int, outer?: int}
     */
    private static function quiet(array $peaks, array $speech, array $issues, int $note, int $direction, float $threshold): array
    {
        for ($frame = $note; isset($peaks[$frame]) || isset($issues[$frame]); $frame += $direction) {
            if (isset($issues[$frame])) {
                return ['status' => $issues[$frame]];
            }
            if (isset($speech[$frame])) {
                return ['status' => 'possible_speech'];
            }
            $next = $frame + $direction;
            if ($frame === $note || ! isset($peaks[$next]) || isset($issues[$next]) || $peaks[$frame] >= $threshold
                || $peaks[$frame] >= $peaks[$note] || $peaks[$next] < $peaks[$frame]) {
                continue;
            }
            $inner = $frame;
            while (isset($peaks[$next]) && ! isset($issues[$next]) && ! isset($speech[$next]) && $peaks[$next] <= $peaks[$frame]) {
                $frame = $next;
                $next += $direction;
            }

            return ['status' => 'observed', 'inner' => $inner, 'outer' => $frame];
        }

        return ['status' => 'unconfirmed_gap'];
    }
}
