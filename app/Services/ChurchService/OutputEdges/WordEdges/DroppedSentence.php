<?php

declare(strict_types=1);

namespace App\Services\ChurchService\OutputEdges\WordEdges;

use App\Exceptions\OutputEdgeTimingsMissing;
use App\Services\ChurchService\OutputEdges\DecodedWords;
use App\Services\ChurchService\OutputEdges\EdgeTimings;
use App\Services\ChurchService\OutputEdges\OutputEdgeEvidence;
use App\Services\ChurchService\TranscriptCueEvidence;

/** A spoken start moved past a sentence the word times dropped. */
class DroppedSentence
{
    /**
     * A spoken start placed after the last word the timing decode heard, inside a cue that goes on
     * with whole sentences that decode dropped, starts after them. 1233's reading started after
     * "I would love that." with "Thank you, Tobias." still to come: the timing decode stopped at
     * "that.", the wide decode and the cue heard the rest of the handover, and the operator ruled
     * the reading starts after it, on "So our scripture reading…" (11-06).
     *
     * The cut must follow a word that closes a sentence with no decoded word after it, inside a cue
     * that goes on past it; the wide decode's words there must end on a sentence stop, and the start
     * goes to the wide decode's next word. Anything less and the cut stands.
     *
     * @param  list<array{start: float, end: float, text: string}>  $cues
     * @param  array<string, mixed>  $decision
     * @return array<string, mixed>
     */
    public function after(OutputEdgeEvidence $evidence, array $cues, float $original, array $decision): array
    {
        $before = $decision['word_before'] ?? null;
        $cut = (float) $decision['time'];

        if (isset($decision['candidate_anchors']) || ($decision['word_after'] ?? null) !== null
            || ! is_array($before) || ! DecodedWords::endsSentence((string) $before['word'])) {
            return $decision;
        }
        $cue = array_values(array_filter($cues, static fn (array $cue): bool => TranscriptCueEvidence::hasWords($cue)
            && $cue['start'] < $cut - EdgeTimings::CUE_BOUNDARY_TOLERANCE && $cue['end'] > $cut + EdgeTimings::CUE_BOUNDARY_TOLERANCE))[0] ?? null;
        if ($cue === null) {
            return $decision;
        }

        $window = $evidence->wideWindow($cues, $original);
        if ($window === null || ! isset($window['window_rule'])) {
            return $decision;
        }
        try {
            $wide = $evidence->decode($window)['words'];
        } catch (OutputEdgeTimingsMissing) {
            return $decision;
        }

        $dropped = array_values(array_filter($wide, static fn (array $word): bool => $word['start'] >= $cut - EdgeTimings::CUE_BOUNDARY_TOLERANCE
            && $word['start'] < $cue['end']));
        if ($dropped === [] || ! DecodedWords::endsSentence($dropped[array_key_last($dropped)]['word'])) {
            return $decision;
        }
        $last = $dropped[array_key_last($dropped)];
        $next = array_values(array_filter($wide, static fn (array $word): bool => $word['start'] >= $last['end']))[0] ?? null;
        if ($next === null) {
            return $decision;
        }

        return ['time' => $next['start'], 'chosen_pause' => ['start' => $last['end'], 'end' => $next['start']],
            'word_before' => $last, 'word_after' => $next,
            'dropped_sentence' => ['from' => $cut, 'words' => trim(implode('', array_column($dropped, 'word')))]];
    }
}
