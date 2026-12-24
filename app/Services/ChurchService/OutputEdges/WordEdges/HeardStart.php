<?php

declare(strict_types=1);

namespace App\Services\ChurchService\OutputEdges\WordEdges;

use App\Enums\SoundClass;
use App\Services\ChurchService\OutputEdges\EdgeTimings;
use App\Services\ChurchService\OutputEdges\OutputEdgeEvidence;

/** Starts put back, or kept, where the sound and the classifier show the item was already under way. */
class HeardStart
{
    /** Seconds a spoken end may move outward before the classifier is asked whether it moved into music. */
    private const MUSIC_MOVE_SECONDS = 1.0;

    /**
     * A window opens a second before its cues. Where another line is still being said there, the
     * margin before the decode's first word is clipped speech, not a pause: 1216's margin inside
     * "just been" started a song on the sermon's "talking about" (operator listening, 2026-10-26).
     * Heard again on 10-26, the cuts it moves in 961, 1221 and 1055 are as good or better. The
     * closing margin stays: the decode hears to the window's end, and a gap there after the last
     * word is heard (1200's song start after "to you.", ruled right).
     *
     * @param  list<array{start: float, end: float, word: string}>  $words
     * @param  array{start: float, end: float, cues: list<array{start: float, end: float, text: string}>, between?: true}  $window
     * @param  list<array{start: float, end: float, text: string}>  $cues
     * @return array{start: float, end: float, cues: list<array{start: float, end: float, text: string}>, between?: true}
     */
    public function withoutClippedOpening(array $words, array $window, array $cues): array
    {
        $clipped = $words !== [] && array_any($cues, static fn (array $cue): bool => ! in_array($cue, $window['cues'], true)
            && $cue['start'] < $window['start'] - EdgeTimings::CUE_BOUNDARY_TOLERANCE && $cue['end'] > $window['start'] + EdgeTimings::CUE_BOUNDARY_TOLERANCE);

        return $clipped ? [...$window, 'start' => max($window['start'], min(array_column($words, 'start')))] : $window;
    }

    /**
     * A spoken end the pause rule carries outward into music stays where detection put it: a
     * 30 s "Thank you." whisper heard over 1275's next song widened the edge's window, and the
     * largest pause after a sung "Amen." took the sermon 19 s into the song (operator listening,
     * 2026-10-12). Moves within {@see self::MUSIC_MOVE_SECONDS}, such as the tail after the last
     * word, stand: the classifier's windows are coarser than that.
     *
     * @param  array{time: float, chosen_pause: array{start: float, end: float}, word_before: array{start: float, end: float, word: string}|null, word_after: array{start: float, end: float, word: string}|null, candidate_anchors?: list<array{start: float, end: float, word: string}>}  $decision
     * @return array{time: float, chosen_pause: array{start: float, end: float}, word_before: array{start: float, end: float, word: string}|null, word_after: array{start: float, end: float, word: string}|null, candidate_anchors?: list<array{start: float, end: float, word: string}>}
     */
    public function keptOutOfMusic(OutputEdgeEvidence $evidence, float $original, array $decision): array
    {
        if ($decision['time'] <= $original + self::MUSIC_MOVE_SECONDS) {
            return $decision;
        }

        $timeline = $evidence->timeline();

        if ($timeline === null || $timeline->musicShare($original, $decision['time']) < 0.5) {
            return $decision;
        }

        return ['time' => $original, 'chosen_pause' => ['start' => $original, 'end' => $original], 'word_before' => null, 'word_after' => null];
    }

    /**
     * A start moved inward off a decode smeared across it stays where detection put it when the
     * classifier hears speech there: the smear gives no word timing, so the pause after it may
     * drop the output's first sentence (932's 20 s "We", 1237's 6 s "busy"; operator listening,
     * 2026-10-11). Where the classifier hears music, the move may be dropping a song's outro, and
     * it stands.
     *
     * @param  list<array{start: float, end: float, word: string}>  $words
     * @param  array{time: float, chosen_pause: array{start: float, end: float}, word_before: array{start: float, end: float, word: string}|null, word_after: array{start: float, end: float, word: string}|null, candidate_anchors?: list<array{start: float, end: float, word: string}>}  $decision
     * @return array{time: float, chosen_pause: array{start: float, end: float}, word_before: array{start: float, end: float, word: string}|null, word_after: array{start: float, end: float, word: string}|null, candidate_anchors?: list<array{start: float, end: float, word: string}>}
     */
    public function keptAtHeardStart(OutputEdgeEvidence $evidence, array $words, float $original, array $decision): array
    {
        if ($decision['time'] <= $original + EdgeTimings::CUE_BOUNDARY_TOLERANCE
            || ! array_any($words, static fn (array $word): bool => $word['end'] - $word['start'] > EdgeTimings::ANCHOR_REACH && $word['start'] < $original - 0.001 && $word['end'] > $original + 0.001)) {
            return $decision;
        }

        $timeline = $evidence->timeline();
        $window = $timeline?->windowAt($original);

        // Speech above music, not confidently speech alone: 932's sermon opened in a window the
        // classifier heard as mixed.
        if ($timeline === null || $window === null || $timeline->windows[$window]['speech'] <= $timeline->windows[$window]['music']) {
            return $decision;
        }

        return ['time' => $original, 'chosen_pause' => ['start' => $original, 'end' => $original], 'word_before' => null, 'word_after' => null];
    }

    /**
     * A song's start detection put in music, which the pause rule moves later across music, stays
     * where detection put it: a detected musical opening is always in (D6). The pause after a decode stretched over the
     * opening dropped it: 1267's "Your" ran 10.7 s and took 10 s of introduction, 1275's `music*`
     * marker took 4 s, and 1267's "you." 1 s of a start the operator had heard as right
     * (corpus measurement, 2026-10-25). A move across speech, a spoken introduction, stands, as
     * does one across a window heard as both: at 63 song starts a band playing in under "Let's stand
     * and sing." made the window mixed, and keeping the start would cut into the spoken "sing.". 1200's start, detected in the
     * spoken "I will give thanks to you." and heard right after it, moves too.
     *
     * @param  array{time: float, chosen_pause: array{start: float, end: float}, word_before: array{start: float, end: float, word: string}|null, word_after: array{start: float, end: float, word: string}|null, candidate_anchors?: list<array{start: float, end: float, word: string}>}  $decision
     * @return array{time: float, chosen_pause: array{start: float, end: float}, word_before: array{start: float, end: float, word: string}|null, word_after: array{start: float, end: float, word: string}|null, candidate_anchors?: list<array{start: float, end: float, word: string}>}
     */
    public function keptMusicalOpening(OutputEdgeEvidence $evidence, float $original, array $decision): array
    {
        if ($decision['time'] <= $original + EdgeTimings::CUE_BOUNDARY_TOLERANCE) {
            return $decision;
        }

        $timeline = $evidence->timeline();
        $window = $timeline?->windowAt($original);

        // Where detection's start is still in speech, the opening is later and the move goes toward it.
        if ($timeline === null || $window === null || $timeline->classOf($window) !== SoundClass::Music
            || $timeline->classShare(SoundClass::Music, $original, $decision['time']) < 0.5) {
            return $decision;
        }

        return ['time' => $original, 'chosen_pause' => ['start' => $original, 'end' => $original], 'word_before' => null, 'word_after' => null];
    }
}
