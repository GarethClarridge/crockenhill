<?php

declare(strict_types=1);

namespace Tests\Unit\Services\ChurchService\OutputEdges;

use App\Enums\ServiceSectionType;
use App\Models\MediaProcessingLog;
use App\Models\ServiceSection;
use App\Models\Song;
use App\Services\ChurchService\OutputEdges\OutputEdgeEvidence;
use App\Services\ChurchService\OutputEdges\SpokenEnds\ClosingSongAnnouncement;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/** Closing lines of archive talks, by run. */
class ClosingSongAnnouncementTest extends TestCase
{
    /** @return iterable<string, array{0: list<string>, 1: list<string>, 2?: string, 3?: string|null, 4?: string}> The talk, the announcement, then the next song's titles and lyrics */
    public static function bare(): iterable
    {
        yield '1064' => [['As he is compassionate.'], ["Well, let's sing another song."]];
        yield '1327, whose last story is about singing' => [['I wonder whether that monk learned to sing about Jesus.', 'I hope he did.'], ["Let's sing again, shall we?"]];
        yield '1163, cut off' => [["Isn't it wonderful to be a new creature in Christ Jesus?"], ['We can just stand and sing,']];
        yield '1293, with its title' => [["And it's important that we remember him."], ["We're going to stand and sing now another carol.", "It's entitled Joy to the World.", 'One of my favourite carols.'], 'Joy To The World #363'];
        yield '1285, a title nobody introduced' => [["and trust him for all that's to come."], ["Let's stand and sing.", 'How good is the God we adore,'], 'How Good Is The God We Adore #788'];
        yield '1285 as first transcribed, with a line begun and an Amen' => [["and trust him for all that's to come."], ["Let's stand and sing.", 'for Christ.', 'Amen.'], 'How Good Is The God We Adore #788', null, "How good is the God we adore\nFor Christ is the First and the Last"];
        yield '1341, a title misheard by one word' => [['But even more wonderful, God held on to Johnny.'], ["We're going to sing a song, a hymn entitled,", 'He will hold you to us.'], 'When I Fear My Faith Will Fail', 'He Will Hold Me Fast'];
        yield '1358, a title split between two lines' => [['This is what the Bible teaches us.'], ["And we're going to sing again now a song entitled, You", 'Alone Can Rescue.'], 'Who O Lord Could Save Themselves', 'You Alone Can Rescue'];
        yield '967, its lines read out' => [['but throughout the world.'], ["Let's stand and sing together a song entitled", 'Great is the Morning that Wakes Us from Our Sleep,', 'a light that never fades.', 'We rise to greet you.', "Let's stand and sing."],
            'Great Is The Morning', null, "Great is the morning\nThat wakes us from our sleep,\nA light that never fades:\n\nWe rise to greet You"];
        yield '1348, in three sentences' => [["you'll be able to see what books you can buy."], ["Well, shall we sing again? We're going to sing a missionary hymn.", 'Facing a task, task unfinished.'], 'Facing A Task Unfinished #618'];
        yield '1354, a title in the same sentence' => [['her rock and her redeemer.'], ["We're going to sing again a song entitled, O Lord, My Rock"], 'O Lord, my Rock and my Redeemer'];
        yield 'a hymn number' => [['He loves us.'], ["Let's sing hymn number 345."]];
    }

    /**
     * @param  list<string>  $talk
     * @param  list<string>  $announcement
     */
    #[Test]
    #[DataProvider('bare')]
    public function a_talk_ends_before_a_bare_song_announcement(array $talk, array $announcement, ?string $title = null, ?string $alternate = null, ?string $lyrics = null): void
    {
        [$cues, $end] = $this->cues([...$talk, ...$announcement]);

        $this->assertSame(['end' => $cues[count($talk) - 1]['end'], 'ties_to_sermon' => null, 'line' => array_last($talk)],
            (new ClosingSongAnnouncement)->lineBefore($this->evidence($cues, $end, $title, $alternate, $lyrics), 0.0, $end));
    }

    /** @return iterable<string, array{0: list<string>, 1?: string}> The lines, then the next song's title */
    public static function kept(): iterable
    {
        yield '1130, on the point' => [['He is our great shepherd.', "And we're going to sing about the Lord being our shepherd."]];
        yield '1229, it refers back to the talk' => [['We love to speak of him.', "And we're going to do that now as we stand and sing."]];
        yield '1351, the second half of a sentence the transcript splits' => [['Our great Redeemer.', "And we're going to do that.", 'As we sing our next song.']];
        yield '1290, the song is already announced' => [['Only God can save us.', 'And our next song reminds us of that.', "Let's stand to sing it through together."]];
        yield '1300, already announced two sentences before' => [["We're going to sing a children's song, really.", "God's people aren't super brave heroes.", "Let's stand and sing."]];
        yield '1330, a number of songs is not a hymn number' => [['We remember the day he came.', 'And we are going to sing a number of songs that speak of Jesus, the King.']];
        yield 'it opens inside a line' => [['That is why he came.', "He loves us. Let's sing again."]];
        yield '1259, the song is introduced after it' => [['May God give us grace to do exactly that.', "We're going to stand and sing again.", "And this is a song that I don't think we've sung before.", 'We will all know the tune.', 'It reminds us that Jesus came down from glory.', "That's incredible.", "Let's stand and sing this one through together."]];
        yield 'a closing thought after it' => [['God loves you.', 'Let us sing again.', 'But remember, Jesus is always with you.']];
        yield 'a closing thought in the same sentence as a title' => [['God loves you.', "We're going to sing a song entitled Amazing Grace and remember that Jesus never lets you go."], 'Amazing Grace'];
        yield 'a closing thought in the same sentence as a number' => [['God loves you.', "Let's sing number 345 and remember that Jesus never lets you go."]];
        yield 'a closing thought close to a title' => [['God loves you.', 'Let us sing again.', 'Jesus loves you.'], 'Jesus Loves Me'];
        yield 'a title that is not the next song' => [['God loves you.', "Let's sing a song entitled Joy to the World."], 'Amazing Grace'];
        yield 'the talk goes on for some time after it' => [['He loves us.', "Let's sing again.", 'But first, one more thing.', 'He never leaves us.', 'He never forgets us.', 'He is coming back.']];
        yield 'nothing is announced' => [['He loves us.', 'Amen.']];
        yield 'nothing comes before it' => [["Let's sing again."]];
    }

    /** @param  list<string>  $lines */
    #[Test]
    #[DataProvider('kept')]
    public function other_closing_words_stay(array $lines, ?string $title = null): void
    {
        [$cues, $end] = $this->cues($lines);

        $this->assertNull((new ClosingSongAnnouncement)->lineBefore($this->evidence($cues, $end, $title), 0.0, $end));
    }

    /** @param  list<array{start: float, end: float, text: string}>  $cues */
    private function evidence(array $cues, float $end, ?string $title, ?string $alternate = null, ?string $lyrics = null): OutputEdgeEvidence
    {
        $song = (new ServiceSection)->forceFill(['id' => 2, 'section_type' => ServiceSectionType::Song, 'start_time' => $end, 'end_time' => $end + 200.0,
            'metadata' => $title === null ? [] : ['transcript_song_match' => ['song_id' => 7]]])->setRelation('churchServiceItem', null);
        $evidence = new OutputEdgeEvidence(new MediaProcessingLog, sections: [$song],
            songs: $title === null ? [] : [(new Song)->forceFill(['id' => 7, 'title' => $title, 'alternate_title' => $alternate, 'lyrics_plain' => $lyrics])]);
        $evidence->once('cues', static fn (): array => $cues);

        return $evidence;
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
