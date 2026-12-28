<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Sermon;

use App\Services\Sermon\SermonHoldBlockers;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A run held before its sermon is cut names the check that stopped it (service review backlog,
 * slice 2): on 2026-12-09, 30 of 37 holds recorded as "composition" had a settled composition
 * and an unresolved cut edge.
 */
class SermonHoldBlockersTest extends TestCase
{
    #[Test]
    public function a_settled_composition_whose_cut_edge_is_unresolved_names_the_edge(): void
    {
        $blockers = SermonHoldBlockers::fromPlan([
            'risks' => [],
            'review_state_blocked_sections' => [],
            'plan_violations' => [['kind' => 'edge_unresolved', 'section_ids' => [4120]]],
        ], segmentCount: 1);

        $this->assertSame([['check' => 'plan_violation', 'kind' => 'edge_unresolved', 'section_ids' => [4120]]], $blockers['blockers']);
        $this->assertSame(
            'The sermon composition is settled, but the cut cannot be made yet. The edge of the cut at section 4120 is unresolved: answer where it starts or ends on the service page.',
            $blockers['message'],
        );
    }

    #[Test]
    public function a_cut_that_leaves_out_untranscribed_speech_names_the_question_to_answer(): void
    {
        $blockers = SermonHoldBlockers::fromPlan(['risks' => [], 'review_state_blocked_sections' => [],
            'plan_violations' => [['kind' => 'unresolved_interval_left_out', 'section_ids' => [4120]]]], segmentCount: 1);

        $this->assertStringContainsString('leaves out speech nobody could transcribe at section 4120: answer whether anything is missing', $blockers['message']);
    }

    #[Test]
    public function a_selected_section_flagged_for_review_is_named_with_its_flags(): void
    {
        $blockers = SermonHoldBlockers::fromPlan([
            'risks' => [],
            'review_state_blocked_sections' => [['section_id' => 77, 'section_type' => 'bible_reading', 'flags' => ['structure_ensemble_disagrees'], 'needs_manual_review' => true]],
            'plan_violations' => [],
        ], segmentCount: 1);

        $this->assertSame('section_review_state', $blockers['blockers'][0]['check']);
        $this->assertSame(77, $blockers['blockers'][0]['section_id']);
        $this->assertStringContainsString('Section 77 (bible reading) is flagged for review (structure ensemble disagrees): answer it on the service page.', $blockers['message']);
    }

    #[Test]
    public function a_genuine_composition_question_keeps_its_own_wording(): void
    {
        $blockers = SermonHoldBlockers::fromPlan([
            'risks' => [['kind' => 'sermon_reading_membership_unresolved', 'detail' => 'Choose the sermon reading: references are missing or multiple readings are plausible.']],
            'review_state_blocked_sections' => [['section_id' => 9, 'section_type' => 'sermon', 'flags' => ['sermon_composition_review_required'], 'needs_manual_review' => true]],
            'plan_violations' => [],
        ], segmentCount: 1);

        $this->assertSame('composition_risk', $blockers['blockers'][0]['check']);
        $this->assertStringStartsWith('Choose the sermon reading: references are missing or multiple readings are plausible.', $blockers['message']);
        $this->assertStringNotContainsString('composition is settled', $blockers['message']);
    }

    #[Test]
    public function a_plan_with_no_named_blocker_and_no_span_says_so(): void
    {
        $blockers = SermonHoldBlockers::fromPlan(['risks' => [], 'review_state_blocked_sections' => [], 'plan_violations' => []], segmentCount: 0);

        $this->assertSame([['check' => 'no_span']], $blockers['blockers']);
        $this->assertSame('No span of the recording could be planned for the sermon.', $blockers['message']);
    }
}
