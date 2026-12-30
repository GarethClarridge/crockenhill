<?php

declare(strict_types=1);

namespace App\Services\ChurchService\OutputEdges;

use App\Services\ChurchService\OutputEdges\SongEnds\SongCutBefore;

/**
 * What the edge rules ask of a decode's words: how they are compared, where the pauses between them are, and which were never said.
 */
final class DecodedWords
{
    /** A word decoded over this long is smeared wherever it falls (68c88f92's "do", 17 s); no word is said so slowly. */
    public const SMEARED_ANYWHERE = 3.0;

    /** Words decoded this close together, three of them at once, are stacked, not said ({@see self::stackedAfter()}). */
    private const STACKED_WORDS_SECONDS = 0.05;

    public static function normalize(string $text): string
    {
        return trim((string) preg_replace('/[^a-z0-9]+/', ' ', strtolower($text)));
    }

    public static function endsSentence(string $text): bool
    {
        return preg_match('/[.!?][\'"’”)]*$/u', trim($text)) === 1;
    }

    /**
     * The transcript between two times as timed tokens: the decoded words inside the window, and
     * outside it each cue's words spread evenly over the cue. A cue running into the window keeps
     * only the words the window's decode does not already hold.
     *
     * @param  list<array{start: float, end: float, text: string}>  $cues
     * @param  list<array{start: float, end: float, word: string}>  $words
     * @param  array{start: float, end: float}  $window
     * @return list<array{start: float, end: float, word: string}>
     */
    public static function tokens(array $cues, array $words, array $window, float $from, float $to): array
    {
        $inWindow = array_values(array_filter($words, static fn (array $word): bool => ($word['start'] + $word['end']) / 2 >= $window['start']
            && ($word['start'] + $word['end']) / 2 <= $window['end']));
        $tokens = array_map(static fn (array $word): array => ['start' => $word['start'], 'end' => $word['end'], 'word' => trim($word['word'])], $inWindow);

        foreach ($cues as $cue) {
            if ($cue['end'] <= $from || $cue['start'] >= $to || ($cue['start'] >= $window['start'] && $cue['end'] <= $window['end'])) {
                continue;
            }

            $parts = preg_split('/\s+/', trim($cue['text'])) ?: [];
            $count = count($parts);

            if ($count === 0) {
                continue;
            }

            $decoded = count(array_filter($inWindow, static fn (array $word): bool => $word['start'] < $cue['end'] && $word['end'] > $cue['start']));
            $step = ($cue['end'] - $cue['start']) / $count;
            // A cue running into the window from before keeps its opening words; one running out
            // of it keeps its closing words. A cue spanning the whole window keeps both.
            $keep = $cue['start'] < $window['start'] && $cue['end'] > $window['end']
                ? range(0, $count - 1)
                : ($cue['start'] < $window['start'] ? range(0, max(-1, $count - $decoded - 1)) : range(min($count, $decoded), $count - 1));

            foreach ($keep as $position) {
                if ($position < 0 || $position >= $count) {
                    continue;
                }

                $start = $cue['start'] + $position * $step;
                $end = $start + $step;

                if ($cue['start'] < $window['start'] && $cue['end'] > $window['end'] && $start < $window['end'] && $end > $window['start']) {
                    continue;
                }

                $tokens[] = ['start' => $start, 'end' => $end, 'word' => $parts[$position]];
            }
        }

        usort($tokens, static fn (array $a, array $b): int => $a['start'] <=> $b['start']);

        return array_values(array_filter($tokens, static fn (array $token): bool => $token['end'] > $from && $token['start'] < $to));
    }

    /**
     * Gaps in the window that no word is sounding in, in time order. The frontier is the latest
     * end of every word so far, so a gap after a short word inside a longer one is not a pause.
     *
     * @param  list<array{start: float, end: float, word: string}>  $words
     * @param  array{start: float, end: float}  $window
     * @return list<array{start: float, end: float, length: float, word_before: array{start: float, end: float, word: string, smeared?: bool}|null, word_after: array{start: float, end: float, word: string, smeared?: bool}|null}>
     */
    public static function pauses(array $words, array $window): array
    {
        usort($words, static fn (array $a, array $b): int => $a['start'] <=> $b['start']);
        $pauses = [];
        $left = null;
        $frontier = $window['start'];
        foreach ([...$words, null] as $right) {
            $end = $right['start'] ?? $window['end'];
            // A decode can end its last word a float's width past the window (1292's "old." at
            // 1506.0000000000002 in a window to 1506): that is no word sounding beyond it.
            if ($end >= $frontier - 0.001) {
                $pauses[] = ['start' => min($frontier, $end), 'end' => $end, 'length' => max(0.0, $end - $frontier), 'word_before' => $left, 'word_after' => $right];
            }
            if ($right !== null && $right['end'] >= $frontier) {
                $frontier = $right['end'];
                $left = $right;
            }
        }

        return $pauses;
    }

