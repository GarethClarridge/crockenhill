<?php

declare(strict_types=1);

namespace App\Services\ChurchService\OutputEdges\WordEdges;

use App\Services\ChurchService\OutputEdges\EdgeDecision;
use App\Services\ChurchService\OutputEdges\EdgeReason;
use App\Services\ChurchService\TranscriptCueEvidence;

/** An edge no decoded word places, widened to keep whole the transcript lines it falls inside. */
final class WholeLines
{
    /**
     * @param  list<array{start: float, end: float, text: string}>  $cues
     * @param  'start'|'end'  $edge
     */
    public static function around(array $cues, float $time, string $edge): float
    {
        do {
            $before = $time;
            foreach ($cues as $cue) {
                // A cue of punctuation holds no words to keep whole (B2).
                if (TranscriptCueEvidence::hasWords($cue) && $cue['start'] < $time - 0.001 && $cue['end'] > $time + 0.001) {
                    $time = $edge === 'start' ? min($time, $cue['start']) : max($time, $cue['end']);
                }
            }
        } while ($before !== $time);

        return $time;
    }

    /**
     * What is recorded of the edge.
     *
     * @param  list<array{start: float, end: float, text: string}>  $cues
     * @param  'start'|'end'  $edge
     * @param  float  $original  The edge the lines were looked for around
     * @param  array<string, mixed>|null  $window
     * @param  array<string, mixed>  $decision
     * @param  float|null  $movedFrom  Where detection put the edge, when K16 looked elsewhere
     * @param  array<string, mixed>|null  $songIntroduction
     */
    public static function placed(int $index, string $edge, array $cues, float $original, ?array $window, array $decision, EdgeReason $reason = EdgeReason::NoWordsWholeCue, ?float $movedFrom = null, ?array $songIntroduction = null): EdgeDecision
    {
        $time = $decision['time'];
        $included = array_values(array_filter($cues, static fn (array $cue): bool => $cue['start'] < max($time, $original) && $cue['end'] > min($time, $original)));

        return EdgeDecision::placed($index, $edge, $movedFrom ?? $original, $time, $reason,
            [...EdgeDecision::NO_WORDS, 'cue' => $included[0] ?? ($window['cues'][0] ?? null), 'cues' => $included, 'window' => $window,
                ...$decision, 'moved_beside_song_from' => $movedFrom, 'song_introduction' => $songIntroduction]);
    }
}
