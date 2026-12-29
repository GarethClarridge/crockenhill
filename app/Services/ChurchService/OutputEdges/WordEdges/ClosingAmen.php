<?php

declare(strict_types=1);

namespace App\Services\ChurchService\OutputEdges\WordEdges;

use App\Services\ChurchService\OutputEdges\DecodedWords;
use App\Services\ChurchService\OutputEdges\EdgeTimings;
use App\Services\ChurchService\OutputEdges\OutputEdgeEvidence;
use App\Services\ChurchService\TranscriptCueEvidence;

/** A spoken start moved past the Amen that closes the item before it, and the quiet after that. */
class ClosingAmen
{
    /** How long after an Amen's decoded end that quiet may begin, since its sound can outlast the decode. */
    private const AMEN_QUIET_REACH = 0.3;

    /**
     * The Amen that closes the item before is never where the next one opens, whoever says it: the pause rule opened
     * 982's reading on a 5 s smear of the prayer's "amen" and 1321's reading in the pause before the prayer's "Amen."
     * (defect-fix plan F4, 10-30). A spoken start whose first kept word is a lone Amen opens where that Amen stops. A song
     * start is left alone: its introduction can play in under the congregation's Amen (1282 §3533, heard right at 1902.16
     * with "Amen." from 1902.55).
     *
     * @param  array<string, mixed>  $decision
     * @param  list<array{start: float, end: float, word: string}>  $words
     * @return array<string, mixed>
     */
    public function after(array $decision, array $words): array
    {
        $cut = (float) $decision['time'];
        $kept = array_values(array_filter($words, static fn (array $word): bool => $word['end'] > $cut + EdgeTimings::CUE_BOUNDARY_TOLERANCE));
        usort($kept, static fn (array $a, array $b): int => $a['start'] <=> $b['start']);

        // Where the next word starts before the Amen stops, there is no gap after it to open in.
        if ($kept === [] || DecodedWords::normalize($kept[0]['word']) !== 'amen'
            || (isset($kept[1]) && $kept[1]['start'] < $kept[0]['end'] - EdgeTimings::CUE_BOUNDARY_TOLERANCE)) {
            return $decision;
        }

        return ['time' => $kept[0]['end'], 'chosen_pause' => ['start' => $kept[0]['end'], 'end' => $kept[1]['start'] ?? $kept[0]['end']],
            'word_before' => $kept[0], 'word_after' => $kept[1] ?? null];
    }

    /**
     * F4 by sound: a start moved back beside an Amen waits for the sound to resume where a long quiet
     * follows it. The decoder can time the next item's first words in that quiet, hard against the Amen,
     * so a start placed by words opened on the prayer's end (1362, 1366 and 18424, heard 11-26). Only an
     * Amen earns this: after any other sentence the quiet may be a pause within the speaker's opening.
     *
     * @param  array{kind: 'kept'|'moved'|'unresolved', time: float, word_before: array<string, mixed>|null, word_after: array<string, mixed>|null, rule?: string}  $result
     * @return array{kind: 'kept'|'moved'|'unresolved', time: float, word_before: array<string, mixed>|null, word_after: array<string, mixed>|null, rule?: string}
     */
    public function quietAfter(OutputEdgeEvidence $evidence, array $result, float $detectedStart): array
    {
        $amen = array_find([$result['word_before'], $result['word_after']],
            static fn (?array $word): bool => $word !== null && TranscriptCueEvidence::tokens($word['word']) === ['amen']);
        $levels = $amen === null ? null : $evidence->levels();
        if ($levels === null) {
            return $result;
        }

        $quietFrom = null;
        foreach ($levels->between($result['time'], INF) as $sample) {
            if (! is_finite($sample['rms']) || $sample['rms'] < $levels->threshold) {
                $quietFrom ??= $sample['time'];

                continue;
            }
            $follows = $quietFrom !== null && $quietFrom <= $amen['end'] + self::AMEN_QUIET_REACH && $quietFrom < $detectedStart;
            if ($follows && $sample['time'] > $amen['end'] && $sample['time'] - $quietFrom >= EdgeTimings::AMEN_QUIET_SECONDS) {
                $placed = $sample['time'] - EdgeTimings::FIRST_WORD_LEAD;

                return $placed > $result['time'] ? [...$result, 'time' => $placed, 'rule' => 'after_amen_quiet'] : $result;
            }
            // Only a quiet that began before the detected start counts, so the first sound after it ends the search.
            if ($sample['time'] >= $detectedStart) {
                break;
            }
            $quietFrom = null;
        }

        return $result;
    }
}
