<?php

declare(strict_types=1);

namespace App\Services\ChurchService\OutputEdges\SpokenEnds;

use App\Services\ChurchService\OutputEdges\EdgeTimings;
use App\Services\ChurchService\OutputEdges\SoundLevels;

/** An end kept before a word that another decode heard earlier. */
class WordHeardElsewhere
{
    /**
     * Seconds after the last kept word's decoded end within which another decode's word with the same
     * text can start and be that word heard again, not the next one. 1070's Amen sounds 1628.7–1629.35;
     * two decodes heard it, 1628.78–1629.04 and 1629.07–1629.24 (operator 10-30: "B clips the
     * preachers amen").
     */
    private const SAME_WORD_GAP = 0.1;

    public function __construct(
        private readonly SpokenEndTail $spokenEndTail,
    ) {}

    /**
     * A spoken end's tail stops where another decode of the recording heard the next word begin: the
     * pause one window's decode shows can be a dropout that lost the words. 1108's sermon ended
     * inside "Let" of "Let's stand to sing." (4119.76): its window's decode heard nothing after
     * "true." (4119.46), while the decodes either side heard "Let" at 4119.58 (operator listening,
     * 2026-10-18). Never before the last kept word's decoded end; smeared words time nothing. Another
     * decode's copy of the last kept word, with no quiet between them, is that word: its end carries the
     * tail on, and it is never the next word (1070, {@see self::SAME_WORD_GAP}, {@see SoundLevels::SAME_WORD_QUIET}).
     *
     * @param  array<string, mixed>  $decision
     * @param  list<array{start: float, end: float, word: string}>  $heardWords
     * @return array<string, mixed>
     */
    public function before(array $decision, array $heardWords, ?SoundLevels $levels): array
    {
        $word = $decision['word_before'] ?? null;
        if (! is_array($word)) {
            return $decision;
        }

        $text = static fn (array $heard): string => mb_strtolower((string) preg_replace('/[^\p{L}\p{N}]+/u', '', $heard['word']));
        $copies = $levels === null ? [] : array_filter($heardWords, fn (array $heard): bool => $heard['end'] - $heard['start'] <= EdgeTimings::ANCHOR_REACH
            && $heard['start'] > (float) $word['start'] + 0.001
            && $heard['start'] <= (float) $word['end'] + self::SAME_WORD_GAP && $text($heard) !== '' && $text($heard) === $text($word)
            && ! $levels->quietBetween((float) $word['start'], (float) $heard['end']));
        if ($copies !== []) {
            $word = [...$word, 'end' => max((float) $word['end'], ...array_column($copies, 'end'))];
            $decision = [...$decision, 'word_before' => $word, 'last_word_heard_again_until' => $word['end']];
            if (is_array($decision['chosen_pause'] ?? null)) {
                $decision['chosen_pause']['start'] = max((float) $decision['chosen_pause']['start'], (float) $word['end']);
            }
            $decision = $this->spokenEndTail->after($decision);
        }
        if ($decision['time'] <= (float) $word['end'] + 0.001) {
            return $decision;
        }

        $starts = array_column(array_filter($heardWords, static fn (array $heard): bool => $heard['end'] - $heard['start'] <= EdgeTimings::ANCHOR_REACH
            && $heard['start'] > (float) $word['end'] + 0.001 && $heard['start'] < $decision['time'] - 0.001), 'start');

        return $starts === [] ? $decision : [...$decision, 'time' => min($starts), 'next_word_heard_at' => min($starts)];
    }
}
