<?php

declare(strict_types=1);

namespace Tests\Unit\Support;

use App\Actions\HoldSectionForContentReview;
use App\Actions\ServiceReview\ConfirmServiceSection;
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
            [SectionReviewQuestion::StartPoint, SectionReviewQuestion::EndPoint, SectionReviewQuestion::Speaker],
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
            [SectionReviewQuestion::StartPoint, SectionReviewQuestion::EndPoint, SectionReviewQuestion::ContentHold],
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
        $waiting = clone $checked;
        $waiting->publication_status = ServiceSectionPublicationStatus::NotApplicable;
        $this->assertSame([], SectionReviewQuestions::open($waiting, ['song_publication_review']));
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
            [SectionReviewQuestion::StartPoint, SectionReviewQuestion::EndPoint, SectionReviewQuestion::Edge, SectionReviewQuestion::Speaker],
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

    /** Operator, 17 December 2026: "Is this part of the service correct?" asked several things at once. */
    #[Test]
    public function each_structure_doubt_asks_its_own_question(): void
    {
        $this->assertSame(SectionReviewQuestion::ItemType, SectionReviewQuestion::forFlag('structure_low_confidence'));
        $this->assertSame(SectionReviewQuestion::TypeUnresolved, SectionReviewQuestion::forFlag('structure_oos_type_unresolved'));
        $this->assertSame(SectionReviewQuestion::WholeItem, SectionReviewQuestion::forFlag('structure_talk_fragment'));
        $this->assertSame(SectionReviewQuestion::WholeItem, SectionReviewQuestion::forFlag('structure_micro_section'));
        $this->assertSame(SectionReviewQuestion::SeparateTalk, SectionReviewQuestion::forFlag('structure_talk_interrupted'));
        $this->assertSame(SectionReviewQuestion::StartPoint, SectionReviewQuestion::forFlag('structure_ensemble_disagrees'));
        $this->assertSame(SectionReviewQuestion::EndPoint, SectionReviewQuestion::forFlag(SectionReviewQuestions::ENSEMBLE_END_UNCONFIRMED));
        $this->assertSame(SectionReviewQuestion::MissingStart, SectionReviewQuestion::forFlag('structure_untranscribed_speech_before_section'));
        $this->assertSame(SectionReviewQuestion::PlanOrder, SectionReviewQuestion::forFlag('structure_oos_same_type_inversion'));
        $this->assertSame(SectionReviewQuestion::SharedPlanItem, SectionReviewQuestion::forFlag('structure_oos_shared_item'));
        $this->assertSame(SectionReviewQuestion::SpokenNotSung, SectionReviewQuestion::forFlag('structure_section_reads_as_sung'));
        $this->assertSame(SectionReviewQuestion::SongAudible, SectionReviewQuestion::forFlag('structure_song_over_dead_feed'));
        $this->assertSame(SectionReviewQuestion::OnlyTheSong, SectionReviewQuestion::forFlag('structure_song_swallows_speech'));
        $this->assertSame(SectionReviewQuestion::AddedMusic, SectionReviewQuestion::forFlag('structure_song_widened_into_music'));
    }

    #[Test]
    public function the_start_and_the_end_are_asked_as_separate_questions(): void
    {
        $this->assertSame('Does this talk start in the right place?', SectionReviewQuestion::StartPoint->asked(ServiceSectionType::ShortTalk));
        $this->assertSame('Does this song end in the right place?', SectionReviewQuestion::EndPoint->asked(ServiceSectionType::Song));
        $this->assertSame('Was this a talk?', SectionReviewQuestion::ItemType->asked(ServiceSectionType::ShortTalk));
        $this->assertSame('Yes, it was a sermon', SectionReviewQuestion::ItemType->yesLabel(ServiceSectionType::Sermon));
        $this->assertSame('Is this a whole reading, not part of something else?', SectionReviewQuestion::WholeItem->asked(ServiceSectionType::BibleReading));
    }

    #[Test]
    public function a_low_confidence_reason_asks_what_the_section_was(): void
    {
        $talk = $this->talk([]);

        $this->assertSame(SectionReviewQuestion::ItemType, SectionReviewQuestions::open($talk, ['low_confidence'])[0]);
    }

    #[Test]
    public function a_confirmed_talk_needs_both_edges_checked_for_the_current_window(): void
    {
        $talk = $this->talk(['structure_low_confidence', 'structure_talk_fragment']);
        $talk->start_time = 30;
        $talk->end_time = 68;
        $confirm = new ConfirmServiceSection;
        $questions = static fn (): array => SectionReviewQuestions::open($talk, ['low_confidence']);
        $this->assertSame([SectionReviewQuestion::WholeItem, SectionReviewQuestion::StartPoint, SectionReviewQuestion::EndPoint, SectionReviewQuestion::Speaker], $questions());
        $confirm->apply($talk, SectionReviewQuestion::StartPoint, 1);
        $this->assertNotContains(SectionReviewQuestion::StartPoint, $questions());
        $this->assertContains(SectionReviewQuestion::EndPoint, $questions());
        $talk->end_time = 69;
        $this->assertContains(SectionReviewQuestion::StartPoint, $questions());
        $confirm->apply($talk, SectionReviewQuestion::StartPoint, 1);
        $confirm->apply($talk, SectionReviewQuestion::EndPoint, 1);
        $this->assertSame(['structure_talk_fragment'], $talk->metadata?->reviewFlags);
        $this->assertTrue($talk->needs_manual_review);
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
