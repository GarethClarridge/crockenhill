<?php

declare(strict_types=1);

namespace Tests\Unit\Services\ChurchService;

use App\Services\ChurchService\AudioSpanPair;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * J4b (audio-only plan §14.5b): a video run's MP3 may differ from its video only by the gap removed between two
 * parts that meet. Its outer edges and every edited join must be identical, because the MP3 once lost 12 historic
 * sermons' closing words when it was cut on its own.
 */
class AudioSpanPairTest extends TestCase
{
    /** @return list<array{start_time: float, end_time: float}> */
    private function video(): array
    {
        return [
            ['start_time' => 2895.4, 'end_time' => 3012.92],
            ['start_time' => 3012.92, 'end_time' => 3600.0],
            ['start_time' => 3700.0, 'end_time' => 3800.0],
        ];
    }

    #[Test]
    public function a_gap_removed_between_two_parts_that_meet_is_allowed(): void
    {
        $audio = [
            ['start_time' => 2895.4, 'end_time' => 2999.3],
            ['start_time' => 3025.26, 'end_time' => 3600.0],
            ['start_time' => 3700.0, 'end_time' => 3800.0],
        ];

        $this->assertSame($audio, AudioSpanPair::guarded($this->video(), $audio));
        $this->assertTrue(AudioSpanPair::differs($this->video(), $audio));
    }

    #[Test]
    public function identical_lists_do_not_differ(): void
    {
        $this->assertFalse(AudioSpanPair::differs($this->video(), $this->video()));
        $this->assertSame($this->video(), AudioSpanPair::guarded($this->video(), $this->video()));
    }

    #[Test]
    public function an_outer_edge_that_differs_is_refused(): void
    {
        $audio = $this->video();
        $audio[0]['start_time'] = 2896.0;

        $this->expectException(InvalidArgumentException::class);
        AudioSpanPair::guarded($this->video(), $audio);
    }

    #[Test]
    public function the_last_end_differing_is_refused(): void
    {
        $audio = $this->video();
        $audio[2]['end_time'] = 3790.0;

        $this->expectException(InvalidArgumentException::class);
        AudioSpanPair::guarded($this->video(), $audio);
    }

    #[Test]
    public function an_edited_join_that_is_not_touching_must_be_identical(): void
    {
        $audio = $this->video();
        $audio[1]['end_time'] = 3590.0;

        $this->expectException(InvalidArgumentException::class);
        AudioSpanPair::guarded($this->video(), $audio);
    }

    #[Test]
    public function a_split_edge_may_not_reach_past_the_join_into_the_other_part(): void
    {
        $audio = $this->video();
        $audio[0]['end_time'] = 3013.5;

        $this->expectException(InvalidArgumentException::class);
        AudioSpanPair::guarded($this->video(), $audio);
    }

    #[Test]
    public function a_different_number_of_parts_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        AudioSpanPair::guarded($this->video(), array_slice($this->video(), 0, 2));
    }

    #[Test]
    public function a_part_the_split_leaves_empty_is_refused(): void
    {
        $audio = $this->video();
        $audio[0]['end_time'] = 2895.4;

        $this->expectException(InvalidArgumentException::class);
        AudioSpanPair::guarded($this->video(), $audio);
    }
}
