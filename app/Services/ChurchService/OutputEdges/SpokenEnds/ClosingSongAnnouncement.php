<?php

declare(strict_types=1);

namespace App\Services\ChurchService\OutputEdges\SpokenEnds;

/**
 * A talk that closes on a bare song announcement ("Well, let's sing again.") ends at the sentence before it
 * (operator, 25 December 2026).
 *
 * Only a bare one goes: every word of the sentence arranges the singing, up to a title or a number. One that carries on
 * the talk's point stays ("let's sing about the Lord being our shepherd", "we're going to do that now as we sing"), and so does one whose song was already announced
 * just before, which would be left hanging ("And our next song reminds us of that."). A title read out after it goes with it. The announcement must open a transcript line, since the end is placed from the line before.
 */
class ClosingSongAnnouncement
{
    /** The words that arrange singing and say nothing else. */
    private const string ARRANGING = "well|now|so|and|then|ok|okay|right|let|let's|lets|us|we|we're|we'll|are|going|to|will|shall|can|just|as|please|stand|standing|up|remain|sit|seated"
        .'|sing|singing|again|once|more|another|a|an|one|two|the|this|these|our|next|final|last|closing|second|first|it|them|through|together|song|songs|hymn|hymns|carol|carols|in|of|back|continue|before|time';

    /** A title or a number, after which any words may follow. "A number of songs that speak of Jesus" is neither (1330). */
    private const string TITLE = "\b(?:(?:which|it|and it) is |it's )?(?:(?<=song |hymn |carol |one |is |it's )(?:entitled|called|titled)|number \d+)\b.*";

    /** A sentence that already announces the song. A talk may speak of singing otherwise: 1327's monk "learned to sing about Jesus". */
    private const string ANNOUNCES = "/\b(?:let's|let us|we'll|we will|we're going|we are going|we go on|we sing|go on and|as we|shall we)\b.*\b(?:sing|song|songs|hymn|carol)\b|\b(?:next|first|second|this|last|final) (?:song|hymn|carol)\b/i";

    /** How many sentences before are asked whether they announce it. */
    private const int SENTENCES_BEFORE = 3;

    /** What is said after the announcement, a title or a number, is no longer than this. */
    private const float REST = 10.0;

    /** How far back from the end the sentences are read. */
    private const float REACH = 45.0;

    /**
     * The transcript line before a closing announcement, in the form the introduction answer names a sermon's last line in
     * (K16); null where the talk does not close on a bare one.
     *
     * @param  list<array{start: float, end: float, text: string}>  $cues
     * @return array{end: float, ties_to_sermon: null, line: string}|null
     */
    public function lineBefore(array $cues, float $start, float $end): ?array
    {
        $lines = array_values(array_filter($cues, static fn (array $cue): bool => $cue['start'] >= max($start, $end - self::REACH) - 0.001
            && $cue['start'] < $end - 0.3 && trim($cue['text']) !== ''));
        $sentences = $this->sentences($lines);

        foreach ($sentences as $index => $sentence) {
            $kept = $sentence['line'] === null ? null : ($lines[$sentence['line'] - 1] ?? null);
            if ($index === 0 || $kept === null || ! $this->isBare($sentence['text'])
                || array_any(array_slice($sentences, max(0, $index - self::SENTENCES_BEFORE), min($index, self::SENTENCES_BEFORE)),
                    static fn (array $before): bool => preg_match(self::ANNOUNCES, $before['text']) === 1)) {
                continue;
            }
            $after = $sentences[$index + 1]['starts'] ?? null;

            return $after !== null && $end - $after > self::REST ? null : ['end' => $kept['end'], 'ties_to_sermon' => null, 'line' => trim($kept['text'])];
        }

        return null;
    }

    private function isBare(string $sentence): bool
    {
        $words = trim((string) preg_replace("/[^a-z0-9' ]+/", ' ', strtolower(str_replace('’', "'", $sentence))));
        $words = trim((string) preg_replace('/\s+/', ' ', (string) preg_replace('/'.self::TITLE.'/', '', $words)));

        // "As we sing our next song." finishes the sentence before it (1351).
        return ! str_starts_with($words, 'as ') && preg_match('/\bsing\b/', $words) === 1 && preg_match('/^(?:(?:'.self::ARRANGING.')(?: |$))+$/', $words) === 1;
    }

    /**
     * The lines' sentences, each with when it starts and the line it opens, or null for one that opens inside a line.
     *
     * @param  list<array{start: float, end: float, text: string}>  $lines
     * @return list<array{text: string, starts: float, line: int|null}>
     */
    private function sentences(array $lines): array
    {
        $sentences = [];
        $open = null;

        foreach ($lines as $line => $cue) {
            foreach (preg_split('/(?<=[.?!])\s+/', trim($cue['text'])) ?: [] as $part => $text) {
                $open = $open === null ? ['text' => $text, 'starts' => $cue['start'], 'line' => $part === 0 ? $line : null]
                    : [...$open, 'text' => $open['text'].' '.$text];

                if (preg_match('/[.?!]$/', $text) === 1) {
                    $sentences[] = $open;
                    $open = null;
                }
            }
        }

        return $open === null ? $sentences : [...$sentences, $open];
    }
}
