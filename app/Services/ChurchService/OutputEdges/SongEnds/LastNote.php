<?php

declare(strict_types=1);

namespace App\Services\ChurchService\OutputEdges\SongEnds;

use App\Services\ChurchService\OutputEdges\EdgeDecision;
use App\Services\ChurchService\OutputEdges\EdgeReason;
use App\Services\ChurchService\OutputEdges\EdgeTimings;
use App\Services\ChurchService\OutputEdges\OutputEdgeEvidence;
use App\Services\ChurchService\SongEndOutro;
use App\Services\ChurchService\SongMusicEdges;
use App\Services\ChurchService\SongTailLastLyric;

/**
 * A song keeps its last note: an end placed while a note is still sounding moves to where the note stops, or to just
 * before someone talks over it (operator, 25 December: "We always want to include the last notes, unless they overlap
 * with speech that we can't remove").
 *
 * The other rules read an end off the words, and a decode stretches the next speaker's first word back over the last
 * chord. So the talking is taken from the separated voice, not from the words. In the finished songs the note and
 * the voice agreed: the note stopped as the voice came up.
 *
 * Talking can also run on from the singing at one level while the note dies away under it, so that no voice comes up
 * (504522's "please remain standing"). Left bare by the note, it is taken out from the cut on, as E29 does.
 */
class LastNote
{
    /** How long a last note may be followed. One still held then is not dying away. */
    private const LONGEST = 30.0;

    /**
     * Someone talking comes up by at least this much from the quietest their track has been, both on its own and
     * against the instruments: a chord coming back lifts the two tracks together, and a voice under the music
     * (460281, 12 dB below it) lifts only one.
     */
    private const VOICE_RISE = 12.0;

    /** The quietest a voice is heard at. */
    private const VOICE_HEARD_DB = -62.0;

    /** A voice at least this loud, and no further below the instruments, is up: heard clear of the music. */
    private const VOICE_UP_DB = -52.0;

    private const VOICE_UP_BELOW_THE_INSTRUMENTS = 8.0;

    /** How long a voice is held to count as one. */
    private const VOICE_HELD = 0.3;

    /** The song ends this far before the talking. */
    private const LEAD = 0.1;

    public function __construct(
        private readonly SongEndOutro $songEndOutro,
        private readonly SongTailLastLyric $songTailLastLyric,
    ) {}

    /**
     * An end put where the sound died away moves only to sound that is heard again after it: a noise gate shut for
     * 0.8 s inside 504642's last chord, while 4783's note holds on below hearing. One with no separated voice to say
     * whether anyone is talking stays until there is.
     *
     * @param  array{start_time: float, end_time: float}  $detected
     * @param  array{start_time: float, end_time: float}  $span
     * @param  list<array<string, mixed>>  $audit
     * @param  string|null  $lyrics  The song's own lyrics, whose words are never taken out (E28)
     * @return array{array{start_time: float, end_time: float}, list<array<string, mixed>>}
     */
    public function keep(OutputEdgeEvidence $evidence, int $index, array $detected, array $span, array $audit, ?string $lyrics = null): array
    {
        $cut = (float) $span['end_time'];
        $entry = array_find($audit, static fn (array $entry): bool => $entry['span_index'] === $index && $entry['edge'] === 'end') ?? [];
        $stops = $evidence->sustainedNotes()?->noteHeldAtStops($cut, $cut + self::LONGEST);
        $stems = $stops === null ? null : $this->stems($evidence, $cut, (float) $detected['end_time'], $entry);

        if ($stems === null) {
            return [$span, $audit];
        }
        $talking = $this->talkingFrom($stems, $cut);
        $end = $stops + SongMusicEdges::TAIL;
        $overTalking = $talking !== null && $talking - self::LEAD < $end;
        $end = round($overTalking ? $talking - self::LEAD : $end, 3);

        if (isset($entry['sound_died_away'])) {
            $end = $this->songEndOutro->whereTheSoundDiesAway($stems, $end, null)['time'] ?? $end;
        }

        if ($end <= $cut) {
            return [$span, $audit];
        }

        $takesOut = $this->voiceUp($stems, $cut, $end)
            && ! $this->songTailLastLyric->heardSinging($evidence, $cut, $end, $lyrics);
        $fade = $overTalking ? EdgeTimings::SONG_END_FADE_MIN : SongMusicEdges::TAIL;

        return [['start_time' => $span['start_time'], 'end_time' => $end], EdgeDecision::amend($audit, $index, 'end', (float) $detected['end_time'], $end, EdgeReason::SongEndLastNote, [
            'song_music_edge' => ['placed_time' => $cut, 'placed_reason' => $entry['reason'] ?? null, 'placed_fade_out' => $entry['fade_out'] ?? null, 'music_time' => $end],
            'last_note' => ['stops' => $stops, 'talking_from' => $talking],
            'fade_out' => $takesOut ? round(min(SongEndOutro::LEAD_IN, $end - $cut), 3) : $fade,
            ...($takesOut ? ['voice_removal' => ['from' => $cut, 'instruments' => $stems['instruments'], 'instruments_start' => $stems['start']]] : []),
        ])];
    }

