<?php

declare(strict_types=1);

namespace App\Services\ChurchService\OutputEdges\SpokenEnds;

use App\Models\ServiceSection;
use App\Services\ChurchService\OutputEdges\OutputEdgeEvidence;

/**
 * A talk that closes on a bare song announcement ("Well, let's sing again.") ends at the sentence before it
 * (operator, 25 December 2026).
 *
 * Only a bare one goes: every word of the sentence arranges the singing, up to a title or a number. One that carries on
 * the talk's point stays ("let's sing about the Lord being our shepherd", "we're going to do that now as we sing"), and so does one whose song was already announced
 * just before, which would be left hanging ("And our next song reminds us of that."). The announcement must open a transcript line, since the end is placed from the line before.
 *
 * Whatever is said after it goes with it only when all of it is accounted for: more arranging, or the next song's title or
 * lines read out. One word that is neither may be a closing thought, and the whole ending stays (#1564).
 */
class ClosingSongAnnouncement
{
    /** What comes before a title, or a number. "A number of songs that speak of Jesus" is neither (1330). */
    private const string NAMING = "(?:(?:which|it) is |it's )?(?:(?<=song |hymn |carol |one |is |it's )(?:entitled|called|titled)|number \d+)";

    /** The words that arrange singing and say nothing else. */
    private const string ARRANGING = "well|now|so|and|then|ok|okay|right|let|let's|lets|us|we|we're|we'll|are|going|to|will|shall|can|just|as|please|stand|standing|up|remain|sit|seated"
        .'|sing|singing|again|once|more|another|a|an|one|two|the|this|these|our|next|final|last|closing|second|first|it|them|through|together|song|songs|hymn|hymns|carol|carols|in|of|back|continue|before|time';

    /** What a song is called in a word: "a missionary hymn" (1348), "one of my favourite carols" (1293); and an "Amen" (1285). They tell of the song, not of the talk. */
    private const string AROUND_THE_SONG = "(?:my )?[a-z']+ (?:song|hymn|carol)s?|amen";

    /** A sentence that already announces the song. A talk may speak of singing otherwise: 1327's monk "learned to sing about Jesus". */
    private const string ANNOUNCES = "/\b(?:let's|let us|we'll|we will|we're going|we are going|we go on|we sing|go on and|as we|shall we)\b.*\b(?:sing|song|songs|hymn|carol)\b|\b(?:next|first|second|this|last|final) (?:song|hymn|carol)\b/i";

    /** How many sentences before are asked whether they announce it. */
    private const int SENTENCES_BEFORE = 3;

    /**
     * The transcript line before a closing announcement, in the form the introduction answer names a sermon's last line in
     * (K16); null where the talk does not close on a bare one. Preparation asks this for the words at the new end, and the
     * planner for the end itself, so both must pass the talk's detected bounds.
     *
     * @return array{end: float, ties_to_sermon: null, line: string}|null
     */
    public function lineBefore(OutputEdgeEvidence $evidence, float $start, float $end): ?array
    {
        $lines = array_values(array_filter($evidence->cues(), static fn (array $cue): bool => $cue['start'] >= $start - 0.001
            && $cue['start'] < $end - 0.3 && trim($cue['text']) !== ''));
        $sentences = $this->sentences($lines);

        foreach ($sentences as $index => $sentence) {
            $kept = $sentence['line'] === null ? null : ($lines[$sentence['line'] - 1] ?? null);
            if ($index === 0 || $kept === null || ! $this->isBare($sentence['text'])
                || array_any(array_slice($sentences, max(0, $index - self::SENTENCES_BEFORE), min($index, self::SENTENCES_BEFORE)),
                    static fn (array $before): bool => preg_match(self::ANNOUNCES, $before['text']) === 1)) {
                continue;
            }
            $song = $this->nextSong($evidence, $start);

            // The first one decides: a later "let's stand and sing" ends an introduction that has already begun (1259).
            return array_all(array_slice($sentences, $index), fn (array $said): bool => $this->isAccountedFor($said['text'], $song))
                ? ['end' => $kept['end'], 'ties_to_sermon' => null, 'line' => trim($kept['text'])] : null;
        }

        return null;
    }

