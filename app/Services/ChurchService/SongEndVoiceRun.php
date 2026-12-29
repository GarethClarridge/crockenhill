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
     * The voice before this one, however long the rest between them.
     *
     * @param  array{start: float, frame_seconds: float, voice_db: list<float>, ...}  $stems
     */
    public function before(array $stems): ?self
    {
        $index = (int) round(($this->start - $stems['start']) / $stems['frame_seconds']) - 1;
        while ($index >= 0 && ! self::active($stems['voice_db'], $index)) {
            $index--;
        }

        return self::at($stems, $index);
    }

    /** This voice to the end of a later one, with whatever rests lie between. */
    public function through(self $later): self
    {
        return new self($this->start, $later->end);
    }

    /** This voice from a later moment in it, to its end or an earlier one. */
    public function from(float $start, float $until = INF): self
    {
        return new self($start, min($until, $this->end));
    }

    /**
     * This voice from its quietest moment between two times, the last of them where several are as quiet.
     *
     * @param  array{start: float, frame_seconds: float, voice_db: list<float>, ...}  $stems
     */
    public function quietestStart(array $stems, float $after, float $until): self
    {
        $first = max(0, (int) round((max($after, $this->start) - $stems['start']) / $stems['frame_seconds']));
        $levels = array_slice($stems['voice_db'], $first, max(1, (int) round(($until - $stems['start']) / $stems['frame_seconds']) - $first));
        $quietest = 0;
        foreach ($levels as $index => $level) {
            $quietest = $level <= $levels[$quietest] ? $index : $quietest;
        }

        return $this->from(round($stems['start'] + ($first + $quietest) * $stems['frame_seconds'], 3));
    }

    /**
     * The loudest the voice gets before a time.
     *
     * @param  array{start: float, frame_seconds: float, voice_db: list<float>, ...}  $stems
     */
    public function loudest(array $stems, float $until): float
    {
        return self::loudestBetween($stems, $this->start, $until);
    }

    /** @param  array{start: float, frame_seconds: float, voice_db: list<float>, ...}  $stems */
    private static function loudestBetween(array $stems, float $from, float $until): float
    {
        $first = max(0, (int) round(($from - $stems['start']) / $stems['frame_seconds']));
        $frames = max(1, (int) round(($until - $from) / $stems['frame_seconds']));

        return max([-INF, ...array_slice($stems['voice_db'], $first, $frames)]);
    }

    /**
     * Whether the talking heard after the window this voice starts in began in it. A window that holds the end of the
     * singing too reads as singing, so the level tells them apart: this voice belongs with the one it is nearer to
     * (3153, 3962, 4616). In a window with no voice before it, it is talking where it carries on into the talking.
     *
     * @param  array{start: float, frame_seconds: float, voice_db: list<float>, ...}  $stems
     * @param  list<array{start: float, end: float, music: float, speech: float, singing: float, choir?: float}>  $windows
     */
    public function talksOutOfTheSingingsWindow(array $stems, array $windows, float $until): bool
    {
        $shared = array_find($windows, fn (array $window): bool => $window['start'] <= $this->start && $this->start < $window['end']);
        if ($shared === null || $shared['end'] >= $until || $shared['start'] < $stems['start']
            || ! new self($shared['end'], $until)->isTalkingThroughout($windows)) {
            return false;
        }
        $voice = $this->loudest($stems, min($this->end, $shared['end']));
        $singing = self::loudestBetween($stems, $shared['start'], $this->start);
        if ($singing <= self::QUIET_DB) {
            return $this->end > $shared['end'] + 1e-6 && $shared['speech'] > max($shared['singing'], $shared['choir'] ?? INF);
        }

        return $voice < $singing && abs($voice - self::loudestBetween($stems, $shared['end'], $until)) < $singing - $voice;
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

    /** @param  list<array{start: float, end: float, music: float, speech: float, singing: float, choir?: float}>  $windows */
    public function isTalkingThroughout(array $windows): bool
    {
        return $this->speechConflict($windows, $this->end) === null && ! $this->soundsWithoutSpeech($windows);
    }

    /**
     * Whether a window this voice sounds in holds no speech: faint voice is left on the separated track through a
     * wordless outro (164710, 176126).
     *
     * @param  list<array{start: float, end: float, speech: float, ...}>  $windows
     */
    public function soundsWithoutSpeech(array $windows): bool
    {
        return array_any($windows, fn (array $window): bool => $window['start'] < $this->end && $window['end'] > $this->start && $window['speech'] < SongMusicEdges::NO_SPEECH);
    }
}
