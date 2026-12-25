<?php

declare(strict_types=1);

namespace Tests\Feature\Actions\ServiceReview;

use App\Actions\HoldSectionForContentReview;
use App\Actions\ServiceReview\ConfirmServiceSection;
use App\Enums\SectionReviewQuestion;
use App\Enums\ServiceSectionSongMatchType;
use App\Enums\ServiceSectionType;
use App\Models\MediaProcessingLog;
use App\Models\ServiceSection;
use App\Models\User;
use App\Services\Sermon\SermonExtractionPlanResolver;
use App\Support\SectionReviewQuestions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ConfirmServiceSectionTest extends TestCase
{
    use RefreshDatabase;

    private ConfirmServiceSection $action;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->action = app(ConfirmServiceSection::class);
        $this->admin = User::factory()->create(['is_admin' => true]);
    }

    #[Test]
    public function it_clears_review_state_and_records_confirmation_audit_metadata(): void
    {
        $run = MediaProcessingLog::factory()->livestream()->create();

        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id,
            'needs_manual_review' => true,
            'metadata' => [
                'review_reason' => 'structure_low_confidence',
                'review_flags' => ['structure_low_confidence'],
                'manual_review' => ['previous' => 'value'],
            ],
        ]);

        $this->action->execute($section, SectionReviewQuestion::ItemType, $this->admin->id);

        $fresh = $section->fresh();
        $metadata = $fresh?->metadata?->toArray() ?? [];

        $this->assertFalse($fresh?->needs_manual_review);
        $this->assertArrayNotHasKey('review_reason', $metadata);
        $this->assertArrayNotHasKey('review_flags', $metadata);
        $this->assertSame('value', $metadata['manual_review']['previous'] ?? null);
        $this->assertSame($this->admin->id, $metadata['manual_review']['answers']['item_type']['by_user_id'] ?? null);
        $this->assertNotEmpty($metadata['manual_review']['answers']['item_type']['at'] ?? null);
        $this->assertArrayNotHasKey('confirmed_at', $metadata['manual_review']);
    }

    #[Test]
    public function it_promotes_an_inferred_song_match_when_the_operator_confirms_it(): void
    {
        $run = MediaProcessingLog::factory()->livestream()->create();

        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id,
            'section_type' => ServiceSectionType::Song->value,
            'song_match_type' => ServiceSectionSongMatchType::Inferred->value,
            'needs_manual_review' => true,
            'metadata' => ['review_flags' => ['song_alignment_inferred']],
        ]);

        $this->action->execute($section, SectionReviewQuestion::SongIdentity, $this->admin->id);

        $fresh = $section->fresh();
        $metadata = $fresh?->metadata?->toArray() ?? [];

        $this->assertSame(ServiceSectionSongMatchType::Confirmed, $fresh?->song_match_type);
        $this->assertNotEmpty($metadata['manual_review']['song_match_reviewed_at'] ?? null);
        $this->assertSame($this->admin->id, $metadata['manual_review']['song_match_reviewed_by_user_id'] ?? null);
    }

    #[Test]
    public function it_records_an_unmatched_song_match_as_reviewed_without_falsely_linking_a_song(): void
    {
        $run = MediaProcessingLog::factory()->livestream()->create();

        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id,
            'section_type' => ServiceSectionType::Song->value,
            'song_match_type' => ServiceSectionSongMatchType::Unmatched->value,
            'needs_manual_review' => true,
        ]);

        $this->action->execute($section, SectionReviewQuestion::SongIdentity, $this->admin->id);

        $fresh = $section->fresh();
        $metadata = $fresh?->metadata?->toArray() ?? [];

        $this->assertFalse($fresh?->needs_manual_review);
        $this->assertSame(ServiceSectionSongMatchType::Unmatched, $fresh?->song_match_type);
        $this->assertNotEmpty($metadata['manual_review']['song_match_reviewed_at'] ?? null);
    }

    #[Test]
    public function a_generic_confirmation_cannot_hide_an_unresolved_sermon_composition(): void
    {
        $log = MediaProcessingLog::factory()->livestream()->create();
        $sermon = ServiceSection::factory()->create(['media_processing_log_id' => $log->id,
            'section_type' => ServiceSectionType::Sermon, 'start_time' => 100, 'end_time' => 300, 'needs_manual_review' => false]);
        // Neither reading names a passage, and only one is directly before the sermon: which is
        // its reading stays a question (the 2026-10-13 rule takes the one before it only when
        // nothing else is in doubt).
        ServiceSection::factory()->create(['media_processing_log_id' => $log->id,
            'section_type' => ServiceSectionType::BibleReading, 'start_time' => 10, 'end_time' => 40]);
        ServiceSection::factory()->create(['media_processing_log_id' => $log->id,
            'section_type' => ServiceSectionType::Song, 'start_time' => 45, 'end_time' => 60]);
        ServiceSection::factory()->create(['media_processing_log_id' => $log->id,
            'section_type' => ServiceSectionType::BibleReading, 'start_time' => 65, 'end_time' => 90]);
        app(SermonExtractionPlanResolver::class)->persistComposition($log);
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('Resolve the sermon membership');
        $this->action->execute($sermon->fresh(), SectionReviewQuestion::SermonParts, $this->admin->id);
    }

    #[Test]
    public function answering_who_spoke_leaves_a_doubt_about_the_talks_placement_open(): void
    {
        $talk = ServiceSection::factory()->create([
            'media_processing_log_id' => MediaProcessingLog::factory()->livestream()->create()->id,
            'section_type' => ServiceSectionType::ShortTalk->value,
            'needs_manual_review' => true,
            'metadata' => [
                'review_reason' => 'talk_speaker_no_match',
                'review_flags' => ['structure_ensemble_disagrees', 'talk_speaker_review'],
            ],
        ]);

        $this->action->execute($talk, SectionReviewQuestion::Speaker, $this->admin->id);

        $fresh = $talk->fresh();
        $metadata = $fresh?->metadata?->toArray() ?? [];
        $this->assertTrue($fresh?->needs_manual_review);
        $this->assertSame(['structure_ensemble_disagrees'], $metadata['review_flags']);
        $this->assertSame('structure_ensemble_disagrees', $metadata['review_reason']);
        $this->assertNotEmpty($metadata['manual_review']['answers']['speaker']['at'] ?? null);
        $this->assertArrayNotHasKey('placement', $metadata['manual_review']['answers']);
    }

    #[Test]
    public function saying_a_section_is_in_the_right_place_never_releases_a_proven_content_defect(): void
    {
        $sermon = ServiceSection::factory()->create([
            'media_processing_log_id' => MediaProcessingLog::factory()->livestream()->create()->id,
            'section_type' => ServiceSectionType::Sermon->value,
            'needs_manual_review' => true,
            'metadata' => ['review_flags' => ['structure_ensemble_disagrees', HoldSectionForContentReview::FLAG]],
        ]);

        $this->action->execute($sermon, SectionReviewQuestion::StartPoint, $this->admin->id);
        $this->action->execute($sermon->refresh(), SectionReviewQuestion::EndPoint, $this->admin->id);

        $fresh = $sermon->fresh();
        $this->assertTrue($fresh?->needs_manual_review);
        $this->assertSame([HoldSectionForContentReview::FLAG], $fresh?->metadata?->toArray()['review_flags']);
    }

    /** The run's ensemble question already asks the doubted start, end or existence; asking it on the section too repeated it. */
    #[Test]
    public function a_disagreement_the_run_already_asks_about_is_not_asked_again_on_the_section(): void
    {
        $run = MediaProcessingLog::factory()->livestream()->create([
            'processing_metadata' => ['service_structure_ensemble' => [[
                'composition' => ['disputes' => [['type' => 'song', 'start_time' => 100.0, 'end_time' => 290.0, 'edges' => ['start', 'end']]]],
            ]]],
        ]);
        $section = fn (float $start, float $end): ServiceSection => ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id,
            'section_type' => ServiceSectionType::Song->value,
            'start_time' => $start,
            'end_time' => $end,
            'needs_manual_review' => true,
            'metadata' => ['review_flags' => ['structure_ensemble_disagrees']],
        ]);

        $this->assertSame([], SectionReviewQuestions::open($section(100.0, 290.0), ['needs_manual_review']));
        $run->update(['processing_metadata' => ['service_structure_ensemble' => [[
            'composition' => ['disputes' => [
                ['type' => 'bible_reading', 'start_time' => 219.518, 'end_time' => 253.246],
                ['type' => 'bible_reading', 'start_time' => 4044.6, 'end_time' => 4062.33],
                ['type' => 'song', 'start_time' => 5000, 'end_time' => 5100, 'edges' => ['start']],
            ]],
        ]]]]);
        foreach ([$section(253.246, 1144.21), $section(3810, 4044.47), $section(250, 350)] as $neighbour) {
            $this->assertSame([SectionReviewQuestion::StartPoint, SectionReviewQuestion::EndPoint], SectionReviewQuestions::open($neighbour, []));
        }
        $song = $section(5000, 5100);
        $this->assertSame([SectionReviewQuestion::EndPoint], SectionReviewQuestions::open($song, []));
        $this->action->execute($song, SectionReviewQuestion::EndPoint, $this->admin->id);
        $this->assertSame([], SectionReviewQuestions::open($song->refresh(), []));
        $this->assertTrue($song->needs_manual_review);
        $this->assertSame(
            [SectionReviewQuestion::StartPoint, SectionReviewQuestion::EndPoint],
            SectionReviewQuestions::open($section(400.0, 600.0), ['needs_manual_review']),
        );
    }

    /** Operator, 17 December 2026: the start and the end are separate questions. */
    #[Test]
    public function answering_where_a_section_starts_leaves_where_it_ends_to_ask(): void
    {
        $song = ServiceSection::factory()->create([
            'media_processing_log_id' => MediaProcessingLog::factory()->livestream()->create()->id,
            'section_type' => ServiceSectionType::Song->value,
            'needs_manual_review' => true,
            'metadata' => ['review_flags' => ['structure_ensemble_disagrees']],
        ]);

        $this->action->execute($song, SectionReviewQuestion::StartPoint, $this->admin->id);

        $fresh = $song->fresh();
        $this->assertTrue($fresh?->needs_manual_review);
        $this->assertSame([SectionReviewQuestions::ENSEMBLE_END_UNCONFIRMED], $fresh?->metadata?->toArray()['review_flags']);
        $this->assertSame([SectionReviewQuestion::EndPoint], SectionReviewQuestions::open($fresh, ['needs_manual_review']));

        $this->action->execute($fresh, SectionReviewQuestion::EndPoint, $this->admin->id);

        $this->assertFalse($song->fresh()?->needs_manual_review);
    }

    #[Test]
    public function saying_a_song_is_in_the_right_place_does_not_answer_its_song_check(): void
    {
        $song = ServiceSection::factory()->create([
            'media_processing_log_id' => MediaProcessingLog::factory()->livestream()->create()->id,
            'section_type' => ServiceSectionType::Song->value,
            'needs_manual_review' => true,
            'metadata' => [
                'review_flags' => ['structure_low_confidence'],
                'song_publication_review' => [
                    'decided_at' => now()->subDay()->toIso8601String(),
                    'reasons' => [['kind' => 'song_quiet_introduction', 'detail' => 'Quiet start.']],
                ],
            ],
        ]);

        $this->action->execute($song, SectionReviewQuestion::Placement, $this->admin->id);

        $this->assertTrue($song->fresh()?->needs_manual_review);
    }
}
