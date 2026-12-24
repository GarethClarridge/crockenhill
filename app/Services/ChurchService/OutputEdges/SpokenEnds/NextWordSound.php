<?php

declare(strict_types=1);

namespace App\Services\ChurchService\OutputEdges\SpokenEnds;

use App\Services\ChurchService\OutputEdges\SoundLevels;

/** An end moved back into the quiet before the next word's sound. */
class NextWordSound
{
    /**
     * An end placed on the next word's decoded onset (another decode's next word, the next line's
     * heard first word, or the far side of its pause) ends in the quiet before that word's sound,
     * when the levels show one: the sound already up at the cut, and a point within
     * {@see SoundLevels::ONSET_DIP_REACH} before it at least {@see SoundLevels::ONSET_DIP_DECIBELS} under the
     * loudest there. 1288's sermon ended on the decoded start of "So let's sing…" (3755.31) with
     * "So" sounding from 3755.26; it ends in the quiet at 3755.19, after the congregation's Amen
     * (operator 10-29: "It's not the second Amen that's the problem"; heard with 928, 1340 and 1303,
     * "significantly better"). Never before the last kept word's decoded end.
     *
     * @param  array<string, mixed>  $decision
     * @return array<string, mixed>
     */
    public function before(array $decision, ?SoundLevels $levels): array
    {
        $time = (float) $decision['time'];
        $onOnset = static fn (string $key): bool => isset($decision[$key]) && abs((float) $decision[$key] - $time) <= 0.001;
        $nextWord = $decision['word_after'] ?? null;
        $placedOnOnset = $onOnset('next_word_heard_at')
            || ($onOnset('next_line_bound') && ! $onOnset('next_line_starts_at'))
            || (is_array($nextWord) && abs((float) $nextWord['start'] - $time) <= 0.001);
        if ($levels === null || ! $placedOnOnset) {
            return $decision;
        }

        $lastWord = $decision['word_before'] ?? null;
        $from = max($time - SoundLevels::ONSET_DIP_REACH, is_array($lastWord) ? (float) $lastWord['end'] : -INF);
        $beside = array_values(array_filter($levels->samples, static fn (array $sample): bool => $sample['time'] >= $from - 0.001 && $sample['time'] <= $time + 0.001));
        $rms = static fn (array $sample): float => is_finite($sample['rms']) ? $sample['rms'] : -999.0;
        if ($beside === [] || $rms(end($beside)) < $levels->threshold + SoundLevels::ONSET_HEARD_ABOVE) {
            return $decision;
        }

        $quietest = array_reduce($beside, static fn (array $carry, array $sample): array => $rms($sample) < $rms($carry) ? $sample : $carry, $beside[0]);
        if (max(array_map($rms, $beside)) - $rms($quietest) < SoundLevels::ONSET_DIP_DECIBELS) {
            return $decision;
        }

        return [...$decision, 'time' => (float) $quietest['time'], 'before_next_word_sound' => ['placed_time' => $time, 'quiet_rms' => $rms($quietest)]];
    }
}