    /**
     * @param  list<array{start: float, end: float, word: string}>  $words
     * @param  array{start: float, end: float}  $window
     * @return list<array{start: float, end: float, word: string, window_start: float}>
     */
    public static function withWindow(array $words, array $window): array
    {
        return array_map(static fn (array $word): array => [...$word, 'window_start' => $window['start']], $words);
    }

    /**
     * Two decode windows can hear the same word: kept once, earliest window first.
     *
     * @param  list<array{start: float, end: float, word: string, window_start: float}>  $words
     * @return list<array{start: float, end: float, word: string, window_start: float}>
     */
    public static function merged(array $words): array
    {
        usort($words, static fn (array $a, array $b): int => [$a['start'], $a['end']] <=> [$b['start'], $b['end']]);
        $kept = [];

        foreach ($words as $word) {
            $last = $kept[count($kept) - 1] ?? null;

            if ($last !== null && abs($last['start'] - $word['start']) < 0.001 && abs($last['end'] - $word['end']) < 0.001) {
                continue;
            }

            $kept[] = $word;
        }

        return $kept;
    }

    /**
     * @param  array{start: float, end: float, word: string}  $word
     * @return array{start: float, end: float, word: string}
     */
    public static function plain(array $word): array
    {
        return ['start' => $word['start'], 'end' => $word['end'], 'word' => $word['word']];
    }

    /** @param list<array{start: float, end: float, word: string}> $words
     * @param  list<array{start: float, end: float, text: string}>  $cues
     */
    public static function disagrees(array $words, array $cues): bool
    {
        $normalize = self::normalize(...);
        $inCue = array_filter($words, static function (array $word) use ($cues): bool {
            foreach ($cues as $cue) {
                if ($word['start'] < $cue['end'] && $word['end'] > $cue['start']) {
                    return true;
                }
            }

            return false;
        });

        return $normalize(implode(' ', array_column($inCue, 'word'))) !== $normalize(implode(' ', array_column($cues, 'text')));
    }

    /**
     * The words with the decoder's smear taken out (J3). The decoder spreads a word back over the silence
     * before it: 4a35cf41's "Maybe" over 5 s, the 17 s "do" of 68c88f92's "Do you have your Bibles". Such a word
     * opens a run of speech (the first word, one after a pause of {@see EdgeTimings::OBSERVED_PAUSE}, or one after another
     * smeared word) and is decoded over more than {@see EdgeTimings::LONGEST_SPOKEN_WORD}, or is decoded over more than
     * {@see self::SMEARED_ANYWHERE} wherever it falls. It was said at the end of that stretch, as
     * {@see SongCutBefore::smearedOpening()} reads it after a song: it is put before the word after it said at speaking
     * pace by the time its letters take at the pace of the words that follow ({@see self::secondsPerLetter()}), and so
     * is each of a run of them. A slow word inside a run
     * ("recently," at 1.1 s) is left alone, and so is a smeared word with no word at speaking pace after it.
     * A word's own length is its letters' (a stop's token stretches the word before it over the silence after).
     *
     * @param  list<array{start: float, end: float, word: string}>  $words  Lexical, in time order
     * @param  list<array{start: float, end: float, word: string}>  $tokens  The decoder's own tokens
     * @return list<array{start: float, end: float, word: string, smeared: bool}>
     */
    public static function withoutSmear(array $words, array $tokens): array
    {
        $lettered = array_values(array_filter($tokens, static fn (array $token): bool => preg_match('/[\p{L}\p{N}]/u', $token['word']) === 1));
        $smeared = [];
        $opening = true;

        foreach ($words as $index => $word) {
            $lettersEnd = $word['start'];
            foreach ($lettered as $token) {
                if ($token['start'] >= $word['start'] - 0.001 && $token['end'] <= $word['end'] + 0.001) {
                    $lettersEnd = max($lettersEnd, $token['end']);
                }
            }
            $length = $lettersEnd - $word['start'];
            $opening = $opening || ($index > 0 && ! ($smeared[$index - 1] ?? false) && $word['start'] - $words[$index - 1]['end'] >= EdgeTimings::OBSERVED_PAUSE);
            $smeared[$index] = ($opening && $length > EdgeTimings::LONGEST_SPOKEN_WORD) || $length > self::SMEARED_ANYWHERE;
            $opening = $smeared[$index];
        }

        $retimed = [];
        $anchor = null;

        for ($index = count($words) - 1; $index >= 0; $index--) {
            $word = $words[$index];
            $retimed[$index] = ['start' => $word['start'], 'end' => $word['end'], 'word' => $word['word'], 'smeared' => false];
            if (! $smeared[$index]) {
                [$anchor, $pace] = [$word['start'], self::secondsPerLetter($words, $word['start'])];

                continue;
            }
            if ($anchor === null) {
                continue;
            }
            $start = max($word['start'], $anchor - self::letters($word['word']) * $pace);
            $retimed[$index] = ['start' => $start, 'end' => $anchor, 'word' => $word['word'], 'smeared' => true];
            $anchor = $start;
        }
        ksort($retimed);

        return array_values($retimed);
    }

