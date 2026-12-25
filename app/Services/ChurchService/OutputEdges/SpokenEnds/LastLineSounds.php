<?php

declare(strict_types=1);

namespace App\Services\ChurchService\OutputEdges\SpokenEnds;

use App\Services\ChurchService\OutputEdges\EdgeTimings;
use App\Services\ChurchService\OutputEdges\SoundLevels;
use App\Services\ChurchService\TranscriptCueEvidence;

/** A spoken end with no decoded words, held until its last line has stopped sounding. */
class LastLineSounds
{
    public function __construct(
        private readonly LastWordSounds $lastWordSounds,
    ) {}

    /**
     * A spoken end no decode places: its line's end and tail room, then on to where the last word stops sounding, as an end
     * placed by words does (1049's reading ended inside "reconciliation", its line's end 0.2 s before the word stopped).
     *
     * @param  list<array{start: float, end: float, text: string}>  $cues
     * @return array{time: float, after_last_word_sound?: array<string, mixed>}
     */
    public function after(array $cues, float $time, ?SoundLevels $levels): array
    {
        $time = $this->withTailAfterItsLine($cues, $time, $levels);
        $followed = $this->lastWordSounds->after(['time' => $time, 'word_before' => ['end' => $time]], $levels);

        return isset($followed['after_last_word_sound']) ? ['time' => $followed['time'], 'after_last_word_sound' => $followed['after_last_word_sound']] : ['time' => $time];
    }

    /**
     * A spoken end no decode places keeps the tail room every spoken end does after its last line ({@see EdgeTimings::SPOKEN_END_TAIL},
     * at most half the pause before the next line; register E8).
     *
     * @param  list<array{start: float, end: float, text: string}>  $cues
     */
    private function withTailAfterItsLine(array $cues, float $time, ?SoundLevels $levels): float
    {
        $lines = array_filter($cues, static fn (array $cue): bool => TranscriptCueEvidence::hasWords($cue));
        $ends = array_column(array_filter($lines, static fn (array $cue): bool => $cue['end'] <= $time + 0.001), 'end');
        if ($ends === []) {
            return $time;
        }
        $next = min([INF, ...array_column(array_filter($lines, static fn (array $cue): bool => $cue['end'] > $time + 0.001), 'start')]);

        $end = max($time, max($ends) + min(EdgeTimings::SPOKEN_END_TAIL, max(0.0, ($next - max($ends)) / 2)));

        // Sound up again at the end of the tail is the next voice (1214's second "Amen."): the end is the quietest point before it.
        if ($levels === null || $end <= $time || ($levels->loudestNear($end) ?? -INF) < $levels->threshold) {
            return $end;
        }

        return $levels->quietestBetween($time, $end) ?? $end;
    }
}
