<?php

declare(strict_types=1);

namespace Tests\Unit\Services\ChurchService\OutputEdges;

use App\Services\ChurchService\OutputEdges\SoundLevels;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class SoundLevelsTest extends TestCase
{
    #[Test]
    public function the_nearest_level_answers_only_within_a_tenth_of_a_second(): void
    {
        $levels = $this->levels([[0.0, 1.0, -20.0]]);

        $this->assertSame(-20.0, $levels->levelAt(0.52));
        $this->assertNull($levels->levelAt(3.0));
        $this->assertTrue($levels->soundIsUp(0.5));
        $this->assertFalse($levels->soundIsUp(3.0));
    }

    #[Test]
    public function a_song_ends_at_the_first_whole_second_of_silence_and_keeps_a_short_tail(): void
    {
        $levels = $this->levels([[0.0, 2.0, -20.0], [2.0, 2.6, -70.0], [2.6, 3.0, -20.0], [3.0, 5.0, -70.0]]);

        $this->assertEqualsWithDelta(3.0 + SoundLevels::SONG_END_SILENCE_TAIL, $levels->silenceOnset(0.0, 5.0), 0.001);
        $this->assertNull($levels->silenceOnset(0.0, 2.5));
        $quiet = $levels->firstQuiet(0.0, 5.0);
        $this->assertNotNull($quiet);
        $this->assertEqualsWithDelta(2.0, $quiet['start'], 0.001);
    }

    #[Test]
    public function a_stretch_with_no_levels_is_not_called_quiet(): void
    {
        $levels = $this->levels([[0.0, 1.0, -70.0], [1.0, 2.0, -20.0]]);

        $this->assertTrue($levels->quietThroughout(0.0, 0.9));
        $this->assertFalse($levels->quietThroughout(0.0, 1.5));
        $this->assertFalse($levels->quietThroughout(10.0, 11.0));
        $this->assertTrue($levels->quietBetween(0.0, 1.0));
        $this->assertFalse($levels->quietBetween(1.0, 1.9));
    }

    #[Test]
    public function only_live_sound_that_lasts_counts_as_heard_beside_a_dead_feed(): void
    {
        $levels = $this->levels([[0.0, 1.0, -150.0], [1.0, 1.02, -20.0], [1.02, 2.0, -150.0], [2.0, 2.5, -20.0], [2.5, 3.0, -150.0]]);

        $runs = $levels->heardRuns($levels->samples);
        $this->assertCount(1, $runs);
        $this->assertEqualsWithDelta(2.0, $runs[0]['start'], 0.001);
        $this->assertEqualsWithDelta(1.0, $levels->deadSeconds($levels->samples, 0.0, 1.0), 0.03);
    }

    /** @param  list<array{0: float, 1: float, 2: float}>  $stretches  From, to and level; a sample every 0.02 s */
    private function levels(array $stretches): SoundLevels
    {
        $samples = [];
        foreach ($stretches as [$from, $to, $level]) {
            for ($i = (int) round($from * 50); $i < (int) round($to * 50); $i++) {
                $samples[] = ['time' => $i / 50, 'rms' => $level];
            }
        }

        return new SoundLevels($samples, -40.0);
    }
}
