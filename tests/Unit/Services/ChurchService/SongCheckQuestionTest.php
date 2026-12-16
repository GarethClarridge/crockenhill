<?php

declare(strict_types=1);

namespace Tests\Unit\Services\ChurchService;

use App\Services\ChurchService\Structure\SongCheckQuestion;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Operator, 17 December, on 692: the page showed "Approve for publication" without the question
 * it answers. A held song is asked one question whose Yes publishes it and whose No adjusts it.
 */
class SongCheckQuestionTest extends TestCase
{
    #[Test]
    public function a_quiet_introduction_is_asked_so_that_silence_is_the_publishing_answer(): void
    {
        $this->assertSame([
            'question' => 'Is any music left out before the singing starts?',
            'checks' => [],
            'yes' => 'No, it’s silence: publish it',
            'no' => ['label' => 'Yes, set the start earlier', 'action' => 'timing'],
        ], SongCheckQuestion::for(['song_possible_quiet_introduction']));
    }

    #[Test]
    public function each_doubt_about_an_edge_asks_about_that_edge(): void
    {
        $this->assertSame('Does the clip start with this song’s introduction, and nothing else?', SongCheckQuestion::for(['song_musical_introduction_moved'])['question']);
        $this->assertSame('Does the clip start at the song’s first sung line?', SongCheckQuestion::for(['song_opening_missing'])['question']);
        foreach (['song_boundary_trailing_content', 'song_cut_while_singing', 'song_closing_missing'] as $kind) {
            $question = SongCheckQuestion::for([$kind]);
            $this->assertSame('Does the clip end when the song ends?', $question['question']);
            $this->assertSame(['label' => 'No, set the end', 'action' => 'timing'], $question['no']);
            $this->assertSame('Yes, publish it', $question['yes']);
        }
    }

    #[Test]
    public function a_doubt_that_moving_an_edge_cannot_fix_answers_no_by_not_publishing(): void
    {
        $this->assertSame(['label' => 'No, don’t publish it', 'action' => 'reject'], SongCheckQuestion::for(['song_section_without_song'])['no']);
        $this->assertSame('Does the clip sound all right?', SongCheckQuestion::for(['song_loudness_missed'])['question']);
        $this->assertSame('Does the clip sound all right?', SongCheckQuestion::for(['song_sound_untreated'])['question']);
    }

    #[Test]
    public function several_doubts_are_one_question_listing_each_check(): void
    {
        $question = SongCheckQuestion::for(['song_boundary_trailing_content', 'song_musical_introduction_moved', 'song_boundary_trailing_content']);

        $this->assertSame('Is the clip right?', $question['question']);
        $this->assertSame(['It starts with this song’s introduction, and nothing else.', 'It ends when the song ends.'], $question['checks']);
        $this->assertSame('Yes, publish it', $question['yes']);
        $this->assertSame(['label' => 'No, adjust it', 'action' => 'timing'], $question['no']);
    }

    #[Test]
    public function several_doubts_none_of_which_timing_fixes_answer_no_by_not_publishing(): void
    {
        $question = SongCheckQuestion::for(['song_loudness_missed', 'song_section_without_song']);

        $this->assertSame(['It is a song.', 'It sounds all right.'], $question['checks']);
        $this->assertSame(['label' => 'No, don’t publish it', 'action' => 'reject'], $question['no']);
    }

    #[Test]
    public function an_unknown_or_missing_doubt_asks_nothing_and_offers_publishing(): void
    {
        $this->assertNull(SongCheckQuestion::for([]));
        $this->assertNull(SongCheckQuestion::for(['a_reason_added_later']));
        $this->assertSame('Is the clip right?', SongCheckQuestion::for(['a_reason_added_later', 'short_song_clip', 'song_lyrics_outside_section'])['question']);
    }
}
