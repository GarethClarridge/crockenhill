<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Tests\Support\EdgeReplayReport;

final class EdgeReplayReportTest extends TestCase
{
    #[Test]
    public function resolver_refusals_are_missing_inputs_even_without_an_exception(): void
    {
        $refusal = ['segments' => [], 'metadata' => ['reason' => 'edge_word_timings_missing']];
        $output = ['segments' => [['start_time' => 1, 'end_time' => 2]]];
        $result = EdgeReplayReport::compare(['sermon' => $refusal], ['sermon' => $output]);
        self::assertSame([], $result['listen']);
        self::assertSame('edge_word_timings_missing', $result['missing']['sermon']['baseline']);
    }

    #[Test]
    public function reordered_metadata_does_not_queue_an_unchanged_cut(): void
    {
        $plan = ['segments' => [['start_time' => 1, 'end_time' => 2]], 'fade' => 1];
        $result = EdgeReplayReport::compare(['song' => $plan], ['song' => array_reverse($plan, true)]);
        self::assertSame([], $result['changes']);
        self::assertSame([], $result['listen']);
    }

    #[Test]
    public function it_keeps_missing_evidence_separate_from_changes_to_audible_outputs(): void
    {
        $plan = ['segments' => [['start_time' => 1, 'end_time' => 2], ['start_time' => 4, 'end_time' => 6]], 'fade' => 1];
        $before = ['sermon' => $plan, 'song' => $plan, 'same' => $plan, 'lost' => $plan, 'gap' => ['refused' => 'no words']];
        $after = $before;
        $after['sermon']['segments'][1]['start_time'] = 3;
        $after['song']['fade'] = 2;
        unset($after['lost']);

        $result = EdgeReplayReport::compare($before, $after);
        self::assertSame(['sermon', 'song'], $result['listen']);
        self::assertSame(['lost', 'gap'], array_keys($result['missing']));
        self::assertSame(['sermon.segments.1.start_time: 4 became 3'], $result['changes']['sermon']);
        self::assertSame([], EdgeReplayReport::compare($before, $before)['changes']);
    }
}
