<?php

declare(strict_types=1);

namespace App\Services\ChurchService\OutputEdges\OutputPasses;

use App\Services\ChurchService\OutputEdges\DecodedWords;
use App\Services\ChurchService\OutputEdges\EdgeReason;
use App\Services\ChurchService\OutputEdges\EdgeTimings;
use App\Services\ChurchService\OutputEdges\OutputEdgeEvidence;

/** A start put back at the recording's opening, whose first sentence it had been moved into. */
class SentenceTheRecordingJoins
{
    /** A detected start this near the recording's own beginning opens with it. */
    private const RECORDING_OPENING = 0.5;

    /**
     * A recording that joins its first sentence partway through keeps it (operator, 10-22: 1269's words lost). Detection
     * starts such an item with the recording, and the pause rule can move it into the sentence: 932's decode closed one at
     * "Lord." where the transcript has "the Lord, and Satan also came with them". With no quiet at the new start, and no
     * stop in the transcript after the word before it, the start goes back to the recording's opening.
     *
     * @param  list<array{start: float, end: float, text: string}>  $cues
     * @param  list<array{start_time: float, end_time: float}>  $sectionSpans
     * @param  list<array{start_time: float, end_time: float}>  $spans
     * @param  list<array<string, mixed>>  $audit
     * @return list<array{start_time: float, end_time: float}>
     */
    public function apply(OutputEdgeEvidence $evidence, array $cues, array $sectionSpans, array $spans, array &$audit): array
    {
        if (! isset($spans[0], $sectionSpans[0])) {
            return $spans;
        }
        $original = (float) $sectionSpans[0]['start_time'];
        $time = (float) $spans[0]['start_time'];
        $entry = array_find(array_reverse($audit), static fn (array $entry): bool => $entry['edge'] === 'start' && $entry['span_index'] === 0);
        $before = $entry['word_before'] ?? null;
        if ($original > self::RECORDING_OPENING || $time <= $original || $entry === null || EdgeReason::of($entry) !== EdgeReason::WordPause || $before === null) {
            return $spans;
        }
        $text = implode(' ', array_column(array_filter($cues, static fn (array $cue): bool => $cue['start'] < $time + 1.0 && $cue['end'] > $time - 1.0), 'text'));
        $word = DecodedWords::normalize((string) $before['word']);
        // A word the transcript does not have there tells nothing about its sentence (1206).
        if ($word === '' || preg_match('/\b'.preg_quote($word, '/').'\b(?![\'"’”)]*[.!?…])/iu', $text) !== 1 || preg_match('/\b'.preg_quote($word, '/').'[\'"’”)]*[.!?…]/iu', $text) === 1) {
            return $spans;
        }
        $levels = $evidence->levels();
        if ($levels === null || $levels->firstQuiet($time - EdgeTimings::DROPPED_WORD_QUIET, $time + EdgeTimings::LAST_WORD_REACH, EdgeTimings::DROPPED_WORD_QUIET) !== null) {
            return $spans;
        }
        $audit[] = [...$entry, 'time' => $original, 'seconds_added' => 0.0, 'seconds_moved' => 0.0, 'chosen_pause' => null, 'word_before' => null, 'word_after' => null,
            'reason' => EdgeReason::RecordingJoinsSentence->value, 'placed_before' => $time];
        $spans[0] = ['start_time' => $original, 'end_time' => $spans[0]['end_time']];

        return $spans;
    }
}
