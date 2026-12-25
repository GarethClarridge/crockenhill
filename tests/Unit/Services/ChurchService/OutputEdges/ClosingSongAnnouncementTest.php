<?php

declare(strict_types=1);

namespace Tests\Unit\Services\ChurchService\OutputEdges;

use App\Services\ChurchService\OutputEdges\SpokenEnds\ClosingSongAnnouncement;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/** Closing lines of archive talks, by run. */
class ClosingSongAnnouncementTest extends TestCase
{
    /** @return iterable<string, array{list<string>}> */
    public static function bare(): iterable
    {
        yield '1064' => [['As he is compassionate.', "Well, let's sing another song."]];
        yield '1327, whose last story is about singing' => [['I wonder whether that monk learned to sing about Jesus.', 'I hope he did.', "Let's sing again, shall we?"]];
        yield '1163, cut off' => [["Isn't it wonderful to be a new creature in Christ Jesus?", 'We can just stand and sing,']];
        yield '1293, with its title' => [["And it's important that we remember him.", "We're going to stand and sing now another carol.", "It's entitled Joy to the World.", 'One of my favourite carols.']];
        yield '1348, in three sentences' => [["you'll be able to see what books you can buy.", "Well, shall we sing again? We're going to sing a missionary hymn.", 'Facing a task, task unfinished.']];
        yield '1354, a title in the same sentence' => [['her rock and her redeemer.', "We're going to sing again a song entitled, O Lord, My Rock"]];
    }

    /** @param  list<string>  $lines */
    #[Test]
    #[DataProvider('bare')]
    public function a_talk_ends_before_a_bare_song_announcement(array $lines): void
    {
        [$cues, $end] = $this->cues($lines);
        $lastLine = array_find_key($lines, static fn (string $line): bool => preg_match('/\bsing (?:again|another|now)|sing,$/', $line) === 1) - 1;

        $this->assertSame(['end' => $cues[$lastLine]['end'], 'ties_to_sermon' => null, 'line' => $lines[$lastLine]], (new ClosingSongAnnouncement)->lineBefore($cues, 0.0, $end));
    }

    /** @return iterable<string, array{list<string>}> */
    public static function kept(): iterable
    {
        yield '1130, on the point' => [['He is our great shepherd.', "And we're going to sing about the Lord being our shepherd."]];
        yield '1229, it refers back to the talk' => [['We love to speak of him.', "And we're going to do that now as we stand and sing."]];
        yield '1351, the second half of a sentence the transcript splits' => [['Our great Redeemer.', "And we're going to do that.", 'As we sing our next song.']];
        yield '1290, the song is already announced' => [['Only God can save us.', 'And our next song reminds us of that.', "Let's stand to sing it through together."]];
        yield '1300, already announced two sentences before' => [["We're going to sing a children's song, really.", "God's people aren't super brave heroes.", "Let's stand and sing."]];
        yield '1330, a number of songs is not a hymn number' => [['We remember the day he came.', 'And we are going to sing a number of songs that speak of Jesus, the King.']];
        yield 'it opens inside a line' => [['That is why he came.', "He loves us. Let's sing again."]];
        yield 'the talk goes on for some time after it' => [['He loves us.', "Let's sing again.", 'But first, one more thing.', 'He never leaves us.', 'He never forgets us.', 'He is coming back.']];
        yield 'nothing is announced' => [['He loves us.', 'Amen.']];
        yield 'nothing comes before it' => [["Let's sing again."]];
    }

    /** @param  list<string>  $lines */
    #[Test]
    #[DataProvider('kept')]
    public function other_closing_words_stay(array $lines): void
    {
        [$cues, $end] = $this->cues($lines);

        $this->assertNull((new ClosingSongAnnouncement)->lineBefore($cues, 0.0, $end));
    }

    /**
     * A line every four seconds, up to the talk's end.
     *
     * @param  list<string>  $lines
     * @return array{list<array{start: float, end: float, text: string}>, float}
     */
    private function cues(array $lines): array
    {
        $cues = [];
        foreach ($lines as $index => $text) {
            $cues[] = ['start' => $index * 4.0, 'end' => $index * 4.0 + 3.8, 'text' => $text];
        }

        return [$cues, count($lines) * 4.0];
    }
}
