<?php

declare(strict_types=1);

namespace App\Services\ChurchService\OutputEdges\SpokenEnds;

use App\Services\ChurchService\OutputEdges\EdgeTimings;
use App\Services\ChurchService\OutputEdges\SoundLevels;

/** A spoken end held until its last word has stopped sounding. */
class LastWordSounds
{
    /** The stretch before a cut whose loudest sound is the last word's own level. */
    private const LAST_WORD_LEVEL_SECONDS = 0.6;

    /** Kept after the last word's sound has stopped, so its final consonant is whole. */
    private const LAST_WORD_LINGER = 0.05;

    /**
     * A cut this far under its last word's loudest sound is in the word's fade or the room, not inside it. Every clipped
     * end the 22 December audit heard was within 8 dB; ends ruled right on 981, 1142 and 1201 were not, or faded into room noise.
     */
    private const LAST_WORD_FADED = 12.0;

    /** A rise this far off the quietest point after the cut is another voice: the congregation's own "Amen" (948, 1190). */
    private const ANOTHER_VOICE_RISE = 8.0;

    /** One level covers this much sound from its time on, so a level this near before a cut can already hold what follows it. */
    private const LEVEL_FRAME = 0.02;

    /** A gap before another voice is this far under the last word's sound; less is a dip within speech (1320's "morning. And"). */
    private const GAP_BEFORE_ANOTHER_VOICE = 6.0;

    /**
     * A spoken end with its last word still sounding at the cut goes on to where that sound stops. Decodes misplace the
     * words either side: 1105's "Amen" was timed a second before it was said, another decode heard a word at 1279.43
     * inside 998's "follow", and 1028's "Well" was timed on the end of "preparation", 0.8 s before it. A next word timed at
     * the cut is believed when the sound runs on ({@see EdgeTimings::LAST_WORD_REACH}); 1093's "servant. The last hymn"
     * leaves no quiet, and stays. So does a cut already in the quiet, or in a word that has faded. Another voice coming in
     * before the quiet is not the last word: the end goes to the gap before it (register E32, no repeated Amen).
     *
     * @param  array<string, mixed>  $decision
     * @return array<string, mixed>
     */
    public function after(array $decision, ?SoundLevels $levels): array
    {
        $word = $decision['word_before'] ?? null;
        if ($levels === null || ! is_array($word)) {
            return $decision;
        }
        $time = (float) $decision['time'];
        // The word's sound is read up to the cut, never past it: what starts at the cut is the next word. 1371's cut sat in the quiet
        // before "Let's sing", the decode having stretched "fear." over it.
        $before = array_column($levels->between($time - 0.101, $time - self::LEVEL_FRAME), 'rms');
        $recent = array_column($levels->between($time - self::LAST_WORD_LEVEL_SECONDS, $time - self::LEVEL_FRAME), 'rms');
        $at = $before === [] ? null : max($before);
        if ($at === null || $recent === [] || $at < $levels->threshold || $at < max($recent) - self::LAST_WORD_FADED) {
            return $decision;
        }
        // Nor what rises out of a dip just before it: 1287's cut sat 0.03 s inside "So", which another decode had timed late.
        $dip = null;
        foreach ($levels->between($time - EdgeTimings::DROPPED_WORD_QUIET, $time - self::LEVEL_FRAME) as $sample) {
            if ($dip !== null && $sample['rms'] >= $dip + self::ANOTHER_VOICE_RISE) {
                return $decision;
            }
            $dip = min($dip ?? INF, $sample['rms']);
        }

        $next = isset($decision['word_after']['start']) ? (float) $decision['word_after']['start'] : null;
        $atNext = ($next !== null && $next <= $time + EdgeTimings::OBSERVED_GAP) || isset($decision['next_word_heard_at']) || isset($decision['next_line_bound']);
        // A bound put inside the last word (1004's next line, 0.16 s before its decoded end) leaves the rest of it to follow.
        $reach = $atNext ? max($time, (float) $word['end']) + EdgeTimings::LAST_WORD_REACH : min($time + EdgeTimings::LAST_WORD_REACH, $next ?? INF);
        $quiet = $levels->firstQuiet($time, $reach + EdgeTimings::DROPPED_WORD_QUIET, EdgeTimings::DROPPED_WORD_QUIET);
        $quiet = $quiet !== null && $quiet['start'] <= $reach + 0.001 ? $quiet : null;

        // Another voice, as loud as the word was, coming in before the sound stops: the end goes to the gap before it, or stays
        // when the cut is already in it.
        $lowest = ['time' => $time, 'rms' => $before[array_key_last($before)]];
        foreach ($levels->between($time + 0.001, $quiet['start'] ?? $reach) as $sample) {
            if ($sample['rms'] < $lowest['rms']) {
                $lowest = $sample;
            } elseif ($sample['rms'] >= $at && $sample['rms'] >= $lowest['rms'] + self::ANOTHER_VOICE_RISE) {
                return $lowest['rms'] > $at - self::GAP_BEFORE_ANOTHER_VOICE || $lowest['time'] <= $time ? $decision
                    : [...$decision, 'time' => $lowest['time'], 'after_last_word_sound' => ['placed_time' => $time, 'before_another_voice' => true]];
            }
        }
        // A quiet that begins at the cut is where the end already is.
        if ($quiet === null || $quiet['start'] - $time < self::LEVEL_FRAME) {
            return $decision;
        }

        return [...$decision, 'time' => $quiet['start'] + min(self::LAST_WORD_LINGER, ($quiet['end'] - $quiet['start']) / 2), 'after_last_word_sound' => ['placed_time' => $time]];
    }