    /**
     * How long a speaker takes over each letter, from the words said at speaking pace from a time on: the length a word
     * was given when it was drawn out over something else has to come from the words around it. A word with no length of
     * its own says nothing.
     *
     * @param  list<array{start: float, end: float, word: string, ...}>  $words
     */
    public static function secondsPerLetter(array $words, float $from): float
    {
        $timed = array_filter($words, static fn (array $word): bool => $word['start'] >= $from && $word['end'] > $word['start']
            && $word['end'] - $word['start'] <= EdgeTimings::LONGEST_SPOKEN_WORD);
        $letters = array_sum(array_map(static fn (array $word): int => self::letters($word['word']), $timed));

        return $letters === 0 ? 0.0 : array_sum(array_map(static fn (array $word): float => $word['end'] - $word['start'], $timed)) / $letters;
    }

    public static function letters(string $word): int
    {
        return (int) preg_match_all('/[\p{L}\p{N}]/u', $word);
    }

    /**
     * Whether a decode stacked the words after a smeared first word at one instant: three of the six that follow
     * starting within {@see self::STACKED_WORDS_SECONDS} of each other. Such a decode has no timing to place a start by
     * (1233's "Our~ | preacher for this morning is" all at 1425.53; 1328; 967; 12-01).
     *
     * @param  list<array{start: float, end: float, word: string}>  $words
     * @param  float  $firstStart  When the smeared first word starts
     */
    public static function stackedAfter(array $words, float $firstStart): bool
    {
        usort($words, static fn (array $a, array $b): int => $a['start'] <=> $b['start']);
        $following = array_slice(array_values(array_filter($words, static fn (array $word): bool => $word['start'] > $firstStart + 0.001)), 0, 6);
        foreach ($following as $word) {
            $together = array_filter($following, static fn (array $other): bool => abs($other['start'] - $word['start']) <= self::STACKED_WORDS_SECONDS);
            if (count($together) >= 3) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a lead-in decode heard speech: at least one word at speaking pace ({@see EdgeTimings::LONGEST_SPOKEN_WORD}). 1164's
     * lead-in over "…shows that it is just… Justice consists" decoded only "Thank" (5.4 s) and "you" (7.4 s), the
     * decoder's usual invention over quiet. Read as words, the silence before "Thank" carried the start back inside the
     * sentence the sound resumed in after a dropout (operator 12-10, against the 1101 ruling). Such a decode is no
     * evidence of where a sentence begins, so it neither carries the start back nor asks about it; moving a kept start on to its first heard word still uses it.
     * The decode is not checked against the transcript's words: a line can be the one that is wrong (1308's "God is
     * prayer to the Lord." for "Colossians chapter 4").
     *
     * @param  list<array{start: float, end: float, word: string}>  $words
     */
    public static function leadInHeardSpeech(array $words): bool
    {
        return array_any($words, static fn (array $word): bool => preg_match('/[\p{L}\p{N}]/u', $word['word']) === 1
            && $word['end'] - $word['start'] <= EdgeTimings::LONGEST_SPOKEN_WORD);
    }
}
