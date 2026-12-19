<?php

declare(strict_types=1);

namespace Tests\Unit\Services\ChurchService;

use App\Data\ChurchServiceTranscript;
use App\Models\MediaProcessingLog;
use App\Services\ChurchService\OutputEdgeWordTimings;
use App\Services\ChurchService\SectionPublication\TalkSpeechChange;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

final class TalkSpeechChangeTest extends TestCase
{
    private MediaProcessingLog $run;

    private ChurchServiceTranscript $transcript;

    protected function setUp(): void
    {
        parent::setUp();
        $this->run = new MediaProcessingLog(['processing_id' => 'run']);
        $this->transcript = new ChurchServiceTranscript([['start' => 1.0, 'end' => 4.0, 'text' => 'Reading']], 1300.0, 'sidecar');
    }

    /** @return array{processing_id: string, segments: list<array{start_time: float, end_time: float}>} */
    private function cut(float ...$edges): array
    {
        $segments = [];
        foreach (array_chunk($edges, 2) as [$start, $end]) {
            $segments[] = ['start_time' => $start, 'end_time' => $end];
        }

        return ['processing_id' => 'run', 'segments' => $segments];
    }

    #[Test]
    public function only_the_changed_parts_of_a_joined_cut_are_checked_across_all_decodes(): void
    {
        $timings = $this->createMock(OutputEdgeWordTimings::class);
        $timings->expects($this->once())->method('bankedWindows')->with($this->run, false, true)->willReturn([
            ['start' => 0.0, 'end' => 30.0, 'words' => []],
            ['start' => 1.0, 'end' => 22.0, 'words' => [
                ['start' => 3.9, 'end' => 4.2, 'word' => ' Amen'],
                ['start' => 10.0, 'end' => 11.0, 'word' => 'kept'],
                ['start' => 19.8, 'end' => 20.2, 'word' => ' Pray'],
            ]],
        ]);
        $result = (new TalkSpeechChange($timings))->assess($this->run, $this->cut(1, 4, 10, 20), $this->cut(1, 3, 10, 21), $this->transcript);

        $this->assertSame('speech_changed', $result['reason']);
        $this->assertSame([
            ['direction' => 'lost', 'start' => 3.0, 'end' => 4.0, 'words' => ['Amen'], 'uncertain' => false],
            ['direction' => 'gained', 'start' => 20.0, 'end' => 21.0, 'words' => ['Pray'], 'uncertain' => false],
        ], $result['changes']);
    }

    #[Test]
    public function a_gap_in_coverage_blocks_even_a_small_move_but_touching_windows_cover_it(): void
    {
        foreach ([1068.6, 1068.601] as $next) {
            $timings = $this->createStub(OutputEdgeWordTimings::class);
            $timings->method('bankedWindows')->willReturn([
                ['start' => $next, 'end' => 1070.0, 'words' => [['start' => 1068.71, 'end' => 1069.0, 'word' => 'outside']]],
                ['start' => 1067.0, 'end' => 1068.6, 'words' => [['start' => 1068.0, 'end' => 1068.52, 'word' => 'inside']]],
            ]);
            $result = (new TalkSpeechChange($timings))->assess($this->run, $this->cut(592.117, 1068.71), $this->cut(592.117, 1068.52), $this->transcript);
            $this->assertSame($next === 1068.6 ? null : 'uncertain_speech', $result['reason']);
        }
    }

    #[Test]
    public function empty_decodes_cannot_override_a_cue_or_a_blind_spot_or_missing_transcript(): void
    {
        $timings = $this->createStub(OutputEdgeWordTimings::class);
        $timings->method('bankedWindows')->willReturn([['start' => 0.0, 'end' => 1300.0, 'words' => []]]);
        $assessment = new TalkSpeechChange($timings);
        $blind = new ChurchServiceTranscript($this->transcript->cues, 1300.0, 'sidecar', [['start' => 934.0, 'end' => 935.0, 'reason' => 'gap']]);
        $reading = new ChurchServiceTranscript([['start' => 940.0, 'end' => 942.0, 'text' => 'Reading']], 1300.0, 'sidecar');
        foreach ([$blind, $reading, null] as $transcript) {
            $result = $assessment->assess($this->run, $this->cut(685.715, 1220.59), $this->cut(685.715, 933.12), $transcript);
            $this->assertSame('uncertain_speech', $result['reason']);
        }
    }

    #[Test]
    public function unchanged_output_and_invalid_provenance_need_no_word_lookup(): void
    {
        $timings = $this->createMock(OutputEdgeWordTimings::class);
        $timings->expects($this->never())->method('bankedWindows');
        $assessment = new TalkSpeechChange($timings);
        $before = $this->cut(1, 6);
        $this->assertSame(['reason' => null, 'changes' => []], $assessment->assess($this->run, $before, $this->cut(1, 3, 3, 6), null));
        $this->assertSame('unverified_run', $assessment->assess($this->run, $before, ['processing_id' => 'other'] + $before, null)['reason']);
        foreach ([$this->cut(), $this->cut(4, 6, 1, 3), $this->cut(1, 4, 3, 6), $this->cut(1, NAN), $this->cut(3, 3)] as $bad) {
            $this->assertSame('invalid_segments', $assessment->assess($this->run, $bad, $before, null)['reason']);
        }
    }
}
