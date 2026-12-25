<?php

declare(strict_types=1);

namespace App\Services\Media\Audio;

/**
 * How much of a recording's sound is held notes, every tenth of a second
 * (`scripts/measure_sustained_notes.py`). Instruments and singing hold notes; speech glides and room
 * noise has none, so this tells when music stops or starts inside one of {@see AudioTimeline}'s
 * 5 s windows, however noisy the room. Mains or equipment hum is held too, but never changes, so
 * sound that stays that steady is not heard as music.
 */
final class SustainedNotesTrack
{
    /** The share of the sound, in percent, that reads as music. 10 found every ending heard on 23 December; 15 lost two. */
    private const float HEARD = 10.0;

    /** The frames either side a reading is steadied over: a median of five. */
    private const int STEADIED_BY = 2;

    /** A silence between notes longer than this ends the music. */
    private const float LONGEST_REST = 1.0;

    /** A gap in one note longer than this ends it: talking breaks a held note within it, and a chord dying away does not. */
    private const float LONGEST_BREAK = 0.3;

    /** Hum is recognised over this long: a last chord can hold still for a second or two. */
    private const float HUM_SECONDS = 5.0;

    /**
     * Sound is hum when its readings spread (10th to 90th percentile) over less than this share of their middle one.
     * None of 22,254 windows of music inside 997 finished songs was this steady (the least was 0.41); the hum
     * before 4315 and 3451 reads 0.3.
     */
    private const float HUM_SPREAD = 0.4;

    /** @var array<int, float> The most a reading in the stretch opening at a frame can be and still be hum; 0 where the stretch is not */
    private array $hum = [];

    /**
     * @param  list<float>  $notes
     */
    public function __construct(
        public readonly float $frameSeconds,
        public readonly float $audioSeconds,
        private readonly array $notes,
    ) {}

    /**
     * @param  array<mixed>  $payload
     */
    public static function fromArray(array $payload): ?self
    {
        $frame = $payload['frame_seconds'] ?? null;
        $seconds = $payload['audio_seconds'] ?? null;
        $notes = $payload['notes'] ?? null;

        if (! is_numeric($frame) || (float) $frame <= 0.0 || ! is_numeric($seconds) || (float) $seconds <= 0.0
            || ! is_array($notes) || $notes === [] || ! array_all($notes, static fn (mixed $value): bool => is_numeric($value))) {
            return null;
        }

        return new self((float) $frame, (float) $seconds, array_map(floatval(...), array_values($notes)));
    }

    /**
     * Where the music playing around a time stops, looking no later than `$until`; null when none is heard.
     */
    public function musicStopsAfter(float $from, float $until): ?float
    {
        return $this->follow($from, $until, 1);
    }

    /**
     * Where the note sounding at a time stops; null when none is sounding there, or it is still held at `$until`.
     */
    public function noteHeldAtStops(float $time, float $until): ?float
    {
        $stops = $this->follow($time - self::LONGEST_BREAK, $until, 1, self::LONGEST_BREAK);

        return $stops === null || $stops <= $time || $stops >= $until - self::LONGEST_BREAK ? null : $stops;
    }

    /**
     * Where the music playing around a time began, looking no earlier than `$until`; null when none is heard.
     * Straight after hum it began where the hum ends: a first chord takes a moment to read as held notes.
     */
    public function musicStartsBefore(float $from, float $until): ?float
    {
        $begins = $this->follow($from, $until, -1);

        if ($begins === null) {
            return null;
        }
        $first = (int) round($begins / $this->frameSeconds);

        for ($frame = $first - 1; $frame >= $first - (int) round(self::LONGEST_REST / $this->frameSeconds) && $frame * $this->frameSeconds >= $until; $frame--) {
            if ($this->isHum($frame)) {
                return ($frame + 1) * $this->frameSeconds;
            }
        }

        return $begins;
    }

    /**
     * How much of a stretch the music is heard for, from 0 to 1.
     */
    public function shareHeard(float $from, float $until): float
    {
        $heard = 0;
        $frames = 0;
        $limit = min(count($this->notes), (int) round($until / $this->frameSeconds));

        for ($frame = max(0, (int) round($from / $this->frameSeconds)); $frame < $limit; $frame++) {
            $frames++;
            $heard += $this->isHeard($frame) ? 1 : 0;
        }

        return $frames === 0 ? 0.0 : $heard / $frames;
    }

    private function follow(float $from, float $until, int $step, ?float $longestRest = null): ?float
    {
        $last = null;
        $rest = 0;
        $limit = (int) round($until / $this->frameSeconds);

        for ($frame = (int) round($from / $this->frameSeconds); isset($this->notes[$frame]) && ($limit - $frame) * $step >= 0; $frame += $step) {
            if ($this->isHeard($frame)) {
                $last = $frame;
                $rest = 0;
            } elseif (++$rest * $this->frameSeconds > ($longestRest ?? self::LONGEST_REST) + 0.001 && ($last !== null || $longestRest !== null)) {
                break;
            }
        }

        return $last === null ? null : $last * $this->frameSeconds;
    }

    private function isHeard(int $frame): bool
    {
        $around = [];

        for ($offset = -self::STEADIED_BY; $offset <= self::STEADIED_BY; $offset++) {
            $around[] = $this->notes[max(0, min(count($this->notes) - 1, $frame + $offset))];
        }
        sort($around);

        return $around[self::STEADIED_BY] >= self::HEARD && ! $this->isHum($frame);
    }

    /** Whether some whole stretch of {@see HUM_SECONDS} around this frame is hum, and its reading no higher than the hum's. */
    private function isHum(int $frame): bool
    {
        $length = (int) round(self::HUM_SECONDS / $this->frameSeconds);

        for ($first = max(0, $frame - $length + 1); $first <= min($frame, count($this->notes) - $length); $first++) {
            if (($this->notes[$frame] ?? INF) <= ($this->hum[$first] ??= $this->mostTheHumReads($first, $length))) {
                return true;
            }
        }

        return false;
    }

    private function mostTheHumReads(int $first, int $length): float
    {
        $readings = array_slice($this->notes, $first, $length);
        sort($readings);
        $middle = $readings[intdiv($length, 2)];
        $spread = $readings[(int) ($length * 0.9)] - $readings[(int) ($length * 0.1)];

        // A chord coming in drops the reading to nothing for a moment, so a stretch holding a drop is not all hum.
        return $spread < self::HUM_SPREAD * $middle && $readings[0] > $middle / 4 ? $middle * (1 + self::HUM_SPREAD) : 0.0;
    }
}
