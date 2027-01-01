<?php

declare(strict_types=1);

namespace App\Services\ChurchService\OutputEdges\WordEdges;

use App\Services\ChurchService\JoinSpeechMeasure;
use App\Services\ChurchService\OutputEdges\DecodedWords;
use App\Services\ChurchService\OutputEdges\EdgeTimings;
use App\Services\ChurchService\OutputEdges\SoundLevels;

/** A start moved past the tail of the sentence before it. */
class OpeningSentenceTail
{
    /** The books of the Bible, as an announcement names them. */
    private const BIBLE_BOOK = '/\\b('.EdgeTimings::BIBLE_BOOKS.')\\b/iu';

    /** A clause that hangs on words before it, with no comma after which its main clause could follow: "that you know us better". */
    private const DEPENDENT = '/^(?:(?:so\\s+)?that\\s+(?:i|you|he|she|it|we|they|my|your|his|her|its|our|their|the|there)|in\\s+order\\s+(?:that|to)|which|whom|whose)\\b[^,?!]*\\.$/iu';

    /** A handover to the reader. */
    private const ARRANGES_READING = '/\\b(?:read|reading|(?:do|bring|introduce)\\s+(?:that|it))\\b/iu';

    /**
     * Who does it, or a verb that needs someone to: "let's have our reading", "Laurie will bring that to us". A handover with
     * neither has lost its beginning. The rest of what it may say, about the passage, is worth keeping.
     */
    private const WHOLE_OR_INFORMATIVE = '/\\d|\\b(?:i|you|he|she|we|they|let|is|are|am|was|were|will|has|have|had|can|about|because|gospel|letter|prophet|book|page)\\b|[\\x27’](?:s|re|ll|ve|m|d)\\b/iu';

    /**
     * Past a sentence whose beginning a mute took, where the sound comes back part-way through it (runs 1112 and 32826). The
     * sound cannot show that: a noise gate also opens straight onto speech, and most sentences after digital silence are
     * whole. The words can, whatever their capitals: a clause that hangs on something not heard, or a handover that never
     * says who reads, with the passage announced after it (K19, K22). Any other opening stays in the clip.
     *
     * @param  list<array{start:float,end:float,text:string}>  $lines
     */
    public function afterMute(?SoundLevels $levels, float $start, array $lines): ?float
    {
        if (! $levels || ! isset($lines[1])) {
            return null;
        }
        [$first, $next] = $lines;
        $text = trim($first['text']);
        if (abs($first['start'] - $start) > 1.5 || ! preg_match('/^[^.!?]+[.!?]$/u', $text)
            || preg_match(self::BIBLE_BOOK, $text) || preg_match(EdgeTimings::OPENING_INVITATION, $text) || $next['start'] < $first['end']) {
            return null;
        }
        if (preg_match(self::ARRANGES_READING, $text) && ! preg_match(self::WHOLE_OR_INFORMATIVE, $text)) {
            if (preg_match('/^thank you\b[^.!?]*[.!?]$/i', trim($next['text'])) && isset($lines[2])) {
                [$first, $next] = [$next, $lines[2]];
            }
            if (! preg_match(self::BIBLE_BOOK, $next['text'])) {
                return null;
            }
        } elseif (! preg_match(self::DEPENDENT, $text)) {
            return null;
        }

        $onset = $lines[0]['start'];
        $previous = null;
        $silent = null;
        foreach ($levels->between($start - 2.0, $onset + 1.0) as $sample) {
            if ($previous !== null && EdgeTimings::OBSERVED_GAP + 0.001 < $sample['time'] - $previous) {
                $silent = null;
            }
            $previous = $sample['time'];
            if ($sample['rms'] <= JoinSpeechMeasure::SILENCE_DB) {
                $silent ??= $previous;

                continue;
            }
            if ($silent !== null && $previous - $silent >= 1.0 && $previous >= $start
                && abs($previous - $onset) <= 1.0) {
                $quiet = $levels->firstQuiet($first['end'], $next['start'], 0.1);
                if ($quiet) {
                    return max(($quiet['start'] + $quiet['end']) / 2, $quiet['end'] - EdgeTimings::FIRST_WORD_LEAD);
                }

                return null;
            }
            $silent = null;
        }

        return null;
    }

