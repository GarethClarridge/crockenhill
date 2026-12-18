<?php

declare(strict_types=1);

namespace App\Services\Media\Audio;

use App\Services\ChurchService\AgreedEdgeWords;

/**
 * Transcript cues built from a decode's word timings rather than its segments.
 *
 * whisper.cpp opens a segment where its window or a pause opens, and its plain word starts can
 * spread the first words over the music before them: on run 1197 (2026-11-23) "Well, let's turn in
 * our Bibles" was timed from 1387 though spoken from 1403. A cue that starts 16 s early pulls the
 * sermon's start back into the hymn, so cues that decide edges are timed by words.
 */
final class WordTimedCues
{
    /** A pause between words this long starts a new cue (F11's measured floor, as recovery splices). */
    public const CUE_BREAK_SECONDS = 1.0;

    /** A cue is closed after this long, as a transcript line would be. */
    public const LONGEST_CUE_SECONDS = 10.0;

    /**
     * Decoder tokens timed by their aligned ends, by the edge words' rule
     * ({@see AgreedEdgeWords::aligned()}): a word ends at its aligned end and starts where the one
     * before ended, or {@see AgreedEdgeWords::AFTER_PAUSE} s before its own end after a pause.
     * Unlike that method, punctuation tokens are kept (at the previous word's end), so a cue keeps
     * its sentence breaks. Tokens without an aligned end keep the decoder's own times.
     *
     * @param  list<array{start: float, end: float, word: string, aligned_end?: float}>  $tokens  In decode order
     * @return list<array{start: float, end: float, word: string}>
     */
    public static function aligned(array $tokens, float $windowStart = 0.0): array
    {
        $timed = [];
        $previous = $windowStart;

        foreach ($tokens as $token) {
            if (! isset($token['aligned_end'])) {
                $timed[] = ['start' => $token['start'], 'end' => $token['end'], 'word' => $token['word']];
                $previous = max($previous, $token['end']);

                continue;
            }

            if (preg_match('/[\p{L}\p{N}]/u', $token['word']) !== 1) {
                $timed[] = ['start' => $previous, 'end' => $previous, 'word' => $token['word']];

                continue;
            }

            $end = max($previous, $token['aligned_end']);
            $timed[] = ['start' => max($previous, $end - AgreedEdgeWords::AFTER_PAUSE), 'end' => $end, 'word' => $token['word']];
            $previous = $end;
        }

        return $timed;
    }

    /**
     * Words joined into cues, broken at a pause or when a cue grows too long. whisper.cpp tokens carry
     * their own leading spaces, so a word split into tokens ("B" + "ibles") joins whole; whisper-1 returns
     * whole words with none ({@see self::areWholeWords()}), which are given theirs.
     *
     * @param  list<array{start: float, end: float, word: string}>  $words
     * @return list<array{start: float, end: float, text: string}>
     */
    public static function cues(array $words): array
    {
        $cues = [];
        $current = null;
        $wholeWords = self::areWholeWords($words);

        foreach ($words as $word) {
            // whisper-1 returns whole words with no spaces; joined as they are they would read "AmenLet".
            if ($wholeWords) {
                $word['word'] = ' '.ltrim($word['word']);
            }

            if ($current !== null && ($word['start'] - $current['end'] > self::CUE_BREAK_SECONDS || $word['end'] - $current['start'] > self::LONGEST_CUE_SECONDS)) {
                $cues[] = ['start' => $current['start'], 'end' => $current['end'], 'text' => trim($current['text'])];
                $current = null;
            }

            $current = $current === null
                ? ['start' => $word['start'], 'end' => $word['end'], 'text' => $word['word']]
                : ['start' => $current['start'], 'end' => $word['end'], 'text' => $current['text'].$word['word']];
        }

        if ($current !== null) {
            $cues[] = ['start' => $current['start'], 'end' => $current['end'], 'text' => trim($current['text'])];
        }

        return array_values(array_filter($cues, static fn (array $cue): bool => preg_match('/[\p{L}\p{N}]/u', $cue['text']) === 1));
    }

    /**
     * Whether these are whole words rather than decoder tokens: two or more lettered words and none of
     * them opens with a space. whisper.cpp opens every word it starts with one, so a run without any can
     * only be whisper-1's word list (its spaceless "Amen", "Let").
     *
     * @param  list<array{start: float, end: float, word: string}>  $words
     */
    private static function areWholeWords(array $words): bool
    {
        $lettered = array_values(array_filter($words, static fn (array $word): bool => preg_match('/[\p{L}\p{N}]/u', $word['word']) === 1));

        if (count($lettered) < 2) {
            return false;
        }

        return ! array_any($lettered, static fn (array $word): bool => preg_match('/^\s/u', $word['word']) === 1);
    }
}
