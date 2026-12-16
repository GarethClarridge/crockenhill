<?php

declare(strict_types=1);

namespace App\Services\ChurchService\Structure;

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
 * took in the end of the song before.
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

    /** A sentence that finishes: a full stop, question or exclamation mark, not an ellipsis. */
    private const FINISHED = '/(?<!\.)[.!?]["”’\']?$/u';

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
     */
    public function reasonToAsk(float $start, float $firstSung, array $cues, array $otherSongs): ?string
    {
        $spoken = array_values(array_filter($cues, $this->isSpoken(...)));

        $between = array_filter($spoken, static fn (array $cue): bool => $cue['start'] > $start + self::TOLERANCE && $cue['start'] < $firstSung - 0.5);
        if ($between !== []) {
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

        $text = trim($last['text']);
        if (preg_match(self::FINISHED, $text) !== 1 || str_ends_with($text, '...')) {
            return 'the words before the new start break off mid-sentence';
        }

        return null;
    }

    /** @param  array{start: float, end: float, text: string}  $cue */
    private function isSpoken(array $cue): bool
    {
        return $cue['end'] - $cue['start'] >= self::MINIMUM_LINE_SECONDS
            && ! in_array(mb_strtolower(trim($cue['text'])), self::FILLER, true);
    }
}
