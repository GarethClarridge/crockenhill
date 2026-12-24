<?php

declare(strict_types=1);

namespace App\Services\ChurchService\OutputEdges\OutputPasses;

use App\Services\ChurchService\OutputEdges\EdgeDecision;
use App\Services\ChurchService\OutputEdges\EdgeReason;
use App\Services\ChurchService\OutputEdges\EdgeTimings;
use App\Services\ChurchService\OutputEdges\OutputEdgeEvidence;
use App\Services\ChurchService\TranscriptCueEvidence;

/** A spoken start moved off the last note of a song it opened on. */
class PastTheSongsLastNote
{
    /** How far past a spoken start a song's last note may take to die away. */
    private const SONG_TAIL_REACH = 10.0;

    /** A stretch this much music, by the classifier, is a song's last note and not speech over it: 13 of 817 starts on 22 December, none with a speaker in a second transcription. */
    private const SONG_TAIL_MUSIC = 0.7;

    /** A whole line that only tells people to sit: an arrangement, no part of the item it comes before (operator, 12-22). */
    private const SEATING_LINE = '/^((good|thank you|do|can|could|will|would|you|please|now)[\s,.]+)*(be seated|sit down|sit|take (your|a) seats?|have a seat)([\s,.]+(please|everyone|now))?[\s.,!?]*$/i';

    /**
     * A spoken start left on a song's last note, which then dies into a second or more of quiet with nobody speaking: the
     * start goes to that quiet, and the quiet-opening trim takes it from there. {@see AfterSongSound::apply()} knows only a
     * detected song ending just before the start; 1034 and 971 opened on one that ended sooner, and 1055's recording joins its
     * own song. The classifier tells it from speech and the speaker's pause, but hears in five-second windows, so a line the
     * transcript has whole before the quiet was spoken there and the start stays, unless it only tells people to sit
     * ({@see self::SEATING_LINE}, 1073's "Do please sit down.").
     *
     * @param  list<array{start: float, end: float, text: string}>  $cues
     * @param  list<array{start_time: float, end_time: float}>  $sectionSpans
     * @param  list<array{start_time: float, end_time: float}>  $spans
     * @param  list<array<string, mixed>>  $audit
     * @return list<array{start_time: float, end_time: float}>
     */
    public function apply(OutputEdgeEvidence $evidence, array $cues, array $sectionSpans, array $spans, array &$audit): array
    {
        $levels = $evidence->levels();
        $timeline = $levels === null ? null : $evidence->timeline();
        if ($levels === null || $timeline === null) {
            return $spans;
        }
        foreach ($spans as $index => $span) {
            $time = (float) $span['start_time'];
            $upAtStart = array_any($levels->between($time - EdgeTimings::CUE_BOUNDARY_TOLERANCE, $time + EdgeTimings::LAST_WORD_REACH), static fn (array $sample): bool => $sample['rms'] >= $levels->threshold);
            if (! $upAtStart || ($index > 0 && $time - $spans[$index - 1]['end_time'] < EdgeTimings::CUE_BOUNDARY_TOLERANCE)) {
                continue;
            }
            $quiet = $levels->firstQuiet($time, $time + self::SONG_TAIL_REACH, EdgeTimings::AMEN_QUIET_SECONDS);
            if ($quiet === null || $quiet['start'] <= $time || $quiet['start'] >= $span['end_time'] || $timeline->musicShare($time, $quiet['start']) < self::SONG_TAIL_MUSIC) {
                continue;
            }
            if (array_any($cues, static fn (array $cue): bool => TranscriptCueEvidence::hasWords($cue) && preg_match(self::SEATING_LINE, trim($cue['text'])) !== 1 && $cue['start'] >= $time - EdgeTimings::FIRST_WORD_QUIET_REACH && $cue['end'] <= $quiet['start'] + EdgeTimings::FIRST_WORD_QUIET_REACH)) {
                continue;
            }
            $original = (float) ($sectionSpans[$index]['start_time'] ?? $time);
            $audit[] = EdgeDecision::placed($index, 'start', $original, $quiet['start'], EdgeReason::SpokenStartAfterLastNote,
                [...EdgeDecision::NO_WORDS, 'chosen_pause' => $quiet, 'placed_before' => $time])->toArray();
            $spans[$index] = [...$span, 'start_time' => $quiet['start']];
        }

        return $spans;
    }
}