    /**
     * A recording that opens part-way through a sentence does not open the output there: the start goes to the end of
     * that sentence, {@see EdgeTimings::FIRST_WORD_LEAD} before the next word. 1101 opened on the leader's "here, Hosea and
     * chapter 8." and, after 14 s of quiet, the reader's own "Hosea chapter 8, and we're going to read the whole chapter"
     * (operator 12-01: the first word is halfway through a sentence). The transcript's line says where that sentence
     * ends (operator 12-01, over the decode's "here."), found among the decoded words by its closing run. Only at the
     * recording's opening, and only on a line that opens lower-case and closes a sentence; a start is never moved earlier.
     * A sentence that announces the reading stays unless the next sentence names its book again (K19: dropping the
     * reading's announcement is a defect; 999's "to 1 Timothy chapter 1." is its only one, 1105's Hosea is said again).
     * J2's sentence start may still carry it back where the wider decode hears a pause before the opening words (1063).
     *
     * @param  list<array{start: float, end: float, word: string}>  $words
     * @param  array{start: float, end: float, cues: list<array{start: float, end: float, text: string}>}  $window
     * @param  list<array{start: float, end: float, text: string}>  $cues
     * @param  array{time: float, chosen_pause: array{start: float, end: float}, word_before: array{start: float, end: float, word: string}|null, word_after: array{start: float, end: float, word: string}|null, candidate_anchors?: list<array{start: float, end: float, word: string}>}  $decision
     * @return array{time: float, chosen_pause: array{start: float, end: float}, word_before: array{start: float, end: float, word: string}|null, word_after: array{start: float, end: float, word: string}|null, candidate_anchors?: list<array{start: float, end: float, word: string}>}
     */
    public function after(array $words, array $window, array $cues, float $original, array $decision): array
    {
        if ($original > EdgeTimings::CUE_BOUNDARY_TOLERANCE || isset($decision['candidate_anchors'])) {
            return $decision;
        }
        $line = array_find($window['cues'], static fn (array $cue): bool => $cue['start'] <= $original + EdgeTimings::CUE_BOUNDARY_TOLERANCE);
        if ($line === null || preg_match('/^\s*\p{Ll}/u', $line['text']) !== 1 || preg_match('/^(.*?[.!?])(?=\s|$)/u', $line['text'], $sentence) !== 1) {
            return $decision;
        }
        if (preg_match(EdgeTimings::OPENING_INVITATION, $sentence[1]) === 1 || preg_match(self::BIBLE_BOOK, $sentence[1]) === 1) {
            preg_match_all(self::BIBLE_BOOK, $sentence[1], $named);
            $next = substr($line['text'], strlen($sentence[1]));
            foreach ($cues as $cue) {
                if (preg_match('/[.!?]/u', $next) === 1) {
                    break;
                }
                if ($cue['start'] >= $line['end'] - EdgeTimings::CUE_BOUNDARY_TOLERANCE) {
                    $next .= ' '.$cue['text'];
                }
            }
            preg_match_all(self::BIBLE_BOOK, $next, $again);
            $again = array_map(strtolower(...), $again[1]);
            if (! array_any($named[1], static fn (string $book): bool => in_array(strtolower($book), $again, true))) {
                return $this->atClosingReference($sentence[1], $words, $window, $decision);
            }
        }
        // The sentence may say its closing words more than once (1166's "to Psalm 85, Psalm 85."): its end is their last.
        $run = array_slice(explode(' ', DecodedWords::normalize($sentence[1])), -2);
        $closing = $this->sayingOf($words, $run, $this->timesSaid($sentence[1], $run), last: true);
        $pause = $closing === null ? null : array_find(DecodedWords::pauses($words, $window), static fn (array $pause): bool => $pause['word_before'] !== null
            && abs($pause['word_before']['end'] - $closing['end']) <= 0.001);
        // Nothing decoded after it in the window: where the sentence closes its line, the transcript's next line says where
        // speech resumes (1166's reader, 21.8); a line that runs on has words the decode missed, so the start stays.
        $closesLine = trim(substr($line['text'], strlen($sentence[1]))) === '';
        $resumes = $pause['word_after']['start']
            ?? ($closesLine ? array_find($cues, static fn (array $cue): bool => $cue['start'] >= $line['end'] - EdgeTimings::CUE_BOUNDARY_TOLERANCE)['start'] ?? null : null);
        if ($pause === null || $resumes === null) {
            return $decision;
        }
        $time = max((float) $pause['start'], (float) $resumes - EdgeTimings::FIRST_WORD_LEAD);

        return $time <= $decision['time'] ? $decision : ['time' => $time, 'chosen_pause' => ['start' => $pause['start'], 'end' => $pause['end']],
            'word_before' => $pause['word_before'], 'word_after' => $pause['word_after']];
    }

