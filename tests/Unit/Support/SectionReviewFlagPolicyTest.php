<?php

declare(strict_types=1);

namespace Tests\Unit\Support;

use App\Enums\ServiceSectionType;
use App\Services\ChurchService\Structure\ServiceStructureValidator;
use App\Support\SectionReviewFlagPolicy;
use App\Support\SermonAutoExtractionPolicy;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class SectionReviewFlagPolicyTest extends TestCase
{
    #[Test]
    public function no_flags_never_requires_manual_review(): void
    {
        $this->assertFalse(SectionReviewFlagPolicy::requiresManualReview(ServiceSectionType::Song, []));
        $this->assertFalse(SectionReviewFlagPolicy::requiresManualReview(ServiceSectionType::Notices, []));
    }

    #[Test]
    public function cross_type_inversion_never_forces_review(): void
    {
        $this->assertFalse(SectionReviewFlagPolicy::requiresManualReview(
            ServiceSectionType::Sermon,
            [ServiceStructureValidator::FLAG_OOS_CROSS_TYPE_INVERSION],
        ));
    }

    #[Test]
    public function low_confidence_and_micro_only_matter_on_structural_uncertainty_types(): void
    {
        // Filler types: demoted.
        $this->assertFalse(SectionReviewFlagPolicy::requiresManualReview(
            ServiceSectionType::Notices,
            [ServiceStructureValidator::FLAG_LOW_CONFIDENCE],
        ));
        $this->assertFalse(SectionReviewFlagPolicy::requiresManualReview(
            ServiceSectionType::Welcome,
            [ServiceStructureValidator::FLAG_MICRO_SECTION],
        ));

        // Structural-uncertainty types: still reviewed.
        $this->assertTrue(SectionReviewFlagPolicy::requiresManualReview(
            ServiceSectionType::Sermon,
            [ServiceStructureValidator::FLAG_LOW_CONFIDENCE],
        ));
    }

    /**
     * Operator 2026-11-27: a reading makes no clip of its own, so its low confidence asks nothing on
     * the reading; a sermon that cuts it asks instead (`sermon_reading_bounds_unconfirmed`).
     */
    #[Test]
    public function low_confidence_alone_does_not_review_a_reading(): void
    {
        $this->assertFalse(SectionReviewFlagPolicy::requiresManualReview(
            ServiceSectionType::BibleReading,
            [ServiceStructureValidator::FLAG_LOW_CONFIDENCE],
        ));
        $this->assertFalse(SectionReviewFlagPolicy::lowConfidenceAsks(ServiceSectionType::BibleReading));
        $this->assertTrue(SectionReviewFlagPolicy::lowConfidenceAsks(ServiceSectionType::Song));

        // Other structural doubts about a reading still ask.
        $this->assertTrue(SectionReviewFlagPolicy::requiresManualReview(
            ServiceSectionType::BibleReading,
            [ServiceStructureValidator::FLAG_LOW_CONFIDENCE, ServiceStructureValidator::FLAG_MICRO_SECTION],
        ));
    }

    #[Test]
    public function oos_structure_mismatch_is_demoted_on_non_publishable_filler_only(): void
    {
        // OD-1: welcome/notices/prayer/other carrying only an OoS structure
        // mismatch are no longer forced into review — the mismatch is about OoS
        // ordering, not the filler section itself.
        $this->assertFalse(SectionReviewFlagPolicy::requiresManualReview(
            ServiceSectionType::Welcome,
            [ServiceStructureValidator::FLAG_OOS_STRUCTURE_MISMATCH],
        ));
        $this->assertFalse(SectionReviewFlagPolicy::requiresManualReview(
            ServiceSectionType::Notices,
            [ServiceStructureValidator::FLAG_OOS_STRUCTURE_MISMATCH],
        ));

        // A mismatched sermon still warrants a look — its boundaries matter.
        $this->assertTrue(SectionReviewFlagPolicy::requiresManualReview(
            ServiceSectionType::Sermon,
            [ServiceStructureValidator::FLAG_OOS_STRUCTURE_MISMATCH],
        ));
    }

    #[Test]
    public function a_suspected_closing_benediction_never_forces_review(): void
    {
        // A short closing bible_reading flagged as a suspected benediction is
        // filler-by-position, never the preached text — no operator action.
        $this->assertFalse(SectionReviewFlagPolicy::requiresManualReview(
            ServiceSectionType::BibleReading,
            [ServiceStructureValidator::FLAG_BENEDICTION_SUSPECT],
        ));
    }

    #[Test]
    public function an_unrecognised_flag_still_forces_review(): void
    {
        $this->assertTrue(SectionReviewFlagPolicy::requiresManualReview(
            ServiceSectionType::Notices,
            ['ambiguous_sermon_detection'],
        ));
    }

    #[Test]
    public function a_demotable_flag_alongside_a_hard_flag_still_forces_review(): void
    {
        $this->assertTrue(SectionReviewFlagPolicy::requiresManualReview(
            ServiceSectionType::Notices,
            [ServiceStructureValidator::FLAG_OOS_STRUCTURE_MISMATCH, 'unmatched_song_section'],
        ));
    }

    /**
     * The two ordering flags are deliberately treated differently. A cross-type
     * inversion fires on ~42% of services with OoS claims — reviewing them all
     * would be noise. A same-type inversion fires on ~6%, and is the stronger
     * signal, so it is worth an operator's eye.
     */
    #[Test]
    public function a_same_type_oos_inversion_forces_review_though_a_cross_type_one_does_not(): void
    {
        $this->assertTrue(SectionReviewFlagPolicy::requiresManualReview(
            ServiceSectionType::Song,
            [ServiceStructureValidator::FLAG_OOS_SAME_TYPE_INVERSION],
        ));

        $this->assertFalse(SectionReviewFlagPolicy::requiresManualReview(
            ServiceSectionType::Song,
            [ServiceStructureValidator::FLAG_OOS_CROSS_TYPE_INVERSION],
        ));
    }

    #[Test]
    public function a_merged_interrupted_sermon_forces_review(): void
    {
        $this->assertTrue(SectionReviewFlagPolicy::requiresManualReview(
            ServiceSectionType::Sermon,
            [ServiceStructureValidator::FLAG_SERMON_INTERRUPTION_MERGED],
        ));
    }

    /**
     * Ordering flags question which OoS item a section aligns to, never its
     * boundaries, so they must not demote extraction. The merge flag moves the
     * sermon's own boundaries, so it must.
     */
    #[Test]
    public function ordering_flags_permit_auto_extraction_but_the_sermon_merge_flag_does_not(): void
    {
        $this->assertTrue(SermonAutoExtractionPolicy::reviewStatePermitsAutoExtraction(
            true,
            [ServiceStructureValidator::FLAG_OOS_SAME_TYPE_INVERSION],
        ));

        $this->assertFalse(SermonAutoExtractionPolicy::reviewStatePermitsAutoExtraction(
            true,
            [ServiceStructureValidator::FLAG_SERMON_INTERRUPTION_MERGED],
        ));
    }

    /**
     * Two talks around a reading may be one talk missing its ending, so the span itself is in
     * question: the talk waits for a person and is not cut on its own.
     */
    #[Test]
    public function an_interrupted_talk_forces_review_and_is_not_auto_extracted(): void
    {
        $flags = [ServiceStructureValidator::FLAG_TALK_INTERRUPTED];

        $this->assertTrue(SectionReviewFlagPolicy::requiresManualReview(ServiceSectionType::ShortTalk, $flags));
        $this->assertFalse(SermonAutoExtractionPolicy::reviewStatePermitsAutoExtraction(true, $flags));
    }

    /**
     * A talk under a minute is almost always a fragment of something else ("Children
     * dismissed"), so a person decides what it is before anything is cut.
     */
    #[Test]
    public function a_talk_fragment_forces_review_and_is_not_auto_extracted(): void
    {
        $flags = [ServiceStructureValidator::FLAG_TALK_FRAGMENT];

        $this->assertTrue(SectionReviewFlagPolicy::requiresManualReview(ServiceSectionType::ShortTalk, $flags));
        $this->assertFalse(SermonAutoExtractionPolicy::reviewStatePermitsAutoExtraction(true, $flags));
    }

    /**
     * A dead feed inside the talk cannot be restored and does not question the cut, so the
     * talk is reviewed with its media rather than left unextracted.
     */
    #[Test]
    public function a_talk_audio_dropout_forces_review_but_still_permits_auto_extraction(): void
    {
        $this->assertTrue(SectionReviewFlagPolicy::requiresManualReview(
            ServiceSectionType::Sermon,
            [ServiceStructureValidator::FLAG_TALK_AUDIO_DROPOUT],
        ));

        $this->assertTrue(SermonAutoExtractionPolicy::reviewStatePermitsAutoExtraction(
            true,
            [ServiceStructureValidator::FLAG_TALK_AUDIO_DROPOUT],
        ));
    }

    #[Test]
    public function a_merged_interruption_never_permits_auto_extraction(): void
    {
        $this->assertFalse(SermonAutoExtractionPolicy::reviewStatePermitsAutoExtraction(
            false,
            [ServiceStructureValidator::FLAG_SERMON_INTERRUPTION_MERGED],
        ));
    }

    /**
     * The boundary flag asks a person to check where the sermon ends; the
     * recorded policy is to preserve the inclusive span and review it after the
     * fact. Disqualifying extraction on it would leave a flagged run with no
     * sermon at all, which is the opposite of a reviewable outcome.
     */
    #[Test]
    public function a_material_sermon_composition_flag_blocks_auto_extraction_until_reviewed(): void
    {
        $this->assertFalse(SermonAutoExtractionPolicy::reviewStatePermitsAutoExtraction(
            false,
            [ServiceStructureValidator::FLAG_SERMON_BOUNDARY_MATERIAL_RISK],
        ));

        $this->assertFalse(SermonAutoExtractionPolicy::reviewStatePermitsAutoExtraction(
            true,
            [ServiceStructureValidator::FLAG_SERMON_BOUNDARY_MATERIAL_RISK],
        ));
    }

    /**
     * D5: the flag fires on "no bible_reading section near the sermon", which
     * the sermon span extracts correctly around either way. The only thing a
     * reviewer could supply is the passage, so a sermon that stated its own has
     * nothing left to ask for.
     */
    #[Test]
    public function a_missing_preached_reading_is_demoted_when_the_sermon_names_its_passage(): void
    {
        $this->assertFalse(SectionReviewFlagPolicy::requiresManualReview(
            ServiceSectionType::Sermon,
            [ServiceStructureValidator::FLAG_MISSING_PREACHED_READING],
            'Philippians 1:3-8',
        ));
    }

    #[Test]
    public function a_missing_preached_reading_still_reviews_a_sermon_with_no_passage_at_all(): void
    {
        $this->assertTrue(SectionReviewFlagPolicy::requiresManualReview(
            ServiceSectionType::Sermon,
            [ServiceStructureValidator::FLAG_MISSING_PREACHED_READING],
            null,
        ));

        // A blank reference is no reference: it gives a reviewer nothing to read.
        $this->assertTrue(SectionReviewFlagPolicy::requiresManualReview(
            ServiceSectionType::Sermon,
            [ServiceStructureValidator::FLAG_MISSING_PREACHED_READING],
            '   ',
        ));
    }

    #[Test]
    public function a_known_passage_does_not_demote_any_other_flag_on_the_same_sermon(): void
    {
        $this->assertTrue(SectionReviewFlagPolicy::requiresManualReview(
            ServiceSectionType::Sermon,
            [
                ServiceStructureValidator::FLAG_MISSING_PREACHED_READING,
                ServiceStructureValidator::FLAG_SERMON_INTERRUPTION_MERGED,
            ],
            'Titus 3:1-8',
        ));
    }
}
