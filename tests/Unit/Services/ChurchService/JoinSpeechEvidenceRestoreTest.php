<?php

declare(strict_types=1);

namespace Tests\Unit\Services\ChurchService;

use App\Services\ChurchService\JoinSpeechEvidence;
use App\Services\ChurchService\OutputEdges\EdgeReason;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The join check records the join the plan OFFERED, not the one J4 then made. If it recorded the split join
 * (2999.30 → 3025.26), the next plan would find no touching join at 3012.92 to split, come out whole, and record
 * the touching join again: a re-cut would flip between the two (found re-cutting canary run 241, 11-22).
 */
class JoinSpeechEvidenceRestoreTest extends TestCase
{
    /** @return list<array<string, mixed>> */
    private function splitAudit(float $cut = 3012.9218367347, float $end = 2999.302, float $start = 3025.262): array
    {
        return [
            ['span_index' => 0, 'edge' => 'end', 'original_time' => $cut, 'time' => $end, 'reason' => EdgeReason::SplitJoinEdge->value],
            ['span_index' => 1, 'edge' => 'start', 'original_time' => $cut, 'time' => $start, 'reason' => EdgeReason::SplitJoinEdge->value],
        ];
    }

    #[Test]
    public function a_split_join_is_recorded_as_the_touching_join_the_plan_started_from(): void
    {
        $segments = [['start_time' => 2894.54, 'end_time' => 2999.302], ['start_time' => 3025.262, 'end_time' => 3675.43]];

        $restored = JoinSpeechEvidence::withSplitsRestored($segments, $this->splitAudit());

        self::assertSame([['start_time' => 2894.54, 'end_time' => 3012.9218367347], ['start_time' => 3012.9218367347, 'end_time' => 3675.43]], $restored);
        self::assertSame([['end' => 3012.9218367347, 'start' => 3012.9218367347, 'touching' => true]], JoinSpeechEvidence::joins($restored));
    }

    #[Test]
    public function a_plan_with_no_split_is_left_as_it_is(): void
    {
        $segments = [['start_time' => 10.0, 'end_time' => 50.0], ['start_time' => 50.0, 'end_time' => 90.0]];

        self::assertSame($segments, JoinSpeechEvidence::withSplitsRestored($segments, []));
        self::assertSame($segments, JoinSpeechEvidence::withSplitsRestored($segments, [['edge' => 'end', 'reason' => 'word_pause', 'time' => 50.0]]));
    }

    #[Test]
    public function a_join_whose_edges_were_not_both_split_is_left_as_it_is(): void
    {
        $segments = [['start_time' => 0.0, 'end_time' => 20.0], ['start_time' => 30.0, 'end_time' => 60.0]];

        self::assertSame($segments, JoinSpeechEvidence::withSplitsRestored($segments, [$this->splitAudit(25.0, 20.0, 30.0)[0]]));
    }

    #[Test]
    public function a_repeat_measures_the_original_detached_start_unless_another_rule_moved_it(): void
    {
        $original = [['start_time' => 5.0, 'end_time' => 20.0], ['start_time' => 45.0, 'end_time' => 90.0]];
        $audit = [['edge' => 'start', 'reason' => 'denoised_opening', 'original_time' => 45.0, 'time' => 56.0, 'span_index' => 1]];
        $placed = $original;
        $placed[1]['start_time'] = 56.0;
        self::assertSame($original, JoinSpeechEvidence::withSplitsRestored($placed, $audit));
        $placed[1]['start_time'] = 51.0;
        self::assertSame($placed, JoinSpeechEvidence::withSplitsRestored($placed, $audit));
    }
}
