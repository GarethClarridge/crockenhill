<?php

declare(strict_types=1);

namespace App\Services\ChurchService\OutputEdges\WordEdges;

use App\Services\ChurchService\OutputEdges\EdgeTimings;
use App\Services\ChurchService\OutputEdges\OutputEdgeEvidence;
use App\Services\ChurchService\OutputEdges\SoundLevels;

/** A start that waits for a word the cut dropped to stop sounding. */
class DroppedWords
{
    /**
     * A song start after a dropped sentence, moved off the decoded end of its last word while that word
     * still sounds: decoded word ends run early, and 1023 §1361 opened on the tail of "again" (operator,
     * 10-27). The start goes to the first quiet that begins within {@see EdgeTimings::DROPPED_WORD_REACH},
     * never past the next decoded word; a quiet word end, or sound that runs on, leaves it where it is.
     *
     * @param  array{time: float, chosen_pause: array{start: float, end: float}, word_before: array{start: float, end: float, word: string}|null, word_after: array{start: float, end: float, word: string}|null}  $decision
     * @return array{time: float, chosen_pause: array{start: float, end: float}, word_before: array{start: float, end: float, word: string}|null, word_after: array{start: float, end: float, word: string}|null}
     */
    public function afterDroppedWordSounds(array $decision, ?SoundLevels $levels): array
    {
        return [...$decision, 'time' => $this->soundStopsAfter($levels, $decision['time'], $decision['chosen_pause']['end'], SoundLevels::SONG_END_QUIET_SECONDS)];
    }

    /**
     * Where the sound up at a word's decoded end first stops for $quietSeconds, within {@see EdgeTimings::DROPPED_WORD_REACH}
     * and before $until; the decoded end itself where it is already quiet there, or no such quiet is found.
     */
    private function soundStopsAfter(?SoundLevels $levels, float $end, float $until, float $quietSeconds): float
    {
        $nearest = null;
        foreach ($levels->samples ?? [] as $sample) {
            if ($nearest === null || abs($sample['time'] - $end) < abs($nearest['time'] - $end)) {
                $nearest = $sample;
            }
        }

        if ($levels === null || $nearest === null || $nearest['rms'] < $levels->threshold) {
            return $end;
        }

        return $levels->firstQuiet($end, min($until, $end + EdgeTimings::DROPPED_WORD_REACH), $quietSeconds)['start'] ?? $end;
    }

    /**
     * A spoken start placed on the decoded end of the word it drops waits for that word to stop sounding, as a
     * song start does ({@see self::afterDroppedWordSounds()}): 1244's sermon opened on the "-ing" of "this
     * morning.", 1011's on the "-ter" of "Peter?" (operator, 2026-12-22: "Fix this kind before publishing"). Only where
     * the decode heard a pause after the word. With none, the sound at the cut may be the start's own first word
     * (18433's "Will | you"), and the start stays.
     *
     * @param  array<string, mixed>  $decision
     * @return array<string, mixed>
     */
    public function afterDroppedWordBeforeSpeech(OutputEdgeEvidence $evidence, array $decision): array
    {
        $word = $decision['word_before'] ?? null;
        $pause = $decision['chosen_pause'] ?? null;
        $time = (float) $decision['time'];
        if (! is_array($word) || ! is_array($pause) || abs($time - (float) $word['end']) > 0.001
            || (float) $pause['end'] - $time < EdgeTimings::OBSERVED_GAP - 0.001) {
            return $decision;
        }

        $waited = $this->soundStopsAfter($evidence->levels(), $time, (float) $pause['end'], EdgeTimings::DROPPED_WORD_QUIET);

        return $waited === $time ? $decision : [...$decision, 'time' => $waited, 'waited_from' => $time];
    }
}
