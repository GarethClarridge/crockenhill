<?php

declare(strict_types=1);

namespace Tests\Unit\Services\ChurchService;

use App\Services\ChurchService\JoinSplit;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * J4 (audio-only plan §14.5b, C5): two parts that meet are split when the join holds more than 6 s with no
 * voice, on audio only. Run 241 is the case: whisper smeared a phrase over its 28 s of dead air.
 */
class JoinSplitTest extends TestCase
{
    /** @return array<string, mixed> */
    private function run241(): array
    {
        return json_decode((string) file_get_contents(dirname(__DIR__, 3).'/Fixtures/JoinChecks/run-241-2026-11-22.json'), true, flags: JSON_THROW_ON_ERROR)['join'];
    }

    #[Test]
    public function run_241s_join_is_split_on_audio(): void
    {
        $this->assertTrue(JoinSplit::splits($this->run241(), audioOnly: true));
    }

    #[Test]
    public function video_keeps_its_touching_parts_whole(): void
    {
        $this->assertFalse(JoinSplit::splits($this->run241(), audioOnly: false));
    }

    #[Test]
    public function a_gap_of_six_seconds_or_less_is_not_split(): void
    {
        $this->assertFalse(JoinSplit::splits([...$this->run241(), 'dead_both' => 6.0], audioOnly: true));
        $this->assertTrue(JoinSplit::splits([...$this->run241(), 'dead_both' => 6.01], audioOnly: true));
    }

    #[Test]
    public function missing_evidence_never_reads_as_dead_air(): void
    {
        $this->assertFalse(JoinSplit::splits(['end' => 1.0, 'start' => 1.0, 'touching' => true, 'evidence' => 'missing', 'missing' => ['decode 1-2']], audioOnly: true));
        $this->assertFalse(JoinSplit::splits(null, audioOnly: true));
    }

    #[Test]
    public function a_join_with_a_word_cut_into_is_left_whole(): void
    {
        foreach (['end_cuts_in', 'start_cuts_in', 'word_over_end'] as $flag) {
            $this->assertFalse(JoinSplit::splits([...$this->run241(), $flag => true], audioOnly: true), $flag);
        }
    }

    #[Test]
    public function an_edited_join_is_not_a_touching_split(): void
    {
        $this->assertFalse(JoinSplit::splits([...$this->run241(), 'touching' => false], audioOnly: true));
    }

    #[Test]
    public function the_recorded_join_is_found_by_its_cut(): void
    {
        $recorded = ['joins' => [['end' => 10.0, 'start' => 12.0, 'touching' => false], $this->run241()]];

        $this->assertSame($this->run241(), JoinSplit::recordedAt($recorded, 3012.9218367347));
        $this->assertNull(JoinSplit::recordedAt($recorded, 99.0));
        $this->assertNull(JoinSplit::recordedAt(null, 3012.92));
    }
}
