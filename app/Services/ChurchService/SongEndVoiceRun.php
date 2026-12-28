<?php

declare(strict_types=1);

namespace App\Services\ChurchService;

/** One uninterrupted return of voice on the separated track. The frame before it must be observed quiet. */
final readonly class SongEndVoiceRun
{
    /** The same measured voice floor as E38 in SongEndOutro. */
    private const QUIET_DB = -60.0;

    private function __construct(public float $start, public float $end) {}

    /** @param list<float> $voice */
    public static function active(array $voice, int $index): bool
    {
        return isset($voice[$index]) && $voice[$index] > self::QUIET_DB;
    }

    /** @param array{start: float, frame_seconds: float, voice_db: list<float>, ...} $stems */
    public static function at(array $stems, int $index): ?self
    {
        $voice = $stems['voice_db'];
        if (! self::active($voice, $index)) {
            return null;
        }
        $first = $index;
        while (self::active($voice, $first - 1)) {
            $first--;
        }
        if ($first === 0) {
            return null;
        }
        $end = $index + 1;
        while (self::active($voice, $end)) {
            $end++;
        }

        return new self(round($stems['start'] + $first * $stems['frame_seconds'], 3),
            $stems['start'] + $end * $stems['frame_seconds']);
    }

    /**
     * The run taken back over the voice just before it, where the quiet between them is too short to be a pause: "please
     * sit down" drops out for a tenth of a second inside itself (3222). Null where there is a pause, or no voice before.
     *
     * @param  array{start: float, frame_seconds: float, voice_db: list<float>, ...}  $stems
     */
    public function joinedToTheVoiceBefore(array $stems): ?self
    {
        $first = (int) round(($this->start - $stems['start']) / $stems['frame_seconds']);
        $pause = (int) round(SongEndOutro::PAUSE_SECONDS / $stems['frame_seconds']);
        for ($index = $first - 1; $first - $index <= $pause; $index--) {
            if (self::active($stems['voice_db'], $index)) {
                $before = self::at($stems, $index);

                return $before === null ? null : new self($before->start, $this->end);
            }
        }

        return null;
    }

    /**
     * The loudest the voice gets before a time.
     *
     * @param  array{start: float, frame_seconds: float, voice_db: list<float>, ...}  $stems
     */
    public function loudest(array $stems, float $until): float
    {
        $first = (int) round(($this->start - $stems['start']) / $stems['frame_seconds']);
        $frames = max(1, (int) round(($until - $this->start) / $stems['frame_seconds']));

        return max([-INF, ...array_slice($stems['voice_db'], $first, $frames)]);
    }

    /**
     * A later speaker can dominate one classifier window. Require consistent support
     * across the whole interval, and some speech in it: over a wordless outro both scores are next to nothing (2639).
     *
     * @param  list<array{start: float, end: float, music: float, speech: float, singing: float, choir?: float}>  $windows
     */
    public function speechConflict(array $windows, float $until): ?string
    {
        $covered = $this->start;
        $speech = 0.0;
        foreach ($windows as $window) {
            if ($window['end'] <= $covered || $window['start'] >= $until) {
                continue;
            }
            if ($window['start'] > $covered + 1e-6 || ! isset($window['choir'])) {
                return 'missing_classifier';
            }
            if ($window['speech'] <= max($window['singing'], $window['choir'])) {
                return 'conflicting_classifier';
            }
            $covered = $window['end'];
            $speech = max($speech, $window['speech']);
        }

        return match (true) {
            $covered < $until - 1e-6 => 'missing_classifier',
            $speech < SongMusicEdges::NO_SPEECH => 'no_speech',
            default => null,
        };
    }
}
