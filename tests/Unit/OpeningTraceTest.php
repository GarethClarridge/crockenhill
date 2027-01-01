<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\ChurchService\OutputEdges\EdgeDecision;
use App\Services\ChurchService\OutputEdges\EdgeReason;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Tests\Support\OpeningTrace;

class OpeningTraceTest extends TestCase
{
    #[Test]
    public function an_ordinary_start_is_the_last_rules(): void
    {
        $trace = OpeningTrace::of($this->captured(101.0, [$this->entry(98.0, EdgeReason::WordPause), $this->entry(101.0, EdgeReason::SpokenStartSentence)]));

        $this->assertSame(['start' => 101.0, 'placed_by' => 'spoken_start_sentence', 'protections' => [],
            'moves' => [['reason' => 'word_pause', 'to' => 98.0], ['reason' => 'spoken_start_sentence', 'to' => 101.0]]], $trace);
        $this->assertSame(OpeningTrace::DETECTED, OpeningTrace::of($this->captured(100.0, []))['placed_by']);
        $this->assertNull(OpeningTrace::of(['type' => 'sermon', 'plan' => null]));
    }

    /** 1049 §500327: the last start entry says 821.907, and the first, which dead feed amended, says "word_pause". */
    #[Test]
    public function a_start_taken_out_of_a_dead_feed_says_so(): void
    {
        $audit = EdgeDecision::amend([$this->entry(819.4, EdgeReason::WordPause), $this->entry(820.69, EdgeReason::SpokenStartOffWindowStart), $this->entry(821.907, EdgeReason::SpokenStartAfterLastNote)],
            0, 'start', 100.0, 834.919, EdgeReason::DeadFeed, ['dead_feed' => ['placed_time' => 821.907, 'time' => 834.919]], keepsReason: true);

        $trace = OpeningTrace::of($this->captured(834.919, $audit));

        $this->assertSame('dead_feed', $trace['placed_by']);
        $this->assertSame([['word_pause', null], ['spoken_start_off_window_start', 820.69], ['spoken_start_after_last_note', 821.907], ['dead_feed', 834.919]],
            array_map(static fn (array $move): array => array_values($move), $trace['moves']));
    }

    #[Test]
    public function a_rule_after_the_dead_feed_still_stands_last(): void
    {
        $audit = EdgeDecision::amend([$this->entry(98.0, EdgeReason::WordPause)], 0, 'start', 100.0, 110.0, EdgeReason::DeadFeed,
            ['dead_feed' => ['placed_time' => 98.0, 'time' => 110.0]], keepsReason: true);

        $trace = OpeningTrace::of($this->captured(115.0, [...$audit, $this->entry(115.0, EdgeReason::TalkLeadingQuiet)]));

        $this->assertSame('talk_leading_quiet', $trace['placed_by']);
        $this->assertSame([98.0, 110.0, 115.0], array_column($trace['moves'], 'to'));
    }

    #[Test]
    public function an_operators_start_and_untranscribed_speech_are_named_as_protections(): void
    {
        $trace = OpeningTrace::of($this->captured(97.0, EdgeDecision::amend([$this->entry(98.0, EdgeReason::WordPause)], 0, 'start', 100.0, 97.0, EdgeReason::OperatorSetEdge, ['planned_reason' => 'word_pause', 'planned_time' => 98.0]),
            ['unresolved_intervals' => [['interval' => [97.0, 99.5], 'section_id' => 1]]]));

        $this->assertSame('operator_set_edge', $trace['placed_by']);
        $this->assertSame([['reason' => 'word_pause', 'to' => 98.0], ['reason' => 'operator_set_edge', 'to' => 97.0]], $trace['moves']);
        $this->assertSame(['the operator placed it at 97.00', 'speech nobody could transcribe, 97.00 to 99.50'], $trace['protections']);
    }

    /** 1308's sermon: the operator's start is written over the first entry, though two more rules moved it before them. */
    #[Test]
    public function an_operators_start_comes_after_the_rules_it_overruled(): void
    {
        $trace = OpeningTrace::of($this->captured(1557.7, EdgeDecision::amend(
            [$this->entry(1524.4, EdgeReason::NoWordsWholeCue), $this->entry(1516.9, EdgeReason::SpokenStartSentence), $this->entry(1557.66, EdgeReason::IntactReading)],
            0, 'start', 100.0, 1557.7, EdgeReason::OperatorSetEdge, ['planned_reason' => 'no_words_whole_cue', 'planned_time' => 1557.66])));

        $this->assertSame([['no_words_whole_cue', null], ['spoken_start_sentence', 1516.9], ['intact_reading', 1557.66], ['operator_set_edge', 1557.7]],
            array_map(static fn (array $move): array => array_values($move), $trace['moves']));
    }

    #[Test]
    public function a_sermons_trim_comes_after_its_plan(): void
    {
        $trace = OpeningTrace::of(['type' => 'sermon', 'plan' => ['segments' => [['start_time' => 100.0, 'end_time' => 900.0]], 'metadata' => ['cue_edge_widening' => [$this->entry(100.0, EdgeReason::WordPause)]]],
            'final' => ['segments' => [['start_time' => 108.0, 'end_time' => 900.0]]]]);

        $this->assertSame([108.0, OpeningTrace::SERMON_TRIM], [$trace['start'], $trace['placed_by']]);
        $this->assertSame([100.0, 108.0], array_column($trace['moves'], 'to'));
    }

    #[Test]
    public function a_start_no_move_explains_is_not_given_a_reason(): void
    {
        $this->assertNull(OpeningTrace::of($this->captured(105.0, [$this->entry(98.0, EdgeReason::WordPause)]))['placed_by']);
    }

    /** @return array<string, mixed> */
    private function entry(float $time, EdgeReason $reason): array
    {
        return EdgeDecision::placed(0, 'start', 100.0, $time, $reason)->toArray();
    }

    /**
     * @param  list<array<string, mixed>>  $audit
     * @param  array<string, mixed>  $more
     * @return array<string, mixed>
     */
    private function captured(float $start, array $audit, array $more = []): array
    {
        $segments = [['start_time' => $start, 'end_time' => 900.0]];

        return ['type' => 'short_talk', 'plan' => ['segments' => $segments, 'cue_edge_widening' => $audit, ...$more], 'final' => ['segments' => $segments]];
    }
}
