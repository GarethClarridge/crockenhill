<?php

declare(strict_types=1);

namespace App\Services\ChurchService\OutputEdges\WordEdges;

use App\Exceptions\OutputEdgeTimingsMissing;
use App\Services\ChurchService\OutputEdges\DecodedWords;
use App\Services\ChurchService\OutputEdges\EdgeTimings;
use App\Services\ChurchService\OutputEdges\OutputEdgeEvidence;

/** A song's start moved past the end of the sentence spoken before it. */
class SongOpeningSentence
{
    /** Seconds without decoded words that can end an unpunctuated song announcement. */
    private const SONG_START_SENTENCE_PAUSE = 1.0;

    /**
     * A song opening in a sentence drops the remainder of that sentence (operator, 2026-10-26).
     * Use only this edge's decode: overlapping windows can put the same word on both sides.
     * The classifier cannot distinguish an announcement over the band from singing (4735).
     * A full stop or a second without words ends the sentence; a window margin alone does not.
     * Smeared words cannot establish a sentence's timing, so they never authorise a trim.
     * A capped window cannot establish a stop in its last second. The 10-26 continuation
     * guard also remains: a full stop at the decode's end can be its guess at a cut-off word
     * ("the song that we play." for "played through before the service began", 948 §711).
     * A transcript cue continuing past it still makes that stop uncertain.
     *
     * @param  list<array{start: float, end: float, word: string}>  $words
     * @param  array{start: float, end: float, cues: list<array{start: float, end: float, text: string}>, right_boundary?: string}  $window
     * @param  list<array{start: float, end: float, text: string}>  $cues
     * @param  array{time: float, chosen_pause: array{start: float, end: float}, word_before: array{start: float, end: float, word: string}|null, word_after: array{start: float, end: float, word: string}|null, candidate_anchors?: list<array{start: float, end: float, word: string}>}  $decision
     * @return array{time: float, chosen_pause: array{start: float, end: float}, word_before: array{start: float, end: float, word: string}|null, word_after: array{start: float, end: float, word: string}|null, candidate_anchors?: list<array{start: float, end: float, word: string}>}
     */
    public function after(array $words, array $window, array $cues, array $decision, bool $textEvidence = false): array
    {
        if (isset($decision['candidate_anchors'])) {
            return $decision;
        }

        $words = array_values(array_filter($words, static fn (array $word): bool => $word['end'] > $word['start']));
        $cut = $decision['time'];
        $before = null;
        $after = null;
        $inside = null;

        foreach ($words as $word) {
            if ($word['start'] < $cut && $word['end'] > $cut) {
                $inside = $word;
            }
            if ($word['end'] <= $cut) {
                $before = $word;
            }
            if ($after === null && $word['start'] >= $cut) {
                $after = $word;
            }
        }

        if ($inside === null && ($before === null || $after === null || DecodedWords::endsSentence($before['word'])
            || $after['start'] - $before['end'] >= self::SONG_START_SENTENCE_PAUSE)) {
            return $decision;
        }

        foreach (DecodedWords::pauses($words, $window) as $pause) {
            if ($pause['start'] < $cut || $pause['word_before'] === null) {
                continue;
            }
            if (array_any($words, static fn (array $word): bool => $word['end'] > $cut && $word['start'] <= $pause['start']
                && $word['end'] - $word['start'] > EdgeTimings::ANCHOR_REACH)) {
                return $decision;
            }
            if (! DecodedWords::endsSentence($pause['word_before']['word'])
                && ($textEvidence || $pause['word_after'] === null || $pause['length'] < self::SONG_START_SENTENCE_PAUSE)) {
                continue;
            }
            if (($window['right_boundary'] ?? null) === 'cap' && $pause['word_before']['end'] > $window['end'] - 1.0) {
                continue;
            }
            if ($pause['word_after'] === null && array_any($cues, static fn (array $cue): bool => $cue['start'] < $pause['start'] - EdgeTimings::CUE_BOUNDARY_TOLERANCE
                && $cue['start'] < $window['end'] - EdgeTimings::CUE_BOUNDARY_TOLERANCE && $cue['end'] > $window['end'] + EdgeTimings::CUE_BOUNDARY_TOLERANCE)) {
                return $decision;
            }

            return ['time' => $pause['start'], 'chosen_pause' => ['start' => $pause['start'], 'end' => $pause['end']],
                'word_before' => $pause['word_before'], 'word_after' => $pause['word_after']];
        }

        return $decision;
    }

