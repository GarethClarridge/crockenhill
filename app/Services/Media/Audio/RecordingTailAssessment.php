<?php

declare(strict_types=1);

namespace App\Services\Media\Audio;

/**
 * How a recording ends, and whether the sermon lost its ending to it (audio-only plan R1, §4.7).
 *
 * Measured on the original axis from the run's RMS frames. A trailing run of frames at or below
 * the floor, lasting at least the minimum to the end of the file, is padding; a dropout with sound
 * after it is not a tail at all (E10/E20 handle those). Padding alone proves nothing: a complete
 * sermon followed by zeros is not partial. Only a sermon that ends where the sound ends is judged,
 * on its last words:
 *
 *  - a closing Amen: complete, the padding trimmed (`complete_padded`);
 *  - stopped mid-sentence: sermon was lost (`lost_ending`), so `partial_recording` is set;
 *  - a sentence end with no closing: `ambiguous_ending`, held for the operator with the words.
 *
 * A transcriber often closes the last line with a full stop even where the speaker was cut off,
 * so the rule errs towards review rather than a false flag.
 *
 * The last words are the final cue inside the sermon's last span that ends near the last sound.
 * An earlier line — a prayer's Amen minutes before, a stale fragment — says nothing about how
 * the recording ends, so with no such cue the ending is held for review (review finding 10).
 *
 * @phpstan-type Tail array{
 *     decision: 'no_padding'|'padding_after_content'|'complete_padded'|'lost_ending'|'ambiguous_ending',
 *     partial_recording: bool|null,
 *     trim_to_seconds: float|null,
 *     trimmed_from_seconds?: float,
 *     last_words: string|null,
 *     sermon_end_seconds: float,
 *     tail: array{floor_db: float, min_seconds: float, recording_end_seconds: float|null, last_audible_seconds: float|null, padded_seconds: float, padded: bool},
 *     thresholds: array{runs_into_seconds: float, trim_margin_seconds: float, last_words_within_seconds: float}
 * }
 */
class RecordingTailAssessment
{
    /** The review flag an ambiguous ending raises on the sermon. */
    public const FLAG = 'sermon_runs_into_recording_end';

    /**
     * @param  list<array{time: float, rms: float}>  $rms
     * @param  list<array{start: float, end: float, text: string}>  $cues
     * @return Tail
     */
    public function assess(array $rms, float $sermonEnd, array $cues, ?float $spanStart = null): array
    {
        $floor = (float) config('media-processing.recording_tail.floor_db', -80.0);
        $minimum = (float) config('media-processing.recording_tail.min_seconds', 15.0);
        $runsInto = (float) config('media-processing.recording_tail.runs_into_seconds', 5.0);
        $margin = (float) config('media-processing.recording_tail.trim_margin_seconds', 0.5);
        $within = (float) config('media-processing.recording_tail.last_words_within_seconds', 10.0);

        $tail = $this->tail($rms, $floor, $minimum);
        $lastWords = $tail['last_audible_seconds'] === null
            ? null
            : $this->lastWords($cues, $spanStart ?? -INF, min($sermonEnd, (float) $tail['last_audible_seconds']), $within);
        $decision = match (true) {
            ! $tail['padded'] => 'no_padding',
            $sermonEnd < (float) $tail['last_audible_seconds'] - $runsInto => 'padding_after_content',
            $lastWords !== null && preg_match('/\bamen\W*$/iu', $lastWords) === 1 => 'complete_padded',
            $lastWords !== null && preg_match('/[.!?]["\'”’)]*$/u', $lastWords) !== 1 => 'lost_ending',
            default => 'ambiguous_ending',
        };

        return [
            'decision' => $decision,
            'partial_recording' => match ($decision) {
                'lost_ending' => true,
                'complete_padded' => false,
                default => null,
            },
            'trim_to_seconds' => $tail['padded'] ? (float) $tail['last_audible_seconds'] + $margin : null,
            'last_words' => $lastWords,
            'sermon_end_seconds' => $sermonEnd,
            'tail' => $tail,
            'thresholds' => ['runs_into_seconds' => $runsInto, 'trim_margin_seconds' => $margin, 'last_words_within_seconds' => $within],
        ];
    }

    /**
     * @param  list<array{time: float, rms: float}>  $rms
     * @return array{floor_db: float, min_seconds: float, recording_end_seconds: float|null, last_audible_seconds: float|null, padded_seconds: float, padded: bool}
     */
    private function tail(array $rms, float $floor, float $minimum): array
    {
        $count = count($rms);

        if ($count < 2) {
            return ['floor_db' => $floor, 'min_seconds' => $minimum, 'recording_end_seconds' => null, 'last_audible_seconds' => null, 'padded_seconds' => 0.0, 'padded' => false];
        }

        $step = max(0.0, $rms[$count - 1]['time'] - $rms[$count - 2]['time']);
        $end = $rms[$count - 1]['time'] + $step;
        $lastAudible = null;

        for ($index = $count - 1; $index >= 0; $index--) {
            if ($rms[$index]['rms'] > $floor) {
                $lastAudible = $rms[$index]['time'] + $step;

                break;
            }
        }

        // A file that is floor throughout is the silent-source exclusion's, not a tail.
        $padded = $lastAudible === null ? 0.0 : max(0.0, $end - $lastAudible);

        return [
            'floor_db' => $floor,
            'min_seconds' => $minimum,
            'recording_end_seconds' => round($end, 3),
            'last_audible_seconds' => $lastAudible === null ? null : round($lastAudible, 3),
            'padded_seconds' => round($padded, 3),
            'padded' => $lastAudible !== null && $padded >= $minimum,
        ];
    }

    /**
     * The sermon's last spoken line: the last cue inside its final span, ending within reach of
     * where the sound ends. None when the words near the end were not transcribed.
     *
     * @param  list<array{start: float, end: float, text: string}>  $cues
     */
    private function lastWords(array $cues, float $spanStart, float $soundEnd, float $within): ?string
    {
        $last = null;

        foreach ($cues as $cue) {
            if ($cue['start'] >= $spanStart && $cue['start'] < $soundEnd && $cue['end'] >= $soundEnd - $within
                && trim($cue['text']) !== '' && ($last === null || $cue['start'] >= $last['start'])) {
                $last = $cue;
            }
        }

        return $last === null ? null : trim($last['text']);
    }
}
