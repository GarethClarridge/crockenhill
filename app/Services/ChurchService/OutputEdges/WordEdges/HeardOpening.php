<?php

declare(strict_types=1);

namespace App\Services\ChurchService\OutputEdges\WordEdges;

use App\Services\ChurchService\OutputEdges\DecodedWords;
use App\Services\ChurchService\OutputEdges\EdgeTimings;
use App\Services\ChurchService\TranscriptCueEvidence;

/** Where the opening words of a transcript line were heard to begin. */
class HeardOpening
{
    /**
     * Where the speech cue's opening words are heard: its first words in order, or, when the first
     * one or two are not heard ("Aled," lost before "can we have…"), the next, or else its first
     * word alone near where the cue starts. Established only when the cue's own first word is
     * heard, once, after an observed gap.
     *
     * @param  array{start: float, end: float, text: string}  $cue
     * @param  list<array{start: float, end: float, word: string, window_start: float}>  $words  In time order
     * @return array{word: array{start: float, end: float, word: string, window_start: float}, established: bool, pause: array{start: float, end: float}, word_before: array{start: float, end: float, word: string}|null, source?: string}|null
     */
    public function openingHeard(array $cue, array $words, float $floor): ?array
    {
        $cueTokens = TranscriptCueEvidence::tokens($cue['text']);
        $tokens = [];

        foreach ($words as $index => $word) {
            foreach (TranscriptCueEvidence::tokens($word['word']) as $token) {
                $tokens[] = ['token' => $token, 'word' => $index];
            }
        }

        for ($skipped = 0; $skipped <= 2 && $skipped < count($cueTokens); $skipped++) {
            $run = array_slice($cueTokens, $skipped, EdgeTimings::ANCHOR_RUN);
            $found = [];

            for ($at = 0; $at < count($tokens); $at++) {
                $heard = array_column(array_slice($tokens, $at, count($run)), 'token');
                // A decode ending mid-run still anchors on the words it holds, two at least.
                $matches = $heard === array_slice($run, 0, count($heard)) && (count($heard) === count($run) || count($heard) >= 2);

                if ($matches && $words[$tokens[$at]['word']]['start'] >= $floor && ($at === 0 || $tokens[$at - 1]['word'] !== $tokens[$at]['word'])) {
                    $found[] = $tokens[$at]['word'];
                }
            }

            if ($found === []) {
                continue;
            }

            // Heard where the cue says it starts, the run is the cue's own; further off it can be
            // another line's (1346 §4375's "Let's pray once again" before "Let's pray."), and is
            // taken only when nothing nearer is heard (1250 §4911's prayer, timed 20 s early).
            $near = array_values(array_filter($found, static fn (int $index): bool => abs($words[$index]['start'] - $cue['start']) <= EdgeTimings::ANCHOR_REACH));
            $found = $near !== [] ? $near : $found;
            $onset = $this->onset($words, $found[0]);

            return [...$onset, 'source' => 'opening', 'established' => $onset['established'] && $skipped === 0 && count(array_unique($found)) === 1];
        }

        // A misheard opening ("We remain standing" heard as "We may have…", 949 §4859) still
        // anchors on the cue's first word, heard once where the cue says it starts.
        $first = array_values(array_filter(array_keys($words), static fn (int $index): bool => $cueTokens !== []
            && (TranscriptCueEvidence::tokens($words[$index]['word'])[0] ?? null) === $cueTokens[0]
            && abs($words[$index]['start'] - $cue['start']) <= EdgeTimings::ANCHOR_REACH && $words[$index]['start'] >= $floor));

        if ($first === []) {
            return null;
        }

        $onset = $this->onset($words, $first[0]);

        return [...$onset, 'source' => 'opening', 'established' => $onset['established'] && count($first) === 1];
    }

    /**
     * A heard word as a speech onset: established when the gap before it is observed, after a
     * plausible word, after a pause too long to be inside a smear, or the decode window's own margin.
     *
     * @param  list<array{start: float, end: float, word: string, window_start: float}>  $words
     * @return array{word: array{start: float, end: float, word: string, window_start: float}, established: bool, pause: array{start: float, end: float}, word_before: array{start: float, end: float, word: string}|null}
     */
    public function onset(array $words, int $index): array
    {
        $word = $words[$index];
        $before = null;

        for ($previous = $index - 1; $previous >= 0 && $before === null; $previous--) {
            $before = $words[$previous]['start'] < $word['start'] ? $words[$previous] : null;
        }

        if ($before === null) {
            $gap = $word['start'] - $word['window_start'];

            return ['word' => $word, 'established' => $gap >= EdgeTimings::OBSERVED_GAP,
                'pause' => ['start' => $word['window_start'], 'end' => $word['start']], 'word_before' => null];
        }

        return ['word' => $word, 'established' => $before['end'] <= $word['start'] + 0.001
            && ($before['end'] - $before['start'] <= EdgeTimings::LONGEST_HEARD_WORD || $word['start'] - $before['end'] >= EdgeTimings::OBSERVED_PAUSE),
            'pause' => ['start' => min($before['end'], $word['start']), 'end' => $word['start']], 'word_before' => DecodedWords::plain($before)];
    }
}
