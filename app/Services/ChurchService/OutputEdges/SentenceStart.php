<?php

declare(strict_types=1);

namespace App\Services\ChurchService\OutputEdges;

use App\Services\ChurchService\TranscriptCueEvidence;

/**
 * Whether a time is at the start of a sentence, and where the nearest one is, by a decode's words or the transcript's lines.
 */
final class SentenceStart
{
    /** A pause this long before a word makes it a start when no sentence-final stop is in reach. */
    private const SENTENCE_START_PAUSE = 0.5;

    /**
     * Whether a start is at a sentence's first word, and where the sentence it is in begins when not.
     * The start is kept where the word before it closes a sentence and no word straddles it. Otherwise
     * the nearest earlier word after sentence-final punctuation is taken, within reach and not before
     * the floor; failing that, the nearest after a pause of about half a second. A pause alone is not
     * enough for a start the rule is judging ("was | right."), so only a stop keeps one. A start inside a sentence's
     * last word moves on to the next sentence's first word, where `sentenceEndsHere` says the transcript agrees
     * ({@see self::transcriptSentenceEndsAt()}).
     *
     * @param  list<array{start: float, end: float, word: string}>  $words  Lexical words, punctuation joined
     * @param  list<array{start: float, end: float, text: string}>  $cues
     * @return array{kind: 'kept'|'moved'|'unresolved', time: float, word_before: array{start: float, end: float, word: string}|null, word_after: array{start: float, end: float, word: string, smeared?: bool}|null, rule?: string}
     */
    public static function sentenceStartFor(array $words, float $time, float $floor, bool $sentenceEndsHere = true, array $cues = []): array
    {
        usort($words, static fn (array $a, array $b): int => $a['start'] <=> $b['start']);
        $count = count($words);
        $next = $count;
        foreach ($words as $position => $word) {
            if ($word['end'] > $time + EdgeTimings::SENTENCE_START_SLACK) {
                $next = $position;

                break;
            }
        }
        $inside = $next < $count && $words[$next]['start'] < $time - EdgeTimings::SENTENCE_START_SLACK;
        // Inside a sentence's last word, whose stop the decode stretches over the silence after it: the start
        // belongs to the sentence after it (939's "…look forward to. | We're going to turn", 12-01).
        if ($sentenceEndsHere && $inside && self::closesSentenceOrPrayer($words[$next]['word']) && isset($words[$next + 1])) {
            $placed = self::inThePauseBefore($words[$next], $words[$next + 1], $floor);
            if ($placed > $time) {
                return self::sentenceStartResult('moved', $placed, $words[$next], $words[$next + 1], 'after_stop');
            }
        }
        $previous = $words[$next - 1] ?? null;
        if (! $inside && ($previous === null || self::closesSentenceOrPrayer($previous['word'])
            || (($words[$next]['start'] ?? $time) - $previous['end'] >= EdgeTimings::SENTENCE_START_LONG_PAUSE
                && ! self::continuesPhrase($cues, $words, $next, $time)))) {
            return self::sentenceStartResult('kept', $time, $previous, $words[$next] ?? null);
        }

        $pause = null;
        for ($position = $inside ? $next : $next - 1; $position >= 0 && $words[$position]['start'] >= $floor - 0.001; $position--) {
            $before = $words[$position - 1] ?? null;
            if ($before === null) {
                // Nothing decoded between the floor and the first word: that silence is the pause.
                if ($pause === null && $words[$position]['start'] - $floor >= self::SENTENCE_START_PAUSE) {
                    return self::sentenceStartResult('moved', self::inThePauseBefore(null, $words[$position], $floor), null, $words[$position], 'pause');
                }

                break;
            }
            if (self::closesSentenceOrPrayer($before['word'])) {
                return self::sentenceStartResult('moved', self::inThePauseBefore($before, $words[$position], $floor), $before, $words[$position], 'sentence_stop');
            }
            if ($pause === null && $words[$position]['start'] - $before['end'] >= self::SENTENCE_START_PAUSE) {
                $pause = $position;
            }
        }
        if ($pause !== null) {
            return self::sentenceStartResult('moved', self::inThePauseBefore($words[$pause - 1], $words[$pause], $floor), $words[$pause - 1], $words[$pause], 'pause');
        }

        return self::sentenceStartResult('unresolved', $time, $previous, $words[$next] ?? null);
    }