    /**
     * The separation banked for this end, under whichever cut asked for it; asked for at this one when there is none.
     *
     * @param  array<string, mixed>  $entry
     * @return array{start: float, frame_seconds: float, voice_db: list<float>, instruments_db: list<float>, instruments: array{disk: string, path: string}, ...}|null
     */
    private function stems(OutputEdgeEvidence $evidence, float $cut, float $detected, array $entry): ?array
    {
        $banked = $evidence->unasked(static fn (): ?array => $evidence->stems($cut, $detected));

        return $banked ?? $evidence->stems($cut);
    }

    /**
     * When someone starts talking after a cut, by the separated voice; the cut itself where a voice is already up,
     * since nothing then tells a sung word from a spoken one (336013).
     *
     * @param  array{start: float, frame_seconds: float, voice_db: list<float>, instruments_db: list<float>, instruments: array{disk: string, path: string}, ...}  $stems
     */
    private function talkingFrom(array $stems, float $cut): ?float
    {
        [$voice, $instruments, $step] = [$stems['voice_db'], $stems['instruments_db'], $stems['frame_seconds']];
        $held = max(1, (int) round(self::VOICE_HELD / $step));
        $first = max(0, (int) round(($cut - $stems['start']) / $step));
        $before = array_filter(range(max(0, $first - $held), $first), static fn (int $frame): bool => isset($voice[$frame], $instruments[$frame]));

        if ($before === [] || array_all($before, fn (int $frame): bool => $this->isUp($stems, $frame))) {
            return $cut;
        }
        $quietest = min(array_map(static fn (int $frame): float => $voice[$frame], $before));
        $furthestBelow = min(array_map(static fn (int $frame): float => $voice[$frame] - $instruments[$frame], $before));
        $up = 0;

        for ($frame = $first; isset($voice[$frame], $instruments[$frame]); $frame++) {
            $below = $voice[$frame] - $instruments[$frame];
            $up = $voice[$frame] >= max(self::VOICE_HEARD_DB, $quietest + self::VOICE_RISE) && $below >= $furthestBelow + self::VOICE_RISE ? $up + 1 : 0;

            if ($up >= $held) {
                return $stems['start'] + ($frame - $held + 1) * $step;
            }
            if ($up === 0) {
                [$quietest, $furthestBelow] = [min($quietest, $voice[$frame]), min($furthestBelow, $below)];
            }
        }

        return null;
    }

    /**
     * Whether a voice is heard clear of the music for long enough between two times.
     *
     * @param  array{start: float, frame_seconds: float, voice_db: list<float>, instruments_db: list<float>, ...}  $stems
     */
    private function voiceUp(array $stems, float $from, float $to): bool
    {
        [$start, $step] = [$stems['start'], $stems['frame_seconds']];
        $held = max(1, (int) round(self::VOICE_HELD / $step));
        $up = 0;

        for ($frame = max(0, (int) round(($from - $start) / $step)); $frame < (int) round(($to - $start) / $step); $frame++) {
            $up = $this->isUp($stems, $frame) ? $up + 1 : 0;

            if ($up >= $held) {
                return true;
            }
        }

        return false;
    }

    /** @param  array{voice_db: list<float>, instruments_db: list<float>, ...}  $stems */
    private function isUp(array $stems, int $frame): bool
    {
        return isset($stems['voice_db'][$frame], $stems['instruments_db'][$frame])
            && $stems['voice_db'][$frame] >= max(self::VOICE_UP_DB, $stems['instruments_db'][$frame] - self::VOICE_UP_BELOW_THE_INSTRUMENTS);
    }
}
