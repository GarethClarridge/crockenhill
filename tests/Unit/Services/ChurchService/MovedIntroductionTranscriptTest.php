<?php

declare(strict_types=1);

namespace Tests\Unit\Services\ChurchService;

use App\Services\ChurchService\SectionPublication\SongLyricsOutsideSection;
use App\Services\ChurchService\Structure\MovedIntroductionTranscript;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class MovedIntroductionTranscriptTest extends TestCase
{
    /** 796, 17 December: "Let's stand… Come People of the Risen King." then only music until the singing. */
    #[Test]
    public function an_invitation_to_sing_then_only_music_settles_the_move(): void
    {
        $this->assertNull($this->check()->reasonToAsk(255.0, 273.0, [
            ['start' => 250.3, 'end' => 253.5, 'text' => "Let's stand, shall we, and sing together, Come People of"],
            ['start' => 253.5, 'end' => 255.0, 'text' => 'the Risen King.'],
            ['start' => 255.0, 'end' => 255.0, 'text' => 'Come People of the Risen King'],
            ['start' => 260.0, 'end' => 261.0, 'text' => 'Amen.'],
            ['start' => 273.0, 'end' => 279.0, 'text' => 'Come people of the risen King'],
        ], []));
    }

    /** 1272, heard 10-24: "Bless you" inside the moved part; the start should have stayed. */
    #[Test]
    public function words_inside_the_moved_part_are_asked_about(): void
    {
        $this->assertSame('words fall between the new start and the singing', $this->check()->reasonToAsk(880.0, 885.5, [
            ['start' => 872.0, 'end' => 876.0, 'text' => "Let's stand and sing."],
            ['start' => 883.0, 'end' => 884.0, 'text' => 'Bless you.'],
        ], []));
    }

    /**
     * 1252 §3153, heard 10-24 as right: the song's own opening, transcribed before where the clip
     * first started, is not words said over the introduction. 683's lines, foreign to its song, are.
     */
    #[Test]
    public function the_songs_own_lines_inside_the_moved_part_do_not_unsettle_it(): void
    {
        $cues = [
            ['start' => 360.0, 'end' => 366.0, 'text' => "He is worthy of our praise. Let's stand and sing our opening song."],
            ['start' => 375.8, 'end' => 381.0, 'text' => 'O my soul, worship his holy name.'],
        ];
        $lyrics = SongLyricsOutsideSection::wordPairs('Bless the Lord O my soul O my soul worship his holy name sing like never before');

        $this->assertNull($this->check()->reasonToAsk(370.0, 389.4, $cues, [], $lyrics));
        $this->assertSame('words fall between the new start and the singing', $this->check()->reasonToAsk(370.0, 389.4, [
            ...$cues, ['start' => 384.0, 'end' => 387.0, 'text' => 'Lift up your heart, lift up your voice.'],
        ], [], $lyrics));
    }

    /** One shared pair is a stock phrase as often as the song (the lyrics detector's floor of two). */
    #[Test]
    public function one_shared_word_pair_is_not_enough_to_call_a_line_the_songs(): void
    {
        $this->assertSame('words fall between the new start and the singing', $this->check()->reasonToAsk(3225.0, 3240.0, [
            ['start' => 3210.0, 'end' => 3213.8, 'text' => "Let's stand."],
            ['start' => 3237.4, 'end' => 3239.0, 'text' => "We have heard the joyful sounds, Jesus' face."],
        ], [], SongLyricsOutsideSection::wordPairs('We have heard the joyful sound Jesus saves')));
    }

    /** 1329, heard 10-24: "…even over in the graveyard, we need..." ran on into the moved part. */
    #[Test]
    public function an_unfinished_sentence_before_the_new_start_is_asked_about(): void
    {
        $this->assertSame('the words before the new start break off mid-sentence', $this->check()->reasonToAsk(3965.0, 3971.2, [
            ['start' => 3952.6, 'end' => 3958.1, 'text' => "Words will be provided and we'll sing that lovely Easter hymn."],
            ['start' => 3959.2, 'end' => 3961.8, 'text' => 'But do bear in mind that even over in the graveyard, we'],
            ['start' => 3961.8, 'end' => 3962.5, 'text' => 'need...'],
        ], []));
    }

    /**
     * 1149 §2219, heard 10-24 as right: a title read out without a full stop has finished
     * ("Lord be my vision"); 1108's "worship him through this" has not.
     */
    #[Test]
    public function a_title_without_a_full_stop_is_finished_but_a_line_ending_on_a_connecting_word_is_not(): void
    {
        $this->assertNull($this->check()->reasonToAsk(3605.0, 3615.0, [
            ['start' => 3588.0, 'end' => 3592.0, 'text' => "Let's stand and sing."],
            ['start' => 3592.5, 'end' => 3594.8, 'text' => 'Lord be my vision'],
        ], []));
        $this->assertSame('the words before the new start break off mid-sentence', $this->check()->reasonToAsk(730.0, 741.2, [
            ['start' => 722.0, 'end' => 728.0, 'text' => "Let's stand and worship him through this"],
        ], []));
    }

    #[Test]
    public function a_start_without_an_invitation_to_sing_before_it_is_asked_about(): void
    {
        $this->assertSame('nothing before the new start invites singing', $this->check()->reasonToAsk(495.0, 507.4, [
            ['start' => 485.0, 'end' => 490.0, 'text' => 'And the Lord blessed them.'],
        ], []));
    }

    /** 1232, heard 10-24: the move took in the end of the song before it. */
    #[Test]
    public function a_start_straight_after_another_song_is_asked_about(): void
    {
        $this->assertSame('the new start follows another song', $this->check()->reasonToAsk(205.0, 214.8, [
            ['start' => 190.0, 'end' => 200.1, 'text' => 'Help me, God, to sing and worship you alone.'],
        ], [['start' => 60.0, 'end' => 201.0]]));
    }

    #[Test]
    public function a_start_with_no_words_before_it_is_asked_about(): void
    {
        $this->assertSame('no words come before the new start', $this->check()->reasonToAsk(3605.0, 3615.0, [], []));
    }

    #[Test]
    public function a_start_inside_a_spoken_line_moves_to_its_end(): void
    {
        $cues = [['start' => 1640.0, 'end' => 1645.5, 'text' => "So let's stand and sing."]];

        $this->assertSame(1645.5, $this->check()->outsideSpeech(1645.0, $cues));
        $this->assertSame(1650.0, $this->check()->outsideSpeech(1650.0, $cues));
    }

    private function check(): MovedIntroductionTranscript
    {
        return new MovedIntroductionTranscript;
    }
}
