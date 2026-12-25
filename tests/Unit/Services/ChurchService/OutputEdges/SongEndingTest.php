<?php

declare(strict_types=1);

namespace Tests\Unit\Services\ChurchService\OutputEdges;

use App\Services\ChurchService\OutputEdges\EdgeReason;
use App\Services\ChurchService\OutputEdges\SongEnds\SongEnding;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class SongEndingTest extends TestCase
{
    #[Test]
    public function a_song_whose_sound_died_away_is_still_cut_where_the_next_item_starts(): void
    {
        $ending = $this->ending(116.0, [['edge' => 'end', 'time' => 116.0, 'reason' => 'song_change_dip',
            'sound_died_away' => ['audible_until' => 115.5, 'replaced_time' => 120.0, 'replaced_fade_out' => null]]]);

        $this->assertSame(116.0, $ending->clipEnd);
        $this->assertTrue($ending->isCutAt(120.0, EdgeReason::SongChangeDip));
        $this->assertFalse($ending->isCutAt(116.0, EdgeReason::SongChangeDip));
        $this->assertFalse($ending->isCutAt(120.0, EdgeReason::SongEndFade));
    }

    #[Test]
    public function an_ending_is_told_by_its_end_and_not_its_start(): void
    {
        $ending = $this->ending(120.0, [['edge' => 'start', 'time' => 10.0, 'reason' => 'song_change_dip'], ['edge' => 'end', 'time' => 120.0, 'reason' => 'song_end_speech_over_music']]);

        $this->assertFalse($ending->isCutAt(10.0, EdgeReason::SongChangeDip));
        $this->assertTrue($ending->endsBy(125.0, EdgeReason::SongEndSpeechOverMusic));
        $this->assertFalse($ending->endsBy(115.0, EdgeReason::SongEndSpeechOverMusic));
        $this->assertFalse($ending->endsBy(125.0, EdgeReason::SongEndSilence));
    }

    #[Test]
    public function a_song_with_no_clip_ends_nowhere(): void
    {
        $ending = SongEnding::of(['segments' => [], 'cue_edge_widening' => [['edge' => 'end', 'time' => 120.0, 'reason' => 'song_change_dip']]]);

        $this->assertNull($ending->clipEnd);
        $this->assertFalse($ending->isCutAt(120.0, EdgeReason::SongChangeDip));
        $this->assertFalse($ending->endsBy(125.0, EdgeReason::SongChangeDip));
    }

    /** @param list<array<string, mixed>> $entries */
    private function ending(float $end, array $entries): SongEnding
    {
        return SongEnding::of(['segments' => [['start_time' => 10.0, 'end_time' => $end]], 'cue_edge_widening' => $entries]);
    }
}
