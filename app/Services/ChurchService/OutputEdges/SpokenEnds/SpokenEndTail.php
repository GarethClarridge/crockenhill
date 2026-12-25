<?php

declare(strict_types=1);

namespace App\Services\ChurchService\OutputEdges\SpokenEnds;

use App\Services\ChurchService\OutputEdges\EdgeTimings;
use App\Services\ChurchService\OutputEdges\SoundLevels;

/** What a spoken end keeps after its last word. */
class SpokenEndTail
{
    /**
     * A spoken end beside a song, moved off the decoded end of its last word into the pause after
     * it: decoded word ends run early (1028's "nine" clipped at "49"'s end).
     *
     * @param  array<string, mixed>  $decision
     * @return array<string, mixed>
     */
    public function besideASong(array $decision): array
    {
        $pause = $decision['chosen_pause'] ?? null;

        if (! is_array($pause) || abs($decision['time'] - $pause['start']) > 0.001) {
            return $decision;
        }

        return [...$decision, 'time' => $pause['start'] + min(SoundLevels::SONG_END_SILENCE_TAIL, ($pause['end'] - $pause['start']) / 2)];
    }

    /**
     * A spoken end at least {@see EdgeTimings::SPOKEN_END_TAIL} past its last word's decoded end, never
     * past the middle of the pause after it: the word sounds on after its decoded end.
     *
     * @param  array<string, mixed>  $decision
     * @return array<string, mixed>
     */
    public function after(array $decision): array
    {
        $pause = $decision['chosen_pause'] ?? null;
        $word = $decision['word_before'] ?? null;

        if (! is_array($pause) || ! is_array($word)) {
            return $decision;
        }

        $from = max((float) $word['end'], (float) $pause['start']);
        $tail = min(EdgeTimings::SPOKEN_END_TAIL, max(0.0, ((float) $pause['end'] - $from) / 2));

        return [...$decision, 'time' => max((float) $decision['time'], $from + $tail)];
    }
}
