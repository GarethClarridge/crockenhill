<?php

declare(strict_types=1);

namespace Tests\Unit\Support;

use App\Actions\HoldSectionForContentReview;
use App\Enums\SectionReviewQuestion;
use App\Enums\ServiceSectionPublicationStatus;
use App\Enums\ServiceSectionType;
use App\Models\ServiceSection;
use App\Support\SectionReviewQuestions;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class SectionReviewQuestionsTest extends TestCase
{
    #[Test]
    public function a_talk_held_for_its_placement_and_its_speaker_is_asked_them_one_after_the_other(): void
    {
        $talk = $this->talk(['structure_ensemble_disagrees', 'talk_speaker_review']);

        $this->assertSame(
            [SectionReviewQuestion::Placement, SectionReviewQuestion::Speaker],
            SectionReviewQuestions::open($talk, ['needs_manual_review']),
        );
    }

    #[Test]
    public function a_flag_that_never_holds_a_section_asks_nothing(): void
    {
        $talk = $this->talk(['structure_oos_cross_type_inversion', 'talk_speaker_review']);

        $this->assertSame([SectionReviewQuestion::Speaker], SectionReviewQuestions::open($talk, ['needs_manual_review']));
    }

    #[Test]
    public function a_proven_content_defect_is_its_own_question_after_placement(): void
    {
        $sermon = new ServiceSection([
            'section_type' => ServiceSectionType::Sermon,
            'needs_manual_review' => true,
            'metadata' => ['review_flags' => [HoldSectionForContentReview::FLAG, 'structure_ensemble_disagrees']],
        ]);

        $this->assertSame(
            [SectionReviewQuestion::Placement, SectionReviewQuestion::ContentHold],
            SectionReviewQuestions::open($sermon, ['needs_manual_review']),
        );
    }

    #[Test]
    public function a_held_song_is_asked_its_check_before_publishing_and_a_bare_hold_asks_about_placement(): void
    {
        $checked = new ServiceSection([
            'section_type' => ServiceSectionType::Song,
            'needs_manual_review' => true,
            'publication_status' => ServiceSectionPublicationStatus::PendingApproval,
            'metadata' => ['song_publication_review' => ['reasons' => [['kind' => 'song_quiet_introduction', 'detail' => 'Quiet.']]]],
        ]);
        $bare = new ServiceSection(['section_type' => ServiceSectionType::Song, 'needs_manual_review' => true, 'metadata' => []]);

        $this->assertSame(
            [SectionReviewQuestion::SongCheck, SectionReviewQuestion::Publication],
            SectionReviewQuestions::open($checked, ['needs_manual_review', 'pending_approval', 'song_publication_review']),
        );
        $this->assertSame([SectionReviewQuestion::Placement], SectionReviewQuestions::open($bare, ['needs_manual_review']));
    }

    #[Test]
    public function a_refused_edge_is_asked_after_placement_and_before_the_talk_details(): void
    {
        $talk = $this->talk(['structure_ensemble_disagrees', 'talk_speaker_review']);

        $this->assertSame(
            [SectionReviewQuestion::Placement, SectionReviewQuestion::Edge, SectionReviewQuestion::Speaker],
            SectionReviewQuestions::open($talk, ['needs_manual_review'], edgeRefused: true),
        );
    }

    #[Test]
    public function every_flag_belongs_to_exactly_one_question(): void
    {
        $this->assertSame(SectionReviewQuestion::Speaker, SectionReviewQuestion::forFlag('talk_speaker_review'));
        $this->assertSame(SectionReviewQuestion::SongIdentity, SectionReviewQuestion::forFlag('unmatched_song_section'));
        $this->assertSame(SectionReviewQuestion::SermonParts, SectionReviewQuestion::forFlag('sermon_composition_review_required'));
        $this->assertSame(SectionReviewQuestion::Sound, SectionReviewQuestion::forFlag('structure_talk_audio_dropout'));
        $this->assertSame(SectionReviewQuestion::Transcript, SectionReviewQuestion::forFlag('transcript_repetition_suspect'));
        $this->assertSame(SectionReviewQuestion::Placement, SectionReviewQuestion::forFlag('a_flag_written_next_year'));
    }

    /** @param list<string> $flags */
    private function talk(array $flags): ServiceSection
    {
        return new ServiceSection([
            'section_type' => ServiceSectionType::ShortTalk,
            'needs_manual_review' => true,
            'publication_status' => ServiceSectionPublicationStatus::NotApplicable,
            'metadata' => [
                'review_flags' => $flags,
                'talk_type' => ['reviewed' => ['value' => 'childrens_talk']],
            ],
        ]);
    }
}
