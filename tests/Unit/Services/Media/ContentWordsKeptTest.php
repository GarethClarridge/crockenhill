<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Media;

use App\Services\Media\Audio\ContentWordsKept;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class ContentWordsKeptTest extends TestCase
{
    #[Test]
    public function a_garbled_treatment_keeps_few_of_the_words_even_when_it_keeps_their_number(): void
    {
        // Round 4, 1066 notched model, window 1 (whisper-1): as many words, mostly the wrong ones.
        $untreated = 'about his royal decree. Did you not publish a decree that during the next 30 days';
        $treated = 'spoke to him about the people of Nicosia. Did you not publish in your copy that during the next seven days';

        $score = ContentWordsKept::forWindow($untreated, $treated, 5);

        $this->assertNotNull($score);
        $this->assertLessThan(0.77, $score);
    }

    #[Test]
    public function the_same_words_score_one_and_words_the_treatment_adds_cost_nothing(): void
    {
        $untreated = 'can\'t see, and the problem of being paralyzed. rush in.';
        $treated = 'They can\'t see, and the problem of being paralysed by fear. They rush in.';

        $this->assertSame(1.0, ContentWordsKept::forWindow('Everyone has done something wrong today, friends', 'Everyone has done something wrong today, friends', 5));
        $this->assertEqualsWithDelta(0.8, ContentWordsKept::forWindow($untreated, $treated, 5), 0.001);
    }

    #[Test]
    public function words_out_of_order_count_once_in_order(): void
    {
        $this->assertEqualsWithDelta(4 / 6, ContentWordsKept::forWindow('lord shepherd green pastures still waters', 'still waters lord shepherd green pastures', 5), 0.001);
    }

    #[Test]
    public function a_window_with_too_few_content_words_says_nothing_and_the_mean_skips_it(): void
    {
        $this->assertNull(ContentWordsKept::forWindow('and so it is that we', 'anything at all', 5));
        $this->assertSame(['lord', "shepherd's", 'staff'], ContentWordsKept::contentWords('The Lord, the shepherd’s staff'));
        $this->assertEqualsWithDelta(0.75, ContentWordsKept::mean([1.0, null, 0.5]), 0.001);
        $this->assertNull(ContentWordsKept::mean([null, null]));
    }
}