    /**
     * The reading's only announcement, clipped by the recording's opening, opens on its last comma clause where that is
     * the bare reference: 1157's "to 2 Chronicles, 2 Chronicles chapter 30." opens on "2 Chronicles chapter 30."
     * (operator 12-01: a clipped sentence is never ideal, but one whole reference beats both losing it and keeping
     * "to"). Otherwise the clipped announcement stays whole.
     *
     * @param  list<array{start: float, end: float, word: string}>  $words
     * @param  array{start: float, end: float, cues: list<array{start: float, end: float, text: string}>}  $window
     * @param  array{time: float, chosen_pause: array{start: float, end: float}, word_before: array{start: float, end: float, word: string}|null, word_after: array{start: float, end: float, word: string}|null, candidate_anchors?: list<array{start: float, end: float, word: string}>}  $decision
     * @return array{time: float, chosen_pause: array{start: float, end: float}, word_before: array{start: float, end: float, word: string}|null, word_after: array{start: float, end: float, word: string}|null, candidate_anchors?: list<array{start: float, end: float, word: string}>}
     */
    private function atClosingReference(string $sentence, array $words, array $window, array $decision): array
    {
        $comma = strrpos($sentence, ',');
        $clause = $comma === false ? '' : trim(substr($sentence, $comma + 1));
        if ($clause === '' || preg_match(EdgeTimings::BARE_REFERENCE, $clause) !== 1) {
            return $decision;
        }
        $run = array_slice(explode(' ', DecodedWords::normalize($clause)), 0, 2);
        $first = $this->sayingOf($words, $run, $this->timesSaid($sentence, $run), last: false);
        $pause = $first === null ? null : array_find(DecodedWords::pauses($words, $window), static fn (array $pause): bool => $pause['word_after'] !== null
            && abs($pause['word_after']['start'] - $first['start']) <= 0.001);
        if ($pause === null) {
            return $decision;
        }
        $time = max((float) $pause['start'], (float) $first['start'] - EdgeTimings::FIRST_WORD_LEAD);

        return $time <= $decision['time'] ? $decision : ['time' => $time, 'chosen_pause' => ['start' => $pause['start'], 'end' => $pause['end']],
            'word_before' => $pause['word_before'], 'word_after' => $pause['word_after']];
    }

    /**
     * How many times a run of normalised words is said in a text.
     *
     * @param  list<string>  $run
     */
    private function timesSaid(string $text, array $run): int
    {
        $said = explode(' ', DecodedWords::normalize($text));
        $times = 0;
        for ($at = 0; $at + count($run) <= count($said); $at++) {
            $times += array_slice($said, $at, count($run)) === $run ? 1 : 0;
        }

        return $times;
    }

    /**
     * The decoded word that opens (or, with `last`, closes) the n-th saying of a run of normalised words, if heard that often.
     *
     * @param  list<array{start: float, end: float, word: string}>  $words
     * @param  list<string>  $run
     * @return array{start: float, end: float, word: string}|null
     */
    public function sayingOf(array $words, array $run, int $times, bool $last): ?array
    {
        usort($words, static fn (array $a, array $b): int => $a['start'] <=> $b['start']);
        $tokens = [];
        foreach ($words as $index => $word) {
            foreach (explode(' ', DecodedWords::normalize($word['word'])) as $token) {
                if ($token !== '') {
                    $tokens[] = ['token' => $token, 'word' => $index];
                }
            }
        }
        for ($at = 0; $run !== [] && $at + count($run) <= count($tokens); $at++) {
            if (array_column(array_slice($tokens, $at, count($run)), 'token') === $run && --$times === 0) {
                return $words[$tokens[$last ? $at + count($run) - 1 : $at]['word']];
            }
        }

        return null;
    }
}