    /**
     * A spoken end moved inward to before a lower-case word is inside a sentence: it goes on to the
     * first stop the edge's wide decode heard, no later than detection put the end. The longest pause
     * cut 2458's reading before "the angel left her", where the timing decode had no stops for
     * {@see WordPause::atSentenceEnd()} to go back to (11-27). Preparation banks the wide decode for every
     * span edge; where it is not banked, or heard no stop, the cut stands.
     *
     * @param  list<array{start: float, end: float, text: string}>  $cues
     * @param  array{time: float, chosen_pause: array{start: float, end: float}, word_before: array{start: float, end: float, word: string}|null, word_after: array{start: float, end: float, word: string}|null, candidate_anchors?: list<array{start: float, end: float, word: string}>}  $decision
     * @return array{time: float, chosen_pause: array{start: float, end: float}, word_before: array{start: float, end: float, word: string}|null, word_after: array{start: float, end: float, word: string}|null, candidate_anchors?: list<array{start: float, end: float, word: string}>}
     */
    public function atWideStop(OutputEdgeEvidence $evidence, array $cues, float $original, array $decision): array
    {
        $after = $decision['word_after'];

        if (isset($decision['candidate_anchors']) || $decision['time'] >= $original - EdgeTimings::CUE_BOUNDARY_TOLERANCE
            || $after === null || preg_match('/^\p{Ll}/u', trim($after['word'])) !== 1) {
            return $decision;
        }

        $window = $evidence->wideWindow($cues, $original);

        if ($window === null || ! isset($window['window_rule'])) {
            return $decision;
        }

        try {
            $words = $evidence->decode($window)['words'];
        } catch (OutputEdgeTimingsMissing) {
            return $decision;
        }

        foreach ($words as $index => $word) {
            if ($word['end'] > $decision['time'] && $word['end'] <= $original + EdgeTimings::CUE_BOUNDARY_TOLERANCE && DecodedWords::endsSentence($word['word'])) {
                $next = $words[$index + 1] ?? null;

                return ['time' => $word['end'], 'chosen_pause' => ['start' => $word['end'], 'end' => max($word['end'], $next['start'] ?? $word['end'])],
                    'word_before' => $word, 'word_after' => $next];
            }
        }

        return $decision;
    }

    /**
     * Wide decoding supplies sentence stops, while matching words retain their original times.
     * A unique three-word match binds text across contexts; uncertain or changed words authorise
     * no stop. Only a sentence ending beyond the old decode may introduce a new timing anchor.
     *
     * @param  list<array{start: float, end: float, word: string}>  $timing
     * @param  list<array{start: float, end: float, word: string}>  $wide
     * @param  array{start: float, end: float, cues: list<array{start: float, end: float, text: string}>, right_boundary?: string}  $window
     * @param  list<array{start: float, end: float, text: string}>  $cues
     * @return list<array{start: float, end: float, word: string}>
     */
    public function evidenceAtTiming(array $timing, array $wide, array $window, array $cues): array
    {
        $result = [];
        $lastMatch = null;
        $match = null;
        foreach ($timing as $index => $word) {
            $from = max(0, min($index - 1, count($timing) - 3));
            $phrase = array_map(fn (array $token): string => DecodedWords::normalize($token['word']), array_slice($timing, $from, 3));
            $matches = [];
            if (count($phrase) === 3 && ! in_array('', $phrase, true)) {
                for ($i = 0; $i <= count($wide) - 3; $i++) {
                    if (array_map(fn (array $token): string => DecodedWords::normalize($token['word']), array_slice($wide, $i, 3)) === $phrase) {
                        $matches[] = $i + $index - $from;
                    }
                }
            }
            $match = count($matches) === 1 ? $matches[0] : null;
            $text = (string) preg_replace('/[.!?]+[\'"’”)]*$/u', '', trim($word['word']));
            if ($match !== null) {
                $lastMatch = $match;
                if ($this->wideSentenceStop($wide, $match, $window, $cues)) {
                    $text .= '.';
                }
            }
            $result[] = [...$word, 'word' => $text];
        }
        $last = $timing[array_key_last($timing)] ?? null;
        if ($last !== null && $lastMatch !== null && $match !== null) {
            foreach (array_slice($wide, $lastMatch + 1, null, true) as $index => $word) {
                if ($word['start'] < $last['end']) {
                    continue;
                }
                $text = (string) preg_replace('/[.!?]+[\'"’”)]*$/u', '', trim($word['word']));
                $result[] = [...$word, 'word' => $text.($this->wideSentenceStop($wide, $index, $window, $cues) ? '.' : '')];
            }
        }

        return $result;
    }

    /**
     * @param  list<array{start: float, end: float, word: string}>  $words
     * @param  array{start: float, end: float, right_boundary?: string}  $window
     * @param  list<array{start: float, end: float, text: string}>  $cues
     */
    private function wideSentenceStop(array $words, int $index, array $window, array $cues): bool
    {
        $word = $words[$index];
        $next = $words[$index + 1] ?? null;
        if (($window['right_boundary'] ?? null) === 'cap' && $word['end'] > $window['end'] - 1.0) {
            return false;
        }
        if ($next === null && array_any($cues, static fn (array $cue): bool => $cue['start'] < $word['end'] - EdgeTimings::CUE_BOUNDARY_TOLERANCE
            && $cue['start'] < $window['end'] - EdgeTimings::CUE_BOUNDARY_TOLERANCE && $cue['end'] > $window['end'] + EdgeTimings::CUE_BOUNDARY_TOLERANCE)) {
            return false;
        }

        return DecodedWords::endsSentence($word['word']) || ($next !== null && $next['start'] - $word['end'] >= self::SONG_START_SENTENCE_PAUSE);
    }
}
