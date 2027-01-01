<?php

declare(strict_types=1);

namespace Tests\Unit\Services\ChurchService\OutputEdges;

use App\Services\ChurchService\OutputEdges\EdgeDecision;
use App\Services\ChurchService\OutputEdges\EdgeReason;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class EdgeDecisionTest extends TestCase
{
    #[Test]
    public function an_entry_records_how_far_the_edge_moved_and_what_the_rule_saw(): void
    {
        $this->assertSame(['span_index' => 1, 'edge' => 'start', 'original_time' => 10.0, 'time' => 8.0, 'seconds_added' => 2.0, 'seconds_moved' => -2.0,
            'reason' => 'word_pause', 'text_disagreement' => false, 'chosen_pause' => ['start' => 7.9, 'end' => 8.1]],
            EdgeDecision::placed(1, 'start', 10.0, 8.0, EdgeReason::WordPause, ['chosen_pause' => ['start' => 7.9, 'end' => 8.1]])->toArray());
    }

    #[Test]
    public function a_later_rule_amends_the_edges_entry_and_measures_from_where_detection_put_it(): void
    {
        $audit = [EdgeDecision::placed(0, 'end', 100.0, 101.0, EdgeReason::SongEndFade, ['fade_out' => 0.5])->toArray(),
            EdgeDecision::placed(0, 'start', 10.0, 9.0, EdgeReason::WordPause)->toArray()];

        $moved = EdgeDecision::amend($audit, 0, 'end', 999.0, 97.0, EdgeReason::SongChangeDip, ['fade_out' => null]);

        $this->assertCount(2, $moved);
        $this->assertSame($audit[1], $moved[1]);
        $this->assertSame('song_change_dip', $moved[0]['reason']);
        $this->assertSame([97.0, -3.0, 3.0, null], [$moved[0]['time'], $moved[0]['seconds_moved'], $moved[0]['seconds_added'], $moved[0]['fade_out']]);

        $kept = EdgeDecision::amend($audit, 0, 'start', 999.0, 11.0, EdgeReason::DeadFeed, ['dead_feed' => []], keepsReason: true, whenNew: ['window' => []]);
        $this->assertSame('word_pause', $kept[1]['reason']);
        $this->assertArrayNotHasKey('window', $kept[1]);
    }

    #[Test]
    public function an_edge_nothing_had_placed_gets_an_entry_of_its_own(): void
    {
        $interval = EdgeDecision::placed(0, 'end', 100.0, 110.0, EdgeReason::UnresolvedInterval)->toArray();

        $audit = EdgeDecision::amend([$interval], 0, 'end', 100.0, 104.0, EdgeReason::OperatorSetEdge, ['planned_reason' => null]);

        $this->assertSame($interval, $audit[0], 'An interval beside the edge is not the edge.');
        $this->assertSame(['operator_set_edge', 4.0, [], null], [$audit[1]['reason'], $audit[1]['seconds_moved'], $audit[1]['cues'], $audit[1]['window']]);
    }

    #[Test]
    public function each_question_about_a_reason_has_the_answers_its_readers_were_built_on(): void
    {
        $having = static fn (string $question): array => array_column(array_filter(EdgeReason::cases(), static fn (EdgeReason $reason): bool => $reason->{$question}()), 'value');

        $this->assertEqualsCanonicalizing(['unusable_word_times', 'ambiguous_cue_anchor', 'song_end_onset_unresolved', 'spoken_end_thought_unresolved', 'spoken_start_sentence_unresolved'], $having('isUnresolved'));
        $this->assertEqualsCanonicalizing(['song_end_agreed_speech_onset', 'song_end_voice_track_talking'], $having('endsPastTheCut'));
        $this->assertEqualsCanonicalizing(['song_end_silence', 'song_end_speech', 'song_end_fade', 'song_end_speech_over_music'], $having('placesTheNextItem'));
        $this->assertEqualsCanonicalizing(['song_end_speech', 'song_end_fade'], $having('fadesIntoSpeech'));
        $this->assertEqualsCanonicalizing(['song_end_fade', 'song_end_speech', 'song_end_speech_over_music', 'song_end_agreed_speech_onset', 'song_end_voice_track_talking', 'song_end_tail_speech_onset'], $having('endsAtSpeech'));
        $this->assertEqualsCanonicalizing(['operator_set_edge', 'operator_answered_edge'], $having('isTheOperators'));
    }

    #[Test]
    public function a_reason_no_rule_gives_is_none(): void
    {
        $this->assertNull(EdgeReason::of(null));
        $this->assertNull(EdgeReason::of(['time' => 1.0]));
        $this->assertNull(EdgeReason::of(['reason' => 'retired_rule']));
        $this->assertSame(EdgeReason::DeadFeed, EdgeReason::of(['reason' => 'dead_feed']));
    }
}
