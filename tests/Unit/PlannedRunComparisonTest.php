<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Tests\Support\PlannedRunComparison;

class PlannedRunComparisonTest extends TestCase
{
    #[Test]
    public function two_captures_of_the_same_plans_are_unchanged(): void
    {
        $report = PlannedRunComparison::of($this->capture([$this->recording()]), $this->capture([$this->recording()]));

        $this->assertTrue($report['unchanged']);
        $this->assertSame([1, 1], [$report['runs'], $report['outputs']]);
        $this->assertSame(['song' => ['ready' => 1]], $report['outcomes']['after']);
    }

    #[Test]
    public function a_moved_end_says_what_it_added_what_it_reaches_into_and_what_was_heard_there_before(): void
    {
        $ruling = ['id' => 'a', 'run' => 1, 'output' => 'section', 'section_id' => 5, 'edge' => 'end', 'expect' => 'keep', 'heard' => 200.0];
        $rulings = [$ruling, ['id' => 'old', 'superseded' => true] + $ruling, ['id' => 'model', 'answer_source' => 'claude-review'] + $ruling, ['section_id' => 6] + $ruling];
        $after = $this->recording($this->song([[100.0, 204.0]]));

        [$change] = PlannedRunComparison::of($this->capture([$this->recording()]), $this->capture([$after]), $rulings)['changes'];

        $this->assertSame(['cut', 'planned_cut'], $change['kinds']);
        $this->assertTrue($change['listen']);
        $this->assertSame([], $change['removed']);
        $this->assertEquals([['start_time' => 200.0, 'end_time' => 204.0]], $change['added']);
        $this->assertSame([6], array_column($change['reaches_into'], 'id'));
        $this->assertSame([['operator', 'a'], ['claude-review', 'model']], array_map(static fn (array $lead): array => [$lead['by'], $lead['id']], $change['rulings']));
        $this->assertSame(['end' => 199.0], $change['operator_edges'][5]);
    }

    /** The plan alone would call this unchanged: the trims after it moved what a listener hears. */
    #[Test]
    public function a_cut_moved_only_by_the_trims_after_the_plan_is_a_change(): void
    {
        $trimmed = $this->song([[100.0, 200.0]]);
        $trimmed['final']['segments'] = [['start_time' => 101.0, 'end_time' => 200.0]];

        [$change] = PlannedRunComparison::of($this->capture([$this->recording()]), $this->capture([$this->recording($trimmed)]))['changes'];

        $this->assertSame(['cut'], $change['kinds']);
        $this->assertEquals([['start_time' => 100.0, 'end_time' => 101.0]], $change['removed']);
    }

    #[Test]
    public function an_mp3_split_the_video_does_not_take_is_its_own_change(): void
    {
        $split = $this->song([[100.0, 200.0]]);
        $split['final']['audio_segments'] = [['start_time' => 100.0, 'end_time' => 150.0], ['start_time' => 160.0, 'end_time' => 200.0]];

        [$change] = PlannedRunComparison::of($this->capture([$this->recording()]), $this->capture([$this->recording($split)]))['changes'];

        $this->assertSame(['mp3_cut'], $change['kinds']);
        $this->assertEquals([['start_time' => 150.0, 'end_time' => 160.0]], $change['removed']);
    }

    #[Test]
    public function changes_nobody_can_hear_are_named_and_not_sent_for_listening(): void
    {
        $audit = $this->song([[100.0, 200.0]]);
        $audit['plan']['cue_edge_widening'][0]['reason'] = 'another';
        $orphan = ['answer_keys' => ['new']] + $this->song([[100.0, 200.0]]);
        $judged = ['ending' => ['decision' => 'ambiguous_ending']] + $this->song([[100.0, 200.0]]);
        $held = ['outcome' => 'held', 'reason' => 'edge_unresolved'] + $this->song([[100.0, 200.0]]);

        foreach ([['record', $audit], ['ending', $judged], ['answer_identity', $orphan], ['outcome', $held]] as [$kind, $output]) {
            [$change] = PlannedRunComparison::of($this->capture([$this->recording()]), $this->capture([$this->recording($output)]))['changes'];

            $this->assertSame([$kind], $change['kinds']);
            $this->assertFalse($change['listen'], $kind);
        }
    }

    #[Test]
    public function a_cut_that_can_no_longer_be_planned_is_lost_coverage_and_not_a_cut_to_hear(): void
    {
        $missing = ['type' => 'song', 'cut_from' => [5], 'waiting' => false, 'outcome' => 'missing_evidence', 'reason' => 'window 1–2', 'unread' => []];

        $report = PlannedRunComparison::of($this->capture([$this->recording()]), $this->capture([$this->recording($missing)]));

        $this->assertTrue($report['changes'][0]['coverage_lost']);
        $this->assertFalse($report['changes'][0]['listen']);
        $this->assertSame(['missing_evidence' => 1], $report['outcomes']['after']['song']);
    }

    #[Test]
    public function what_could_not_be_compared_is_never_unchanged(): void
    {
        $rows = ['rows_sha256' => 'other'] + $this->recording();
        $file = ['reads' => ['a' => 'other', 'b' => '2']] + $this->recording();
        $failed = ['run' => 1, 'error' => 'RuntimeException: gone'];

        $this->assertSame([1 => ['rows_sha256']], $this->against($rows)['inputs_changed']);
        $this->assertSame([1 => ['files']], $this->against($file)['inputs_changed']);
        $this->assertSame([1], $this->against($failed)['not_captured']);

        $stopped = $this->capture([$this->recording()]);
        $stopped['runs'] = [];
        $this->assertSame([1], PlannedRunComparison::of($this->capture([$this->recording()]), $stopped)['not_captured']);

        foreach ([$rows, $file, $failed] as $run) {
            $this->assertFalse($this->against($run)['complete']);
            $this->assertFalse($this->against($run)['unchanged']);
        }
    }