    /**
     * A last word drawn out past {@see EdgeTimings::LONGEST_SPOKEN_WORD} up to the next word's start hides the pause between them,
     * and the next word can already be sounding in it: 951's update ended on "time. So", with "time." decoded over 1.3 s.
     * The end goes to the first quiet inside that word once it has been said.
     *
     * @param  array<string, mixed>  $decision
     * @return array<string, mixed>
     */
    public function beforeWordInside(array $decision, ?SoundLevels $levels): array
    {
        $word = $decision['word_before'] ?? null;
        $time = (float) $decision['time'];
        if ($levels === null || ! is_array($word) || ! is_array($decision['word_after'] ?? null) || $word['end'] - $word['start'] <= EdgeTimings::LONGEST_SPOKEN_WORD
            || abs($time - (float) $word['end']) > 0.001 || (float) $decision['word_after']['start'] > $time + 0.001 || ($levels->loudestNear($time) ?? -INF) < $levels->threshold + SoundLevels::ONSET_HEARD_ABOVE) {
            return $decision;
        }
        $quiet = $this->quietOnceSaid($levels, (float) $word['start'], $time);

        return $quiet === null ? $decision : [...$decision, 'time' => $quiet['start'] + min(self::LAST_WORD_LINGER, ($quiet['end'] - $quiet['start']) / 2), 'before_word_inside_last' => ['placed_time' => $time]];
    }

    /**
     * The first quiet after a word has sounded for {@see SoundLevels::HEARD_SECONDS}. A sound that stops sooner is the end
     * of the word before it: 1286's "soon." was decoded from the last of "verses", 0.8 s before it was said, and was lost.
     *
     * @return array{start: float, end: float}|null
     */
    private function quietOnceSaid(SoundLevels $levels, float $from, float $until): ?array
    {
        do {
            $sounding = array_find($levels->between($from, $until), static fn (array $sample): bool => $sample['rms'] >= $levels->threshold);
            $quiet = $sounding === null ? null : $levels->firstQuiet($sounding['time'], $until, EdgeTimings::DROPPED_WORD_QUIET);
            $from = $quiet['end'] ?? $until;
        } while ($sounding !== null && $quiet !== null && $quiet['start'] - $sounding['time'] < SoundLevels::HEARD_SECONDS);

        return $quiet;
    }
}