    /**
     * A long pause does not break a phrase the transcript also heard across the gap.
     * Require neighbours on both sides in one sentence, excluding unreliable word times.
     *
     * @param  list<array{start: float, end: float, text: string}>  $cues
     * @param  list<array{start: float, end: float, word: string, smeared?: bool}>  $words
     */
    private static function continuesPhrase(array $cues, array $words, int $next, float $time): bool
    {
        if ($next < 2 || ! isset($words[$next])) {
            return false;
        }
        $phrase = array_slice($words, $next - 2, 3);
        foreach ($phrase as $word) {
            if (($word['smeared'] ?? false) || $word['end'] <= $word['start']) {
                return false;
            }
        }
        $tokens = TranscriptCueEvidence::tokens(implode(' ', array_column($phrase, 'word')));
        if (count($tokens) < 3) {
            return false;
        }
        foreach ($cues as $cue) {
            if ($cue['start'] > $time || $cue['end'] < $time) {
                continue;
            }
            foreach (preg_split('/[.!?…]+/u', $cue['text']) ?: [] as $sentence) {
                if (str_contains(' '.implode(' ', TranscriptCueEvidence::tokens($sentence)).' ', ' '.implode(' ', $tokens).' ')) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param  'kept'|'moved'|'unresolved'  $kind
     * @param  array{start: float, end: float, word: string}|null  $before
     * @param  array{start: float, end: float, word: string, smeared?: bool}|null  $after
     * @return array{kind: 'kept'|'moved'|'unresolved', time: float, word_before: array{start: float, end: float, word: string}|null, word_after: array{start: float, end: float, word: string, smeared?: bool}|null, rule?: string}
     */
    public static function sentenceStartResult(string $kind, float $time, ?array $before, ?array $after, ?string $rule = null): array
    {
        $result = ['kind' => $kind, 'time' => $time,
            'word_before' => $before === null ? null : ['start' => $before['start'], 'end' => $before['end'], 'word' => $before['word']],
            'word_after' => match (true) {
                $after === null => null,
                ($after['smeared'] ?? false) === true => ['start' => $after['start'], 'end' => $after['end'], 'word' => $after['word'], 'smeared' => true],
                default => ['start' => $after['start'], 'end' => $after['end'], 'word' => $after['word']],
            }];

        return $rule === null ? $result : [...$result, 'rule' => $rule];
    }

    /**
     * Whether a start sits between two of the transcript's lines where the first closes a sentence and the second opens
     * one: in the gap between them, or at either edge of it. A start inside a line, or after a line that closes no
     * sentence, is not (1036's "we're going to have Mark's reading now").
     *
     * @param  list<array{start: float, end: float, text: string}>  $cues
     */
    public static function transcriptSentenceGapAt(array $cues, float $time): bool
    {
        $before = null;
        $after = null;
        foreach ($cues as $cue) {
            if ($cue['start'] < $time - EdgeTimings::SENTENCE_START_SLACK && $cue['end'] > $time + EdgeTimings::SENTENCE_START_SLACK) {
                return false;
            }
            if ($cue['end'] <= $time + EdgeTimings::SENTENCE_START_SLACK && ($before === null || $cue['end'] >= $before['end'])) {
                $before = $cue;
            }
            if ($cue['start'] >= $time - EdgeTimings::SENTENCE_START_SLACK && ($after === null || $cue['start'] < $after['start'])) {
                $after = $cue;
            }
        }

        return $before !== null && $after !== null && self::closesSentence($before['text']) && preg_match('/^\s*["\'\x{201C}\x{2018}]?\p{Lu}/u', $after['text']) === 1;
    }

    /**
     * Whether the transcript's first line from a time on follows a pause of {@see EdgeTimings::SENTENCE_START_LONG_PAUSE}.
     *
     * @param  list<array{start: float, end: float, text: string}>  $cues
     */
    public static function opensAfterALongPause(array $cues, float $time): bool
    {
        $starts = array_column(array_filter($cues, static fn (array $cue): bool => $cue['start'] >= $time - EdgeTimings::SENTENCE_START_SLACK), 'start');
        $ends = $starts === [] ? [] : array_column(array_filter($cues, static fn (array $cue): bool => $cue['start'] < min($starts)), 'end');

        return $ends !== [] && min($starts) - max($ends) >= EdgeTimings::SENTENCE_START_LONG_PAUSE;
    }

    /**
     * Whether the transcript line a start falls in closes a sentence within {@see self::SENTENCE_START_PAUSE} after it:
     * 939's "…look forward to." ending 0.21 s on, not 1198's "Good evening everyone." with 1.2 s to run (12-01).
     *
     * @param  list<array{start: float, end: float, text: string}>  $cues
     */
    public static function transcriptSentenceEndsAt(array $cues, float $time): bool
    {
        $line = array_find($cues, static fn (array $cue): bool => $cue['start'] <= $time && $cue['end'] >= $time);

        return $line !== null && $line['end'] - $time <= self::SENTENCE_START_PAUSE && self::closesSentenceOrPrayer($line['text']);
    }

    /**
     * Where the cut goes in the pause before a sentence's first word: the middle, but never more than
     * half a second before the word, so a long pause (room noise, an outro) is not carried in, and
     * never less than a tenth of a second before it where the pause allows, so the word's onset is whole.
     *
     * @param  array{start: float, end: float, word: string}|null  $before  Null where nothing was decoded back to the floor
     * @param  array{start: float, end: float, word: string}  $word
     */
    private static function inThePauseBefore(?array $before, array $word, float $floor): float
    {
        // The word before is judged by its start: a stop's token stretches its end over the silence after it. A word
        // decoded at speaking length is not stretched, so the start never goes inside it (964's "…rayer", 12-06).
        $gapStart = match (true) {
            $before === null => $floor,
            $before['end'] - $before['start'] <= EdgeTimings::LONGEST_SPOKEN_WORD => max($floor, $before['end']),
            default => max($floor, $before['start']),
        };
        $middle = ($gapStart + $word['start']) / 2;

        return max($gapStart, min(max($middle, $word['start'] - 0.5), $word['start'] - 0.1));
    }

    /** A prayer's closing "amen" ends its item, whether or not the decode gave it a full stop (1376, 1036, 1212 and 1297). */
    public static function closesSentenceOrPrayer(string $text): bool
    {
        $tokens = TranscriptCueEvidence::tokens($text);

        return self::closesSentence($text) || end($tokens) === 'amen';
    }

    public static function closesSentence(string $text): bool
    {
        return preg_match('/[.!?…][\'"’”)]*$/u', trim($text)) === 1;
    }
}