    #[Test]
    public function code_that_reads_or_asks_for_something_new_is_compared_and_said(): void
    {
        $asking = ['reads' => ['a' => '1', 'b' => '2', 'c' => '3'], 'would_gather' => [['stage' => 'words', 'key' => 'k']]] + $this->recording();

        $report = $this->against($asking);

        $this->assertTrue($report['complete']);
        $this->assertFalse($report['unchanged']);
        $this->assertSame([['run' => 1, 'no_longer' => [], 'newly' => [['stage' => 'words', 'key' => 'k']]]], $report['gathering']);
    }

    #[Test]
    public function a_recording_that_joined_or_left_the_archive_is_listed_and_leaves_the_comparison_incomplete(): void
    {
        $report = PlannedRunComparison::of($this->capture([$this->recording(), ['run' => 2] + $this->recording()]), $this->capture([$this->recording(), ['run' => 3] + $this->recording()]));

        $this->assertSame([[2], [3]], [$report['left'], $report['joined']]);
        $this->assertFalse($report['complete']);

        // Every recording gone is nothing compared, not nothing changed.
        $this->assertFalse(PlannedRunComparison::of($this->capture([$this->recording()]), $this->capture([]))['complete']);
        $this->assertSame(1, $report['runs']);
        $this->assertFalse($report['unchanged']);
    }

    #[Test]
    public function an_empty_result_keeps_its_reason_and_a_plan_made_without_evidence_is_counted(): void
    {
        $empty = ['type' => 'sermon', 'cut_from' => [], 'waiting' => false, 'outcome' => 'empty', 'reason' => 'no_sermon_section'];
        $unread = ['unread' => [['stage' => 'words', 'key' => 'k']]] + $this->song([[100.0, 200.0]]);
        $run = $this->recording($unread);
        $run['outputs']['sermon'] = $empty;

        $this->assertSame([
            'song' => ['ready' => 1, 'planned without evidence a rule looked for' => 1],
            'sermon' => ['empty: no_sermon_section' => 1],
        ], PlannedRunComparison::reasons([1 => json_encode($run, JSON_THROW_ON_ERROR)]));
    }

    #[Test]
    public function uncovered_takes_every_hole_out_of_every_span(): void
    {
        $spans = [['start_time' => 0.0, 'end_time' => 10.0], ['start_time' => 20.0, 'end_time' => 30.0]];
        $holes = [['start_time' => 2.0, 'end_time' => 3.0], ['start_time' => 9.0, 'end_time' => 21.0]];

        $this->assertEquals([[0.0, 2.0], [3.0, 9.0], [21.0, 30.0]], array_map(array_values(...), PlannedRunComparison::uncovered($spans, $holes)));
        $this->assertSame([], PlannedRunComparison::uncovered($spans, [['start_time' => 0.0, 'end_time' => 30.0]]));
        $this->assertEquals($spans, PlannedRunComparison::uncovered($spans, []));
    }

    /**
     * @param  array<string, mixed>  $run
     * @return array<string, mixed>
     */
    private function against(array $run): array
    {
        return PlannedRunComparison::of($this->capture([$this->recording()]), $this->capture([$run]));
    }

    /**
     * @param  list<array<string, mixed>>  $runs
     * @return array{header: array<string, mixed>, runs: array<int, string>}
     */
    private function capture(array $runs): array
    {
        return ['header' => ['revision' => 'r', 'settings_sha256' => 's', 'members' => array_column($runs, 'run')],
            'runs' => array_combine(array_column($runs, 'run'), array_map(static fn (array $run): string => json_encode($run, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION), $runs))];
    }

    /**
     * @param  array<string, mixed>|null  $song
     * @return array<string, mixed>
     */
    private function recording(?array $song = null): array
    {
        return ['run' => 1, 'service' => ['2025-01-05', 'morning'], 'source_sha256' => 'x', 'rows_sha256' => 'y', 'reads' => ['a' => '1', 'b' => '2'],
            'sections' => [['id' => 5, 'type' => 'song', 'start_time' => 100.0, 'end_time' => 200.0], ['id' => 6, 'type' => 'prayer', 'start_time' => 201.0, 'end_time' => 260.0]],
            'operator_edges' => ['5' => ['end' => 199.0]], 'would_gather' => [], 'outputs' => ['section:5' => $song ?? $this->song([[100.0, 200.0]])]];
    }

    /**
     * @param  list<array{float, float}>  $spans
     * @return array<string, mixed>
     */
    private function song(array $spans): array
    {
        $segments = array_map(static fn (array $span): array => ['start_time' => $span[0], 'end_time' => $span[1]], $spans);

        return ['type' => 'song', 'cut_from' => [5], 'waiting' => false, 'outcome' => 'ready', 'reason' => null, 'unread' => [], 'answer_keys' => [],
            'plan' => ['segments' => $segments, 'audio_fade_out' => null, 'cue_edge_widening' => [['span_index' => 0, 'edge' => 'end', 'reason' => 'word_pause']]],
            'final' => ['segments' => $segments, 'audio_segments' => null]];
    }
}
