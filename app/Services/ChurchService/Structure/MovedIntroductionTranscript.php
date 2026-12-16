<?php

declare(strict_types=1);

namespace App\Services\ChurchService\Structure;

use App\Services\ChurchService\SectionPublication\SongLyricsOutsideSection;

/**
 * What the transcript says about a song start {@see SongMusicalIntroduction} moved back over music.
 *
 * The move reads only 5 s windows of sound, so every move went to a reviewer (register D6,
 * amended 10-24: 3 of 13 heard moves were wrong). The transcript settles most of them (operator,
 * 17 December, on 796): an invitation to sing that finishes its sentence, then nothing said until
 * the singing, leaves only the introduction between. Replayed over the corpus on 17 December it
 * settled 20 of 39 moves; the nine of those heard or set by ear were all within 3 s of the
 * operator's start (796 and 1117 open 3 s early, on silence after the invitation). It still asks
 * about 1329, whose start fell inside "…even over in the graveyard, we need...", and 1232, which
 * took in the end of the song before. The song's own lines transcribed inside the moved part are
 * its opening, not words said over the introduction: that settled 3 more (1252, 1240, 1011), and
 * judging a sentence broken off by its last word rather than a missing full stop 3 more (1149's
 * "Lord be my vision" among them): 26 of 39.
 */
final class MovedIntroductionTranscript
{
    /** How far before the new start the invitation is looked for. */
    private const PRIOR_SECONDS = 20.0;

    /** Whisper's filler over sound it cannot hear, and a congregation's "Amen", are not words said into the music. */
    private const FILLER = ['thank you.', 'thank you', 'you', '.', '. . .', 'amen.', 'amen', ''];

    /** A line shorter than this is a placeholder copy, as 796's title at the moved start. */
    private const MINIMUM_LINE_SECONDS = 0.05;

    private const INVITATION = '/\b(stand|standing|sing|song|hymn|carol|number \d+)\b/i';

    /**
     * A line broken off: whisper's ellipsis for words it lost (1329's "we need..."), or a word a
     * sentence cannot end on. A title read without a full stop has finished (1149's "Lord be my
     * vision", 17 December: asking about a missing full stop asked about 4 right starts).
     */
    private const BROKEN_OFF = '/(\.\.\.|…|\b(a|an|the|this|these|and|or|but|of|to|in|on|at|by|for|from|with|we|you|our|your|my|his|their|its|is|are|was|that|as|so|if|when),?)$/iu';

    /** Word pairs shared with the lyrics that make lines the song's: the lyrics detector's floor, above stock phrases. */
    private const MINIMUM_LYRIC_PAIRS = 2;

    /** Margin either side of a time within which a line touching it counts as touching. */
    private const TOLERANCE = 0.3;

    /**
     * A start inside a spoken line moves to where the line ends: a song never opens mid-sentence.
     *
     * @param  list<array{start: float, end: float, text: string}>  $cues
     */
    public function outsideSpeech(float $start, array $cues): float
    {
        foreach ($cues as $cue) {
            if ($this->isSpoken($cue) && $cue['start'] < $start - self::TOLERANCE && $cue['end'] > $start + self::TOLERANCE) {
                $start = (float) $cue['end'];
            }
        }

        return $start;
    }

    /**
     * Why a reviewer still has to hear the moved start, or null when the transcript settles it.
     *
     * @param  float  $start  Where the move put the start
     * @param  float  $firstSung  Where the song started before the move
     * @param  list<array{start: float, end: float, text: string}>  $cues
     * @param  list<array{start: float, end: float}>  $otherSongs  The run's other song spans
     * @param  array<string, true>  $songLyricPairs  The song's lyrics as {@see SongLyricsOutsideSection::wordPairs()}
     */
    public function reasonToAsk(float $start, float $firstSung, array $cues, array $otherSongs, array $songLyricPairs = []): ?string
    {
        $spoken = array_values(array_filter($cues, $this->isSpoken(...)));

        $between = array_values(array_filter($spoken, static fn (array $cue): bool => $cue['start'] > $start + self::TOLERANCE && $cue['start'] < $firstSung - 0.5));
        if ($between !== [] && ! $this->isTheSongsOwnSinging($between, $songLyricPairs)) {
            return 'words fall between the new start and the singing';
        }

        $before = array_values(array_filter($spoken, static fn (array $cue): bool => $cue['end'] <= $start + self::TOLERANCE && $cue['end'] >= $start - self::PRIOR_SECONDS));
        $last = $before === [] ? null : $before[count($before) - 1];

        if ($last === null) {
            return 'no words come before the new start';
        }

        $middle = ($last['start'] + $last['end']) / 2;
        if (array_any($otherSongs, static fn (array $song): bool => $middle >= $song['start'] && $middle <= $song['end'])) {
            return 'the new start follows another song';
        }

        if (preg_match(self::INVITATION, implode(' ', array_column($before, 'text'))) !== 1) {
            return 'nothing before the new start invites singing';
        }

        if (preg_match(self::BROKEN_OFF, trim($last['text'])) === 1) {
            return 'the words before the new start break off mid-sentence';
        }

        return null;
    }

    /**
     * Lines that are the song itself, transcribed before where its clip first started (1252, 1240,
     * 1011): together they share {@see self::MINIMUM_LYRIC_PAIRS} word pairs with its lyrics, and
     * none with content of its own shares none.
     *
     * @param  non-empty-list<array{start: float, end: float, text: string}>  $lines
     * @param  array<string, true>  $songLyricPairs
     */
    private function isTheSongsOwnSinging(array $lines, array $songLyricPairs): bool
    {
        $shared = [];

        foreach ($lines as $line) {
            $pairs = SongLyricsOutsideSection::wordPairs($line['text']);
            $matched = array_intersect_key($pairs, $songLyricPairs);

            if ($matched === [] && count($pairs) >= self::MINIMUM_LYRIC_PAIRS) {
                return false;
            }

            $shared += $matched;
        }

        return count($shared) >= self::MINIMUM_LYRIC_PAIRS;
    }

    /** @param  array{start: float, end: float, text: string}  $cue */
    private function isSpoken(array $cue): bool
    {
        return $cue['end'] - $cue['start'] >= self::MINIMUM_LINE_SECONDS
            && ! in_array(mb_strtolower(trim($cue['text'])), self::FILLER, true);
    }
}
