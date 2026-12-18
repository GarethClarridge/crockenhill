<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Media\Audio;

use App\Services\Media\Audio\WordTimedCues;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class WordTimedCuesTest extends TestCase
{
    #[Test]
    public function whisper_cpp_tokens_join_by_their_own_spaces_so_a_split_word_stays_whole(): void
    {
        $cues = WordTimedCues::cues([
            ['start' => 0.0, 'end' => 0.3, 'word' => ' Open'],
            ['start' => 0.3, 'end' => 0.5, 'word' => ' your'],
            ['start' => 0.5, 'end' => 0.7, 'word' => ' B'],
            ['start' => 0.7, 'end' => 1.0, 'word' => 'ibles'],
            ['start' => 1.0, 'end' => 1.0, 'word' => '.'],
        ]);

        $this->assertSame('Open your Bibles.', $cues[0]['text']);
    }

    #[Test]
    public function a_single_word_split_into_tokens_is_not_mistaken_for_whole_words(): void
    {
        $cues = WordTimedCues::cues([
            ['start' => 0.0, 'end' => 0.3, 'word' => ' B'],
            ['start' => 0.3, 'end' => 0.6, 'word' => 'ibles'],
        ]);

        $this->assertSame('Bibles', $cues[0]['text']);
    }

    #[Test]
    public function whisper_1_whole_words_with_no_spaces_are_joined_with_one(): void
    {
        $cues = WordTimedCues::cues([
            ['start' => 0.2, 'end' => 0.8, 'word' => 'Amen'],
            ['start' => 1.0, 'end' => 1.4, 'word' => 'Let'],
            ['start' => 1.4, 'end' => 1.9, 'word' => 'us'],
            ['start' => 1.9, 'end' => 2.4, 'word' => 'pray'],
        ]);

        $this->assertSame('Amen Let us pray', $cues[0]['text']);
    }
}