    private function isBare(string $sentence): bool
    {
        $words = trim((string) preg_replace('/\b'.self::NAMING.'\b.*/', '', $this->words($sentence)));

        // "As we sing our next song." finishes the sentence before it (1351).
        return ! str_starts_with($words, 'as ') && preg_match('/\bsing\b/', $words) === 1 && preg_match('/^(?:(?:'.self::ARRANGING.')(?: |$))+$/', $words) === 1;
    }

    /**
     * Whether a sentence only arranges the singing, or reads out the song from the start of its title or of a line, with
     * arranging either side ("Facing a task, task unfinished", 1348).
     *
     * A title given by name may have one word misheard: 1341's "a hymn entitled, He will hold you to us" is He Will Hold Me
     * Fast. Two unexplained words can say something, so they stay.
     *
     * @param  string  $song  {@see self::nextSong()}
     */
    private function isAccountedFor(string $sentence, string $song): bool
    {
        $words = explode(' ', $this->words($sentence));

        for ($from = 0; $from <= count($words); $from++) {
            $before = implode(' ', array_slice($words, 0, $from));
            if (! $this->arranges($before)) {
                continue;
            }
            $misheard = preg_match('/\b(?:entitled|called|titled)$/', $before);
            for ($to = count($words); $to > $from; $to--) {
                $unexplained = array_filter(array_slice($words, $to), fn (string $word): bool => ! $this->arranges($word));
                if (count($unexplained) <= $misheard && preg_match('/\n'.implode(' \n?', array_slice($words, $from, $to - $from)).' /', $song) === 1) {
                    return true;
                }
            }
        }

        return $this->arranges(implode(' ', $words));
    }

    private function arranges(string $words): bool
    {
        return preg_match('/^(?:(?:'.self::NAMING.'|'.self::AROUND_THE_SONG.'|'.self::ARRANGING.')(?: |$))*$/', $words) === 1;
    }

    /** The next song's titles and lyrics, each line opening with a line break and every word followed by a space. */
    private function nextSong(OutputEdgeEvidence $evidence, float $start): string
    {
        $section = $evidence->songSections()->first(static fn (ServiceSection $section): bool => (float) $section->start_time > $start);
        $id = $section?->resolvedSongId();
        if ($id === null) {
            return '';
        }
        $song = $evidence->serviceSongs()->firstWhere('id', $id);
        $titles = (string) preg_replace('/#\s*\d+/', '', $song?->title."\n".$song?->alternate_title);
        $lines = array_filter(array_map($this->words(...), explode("\n", $titles."\n".$evidence->lyricsOf($section))));

        return "\n".implode(" \n", $lines).' ';
    }

    /** The words as they are compared: a word stammered or repeated counts once. */
    private function words(string $text): string
    {
        $words = trim((string) preg_replace("/[^a-z0-9']+/", ' ', strtolower(str_replace('’', "'", $text))));

        return (string) preg_replace("/(?<![a-z0-9'])([a-z0-9']+)(?: \\1(?![a-z0-9']))+/", '$1', $words);
    }

    /**
     * The lines' sentences, each with the line it opens, or null for one that opens inside a line.
     *
     * @param  list<array{start: float, end: float, text: string}>  $lines
     * @return list<array{text: string, line: int|null}>
     */
    private function sentences(array $lines): array
    {
        $sentences = [];
        $open = null;

        foreach ($lines as $line => $cue) {
            foreach (preg_split('/(?<=[.?!])\s+/', trim($cue['text'])) ?: [] as $part => $text) {
                $open = $open === null ? ['text' => $text, 'line' => $part === 0 ? $line : null]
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
