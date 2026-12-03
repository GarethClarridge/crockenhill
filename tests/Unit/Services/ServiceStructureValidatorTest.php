<?php

declare(strict_types=1);

namespace Tests\Unit\Services;

use App\Data\ServiceStructure;
use App\Data\ServiceStructureSection;
use App\Enums\ServiceSectionType;
use App\Models\Song;
use App\Services\ChurchService\Structure\ServiceStructureDrawExecutor;
use App\Services\ChurchService\Structure\ServiceStructureValidator;
use App\Services\ChurchService\Structure\ValidationContext;
use App\Services\ChurchService\Structure\ValidationResult;
use App\Services\Song\SongCatalogueNaming;
use App\Services\Song\SongTitleResolver;
use App\Support\SectionReviewFlagPolicy;
use App\Support\SermonAutoExtractionPolicy;
use Illuminate\Support\Facades\Config;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class ServiceStructureValidatorTest extends TestCase
{
    private ServiceStructureValidator $validator;

    protected function setUp(): void
    {
        parent::setUp();

        Config::set('media-processing.service_structure.coverage_floor', 0.7);
        Config::set('media-processing.service_structure.min_section_seconds', 15);
        Config::set('media-processing.segmentation.min_sermon_duration', 300.0);
        Config::set('media-processing.section_extraction.enhanced_sermon.max_sermon_duration_seconds', 2700);
        Config::set('media-processing.reading_references.benediction_max_duration_seconds', 60);

        $this->validator = new ServiceStructureValidator(
            SongCatalogueNaming::using(SongTitleResolver::fromRows(self::catalogueFixture())),
        );
    }

    /**
     * A catalogue small enough to read, carrying every song the marker tests name.
     *
     * The two "Jesus Is Lord" rows are the live catalogue's, pinned deliberately: they are
     * why the marker is asked whether it *names* a song rather than which one. The resolver
     * refuses to choose between them, so a marker reading "Jesus Is Lord" resolves to nothing
     * while still plainly being a song title.
     *
     * @return list<array{id: int, canonical_key: string, title: string, praise_number: ?string, alternate_title: ?string, first_line_key: ?string}>
     */
    private static function catalogueFixture(): array
    {
        $rows = [
            ['How Lovely On The Mountains', null, null],
            ['Almighty Lord Most High Draw Near #823', '823', null],
            ['God Of Glory #244', '244', null],
            ['Come And See #415', '415', null],
            ['All Praise To Him', null, null],
            ['What A Friend We Have In Jesus #614', '614', null],
            ['Who Can Cheer The Heart Like Jesus #340', '340', null],
            ['Who has held the oceans in His hands', null, 'Behold Our God'],
            ["Jesus Is Lord! Creation's voice proclaims it", null, null],
            ['Jesus Is Lord — the cry that echoes through creation', null, null],
            // One hymn under two catalogue rows, exactly as the live catalogue carries it.
            ['My Hope Is Built #779', '779', null],
            ['My hope is built on nothing less', null, null],
        ];

        $catalogue = [];

        foreach ($rows as $index => [$title, $praiseNumber, $alternateTitle]) {
            $catalogue[] = [
                'id' => $index + 1,
                'canonical_key' => Song::canonicalizeKey($title),
                'title' => $title,
                'praise_number' => $praiseNumber,
                'alternate_title' => $alternateTitle,
                'first_line_key' => null,
            ];
        }

        return $catalogue;
    }

    #[Test]
    public function a_clean_structure_passes_with_no_flags(): void
    {
        $result = $this->validator->validate($this->cleanStructure(), $this->context());

        $this->assertTrue($result->passed());
        $this->assertSame([], $result->hardFailures);
        $this->assertSame([], $result->unmatchedOosItemIds);

        foreach ($result->structure->sections as $section) {
            $this->assertSame([], $section->reviewFlags);
        }
    }

    #[Test]
    public function an_empty_structure_fails_hard(): void
    {
        $result = $this->validator->validate(new ServiceStructure([]), $this->context());

        $this->assertFalse($result->passed());
        $this->assertSame(['no_sections'], $result->failureCodes());
    }

    /**
     * The detector places seams approximately. Preserving both spans duplicates a
     * few seconds across two clips; clamping one back would fabricate a boundary
     * the detector never asserted, and rejecting the structure discards the whole
     * run's output over it.
     */
    #[Test]
    public function a_seam_overlap_does_not_fail_hard(): void
    {
        $structure = ServiceStructure::fromSections([
            $this->section('welcome', 0.0, 120.0, oosItemId: 1),
            $this->section('song', 100.0, 400.0, oosItemId: 2), // overlaps welcome by 20 s
            $this->section('sermon', 500.0, 2200.0, oosItemId: 4),
        ]);

        $result = $this->validator->validate($structure, $this->context());

        $this->assertNotContains('non_chronological', $result->failureCodes());
    }

    /**
     * The two shapes that killed runs #967 and #971 in the first historic pass:
     * a 3.1 s sermon/song seam and a 16.9 s song/prayer seam. Both were rejected
     * on `non_chronological` alone.
     *
     * @param  float  $overlapSeconds  How far the later section starts before the earlier one ends
     */
    #[Test]
    #[TestWith([3.1])]
    #[TestWith([16.92])]
    public function the_seam_overlaps_seen_in_the_first_historic_pass_do_not_fail_hard(float $overlapSeconds): void
    {
        $structure = ServiceStructure::fromSections([
            $this->section('welcome', 0.0, 120.0, oosItemId: 1),
            $this->section('song', 130.0, 400.0, oosItemId: 2),
            $this->section('sermon', 500.0, 2200.0, oosItemId: 4),
            $this->section('other', 2200.0 - $overlapSeconds, 2400.0, oosItemId: 5),
        ]);

        $result = $this->validator->validate($structure, $this->context());

        $this->assertNotContains('non_chronological', $result->failureCodes());
    }

    /**
     * A section lying almost entirely inside its predecessor is not the item it
     * claims to be — most of this "song" is sermon hangover — so it is rejected
     * even though every timestamp sits inside the recording.
     */
    #[Test]
    public function a_grossly_contained_section_fails_hard(): void
    {
        $structure = ServiceStructure::fromSections([
            $this->section('welcome', 0.0, 120.0, oosItemId: 1),
            $this->section('sermon', 500.0, 2200.0, oosItemId: 4),
            $this->section('song', 1900.0, 2230.0, oosItemId: 2), // 300 s of its 330 s is inside the sermon
        ]);

        $result = $this->validator->validate($structure, $this->context());

        $this->assertContains('non_chronological', $result->failureCodes());
    }

    /**
     * The fraction alone is not enough: a short item sharing most of its length
     * with a neighbour is a seam on a small section, not incoherence. Micro
     * sections are flagged separately.
     */
    #[Test]
    public function a_short_section_sharing_most_of_its_length_does_not_fail_hard(): void
    {
        $structure = ServiceStructure::fromSections([
            $this->section('welcome', 0.0, 120.0, oosItemId: 1),
            $this->section('song', 130.0, 400.0, oosItemId: 2),
            $this->section('other', 385.0, 405.0, oosItemId: 5), // 15 s of its 20 s overlaps
            $this->section('sermon', 500.0, 2200.0, oosItemId: 4),
        ]);

        $result = $this->validator->validate($structure, $this->context());

        $this->assertNotContains('non_chronological', $result->failureCodes());
    }

    #[Test]
    public function a_zero_duration_section_fails_hard(): void
    {
        $structure = ServiceStructure::fromSections([
            $this->section('welcome', 0.0, 0.0),
            $this->section('sermon', 500.0, 2200.0),
        ]);

        $result = $this->validator->validate($structure, $this->context());

        $this->assertContains('non_chronological', $result->failureCodes());
    }

    #[Test]
    public function timestamps_beyond_the_recording_fail_hard(): void
    {
        $structure = ServiceStructure::fromSections([
            $this->section('welcome', 0.0, 120.0),
            $this->section('sermon', 500.0, 2200.0),
            $this->section('song', 2210.0, 3000.0), // recording is 2430 s
        ]);

        $result = $this->validator->validate($structure, $this->context());

        $this->assertContains('timestamps_outside_recording', $result->failureCodes());
    }

    #[Test]
    public function coverage_below_the_floor_fails_hard(): void
    {
        // ~2300 s of speech; a lone welcome covers 5% of it.
        $structure = ServiceStructure::fromSections([
            $this->section('welcome', 0.0, 120.0),
        ]);

        $result = $this->validator->validate($structure, $this->context());

        $this->assertContains('insufficient_coverage', $result->failureCodes());
    }

    #[Test]
    public function coverage_measures_cue_overlap_not_raw_section_duration(): void
    {
        // All 2,000 s of speech happen in the first 2,000 s; the proposal is
        // one long section in the silent back half of the recording. Its raw
        // duration would satisfy the floor — its cue overlap is zero.
        $context = new ValidationContext(
            recordingDuration: 6000.0,
            speechDuration: 2000.0,
            cues: [
                ['start' => 0.0, 'end' => 1000.0, 'text' => 'First half of the service.'],
                ['start' => 1000.0, 'end' => 2000.0, 'text' => 'Second half of the service.'],
            ],
        );

        $structure = ServiceStructure::fromSections([
            $this->section('sermon', 3500.0, 5500.0),
        ]);

        $result = $this->validator->validate($structure, $context);

        $this->assertContains('insufficient_coverage', $result->failureCodes());

        // The same section placed over the actual speech passes the floor.
        $coveringStructure = ServiceStructure::fromSections([
            $this->section('sermon', 0.0, 2000.0),
        ]);

        $coveringResult = $this->validator->validate($coveringStructure, $context);

        $this->assertNotContains('insufficient_coverage', $coveringResult->failureCodes());
    }

    #[Test]
    public function overlapping_sections_count_the_speech_they_share_once(): void
    {
        // Two sections sharing 39 s — short of gross containment, so chronology
        // lets them through — cover 41 s of a 100 s cue, not the 80 s their
        // summed overlaps would claim.
        $context = new ValidationContext(
            recordingDuration: 100.0,
            speechDuration: 100.0,
            cues: [
                ['start' => 0.0, 'end' => 100.0, 'text' => 'One long stretch of speech.'],
            ],
        );

        $overlapping = ServiceStructure::fromSections([
            $this->section('welcome', 0.0, 40.0),
            $this->section('notices', 1.0, 41.0),
        ]);

        $this->assertContains('insufficient_coverage', $this->validator->validate($overlapping, $context)->failureCodes());

        $adjacent = ServiceStructure::fromSections([
            $this->section('welcome', 0.0, 40.0),
            $this->section('notices', 40.0, 80.0),
        ]);

        $this->assertNotContains('insufficient_coverage', $this->validator->validate($adjacent, $context)->failureCodes());
    }

    #[Test]
    public function two_sermons_fail_hard(): void
    {
        $structure = ServiceStructure::fromSections([
            $this->section('sermon', 0.0, 1000.0),
            $this->section('sermon', 1100.0, 2200.0),
        ]);

        $result = $this->validator->validate($structure, $this->context());

        $this->assertContains('multiple_sermons', $result->failureCodes());
    }

    #[Test]
    public function an_over_long_sermon_is_held_for_review_rather_than_rejected(): void
    {
        $context = new ValidationContext(recordingDuration: 6000.0, speechDuration: 4000.0);

        $structure = ServiceStructure::fromSections([
            $this->section('sermon', 0.0, 3000.0), // beyond 2700 s ceiling
            $this->section('song', 3100.0, 4200.0),
        ]);

        $result = $this->validator->validate($structure, $context);

        $sermon = $result->structure->sections[0];

        $this->assertNotContains('sermon_duration_out_of_bounds', $result->failureCodes());
        $this->assertContains(ServiceStructureValidator::FLAG_MACRO_SECTION, $sermon->reviewFlags);
        $this->assertTrue(SectionReviewFlagPolicy::requiresManualReview($sermon->type, $sermon->reviewFlags));
        $this->assertFalse(SermonAutoExtractionPolicy::reviewStatePermitsAutoExtraction(true, $sermon->reviewFlags));
    }

    #[Test]
    public function a_sermon_within_the_ceiling_is_not_flagged_as_over_long(): void
    {
        $structure = ServiceStructure::fromSections([
            $this->section('sermon', 0.0, 2700.0),
            $this->section('song', 2800.0, 3100.0),
        ]);

        $result = $this->validator->validate($structure, new ValidationContext(recordingDuration: 3200.0, speechDuration: 2700.0));

        $this->assertNotContains(ServiceStructureValidator::FLAG_MACRO_SECTION, $result->structure->sections[0]->reviewFlags);
    }

    #[Test]
    public function an_implausibly_short_sermon_fails_hard(): void
    {
        $structure = ServiceStructure::fromSections([
            $this->section('welcome', 0.0, 200.0),
            $this->section('sermon', 300.0, 400.0), // 100 s, below the 300 s minimum
            $this->section('song', 500.0, 2300.0),
        ]);

        $result = $this->validator->validate($structure, $this->context());

        $this->assertContains('sermon_duration_out_of_bounds', $result->failureCodes());
    }

    /**
     * 514's tape (stage C part 3, 11-29): reading 0–137 s, the sermon to 300 s, then no sound to the
     * end. Three draws said exactly that and the floor rejected them; the one it kept ran the sermon
     * through 1,900 s of silence. A sermon the recording cuts short is a partial recording, not a
     * mislabelled short talk. Checked through the ensemble's snapshot, which is how draws validate.
     */
    #[Test]
    public function a_short_sermon_after_which_the_recording_holds_no_sound_is_not_rejected(): void
    {
        $structure = ServiceStructure::fromSections([
            $this->section('bible_reading', 0.0, 137.28),
            $this->section('sermon', 137.84, 300.302),
        ]);

        $context = ServiceStructureDrawExecutor::contextFromSnapshot(ServiceStructureDrawExecutor::contextSnapshot(
            $this->tapeThatRunsOut(windowReason: 'window_holds_no_sound', cueAfterSermon: false),
        ));

        $this->assertNotContains('sermon_duration_out_of_bounds', $this->validator->validate($structure, $context)->failureCodes());
    }

    #[Test]
    #[TestWith(['window_holds_no_sound', true], 'more speech after the sermon')]
    #[TestWith(['transcription_failed', false], 'a tail that may hold sound nobody transcribed')]
    public function a_short_sermon_the_recording_does_not_cut_short_is_still_rejected(string $windowReason, bool $cueAfterSermon): void
    {
        $structure = ServiceStructure::fromSections([
            $this->section('bible_reading', 0.0, 137.28),
            $this->section('sermon', 137.84, 300.302),
        ]);

        $result = $this->validator->validate($structure, $this->tapeThatRunsOut($windowReason, $cueAfterSermon));

        $this->assertContains('sermon_duration_out_of_bounds', $result->failureCodes());
    }

    private function tapeThatRunsOut(string $windowReason, bool $cueAfterSermon): ValidationContext
    {
        $cues = [
            ['start' => 0.5, 'end' => 137.0, 'text' => 'A reading from 2 Corinthians.'],
            ['start' => 138.0, 'end' => 300.3, 'text' => 'This morning we turn to the passage we read.'],
        ];

        if ($cueAfterSermon) {
            $cues[] = ['start' => 305.0, 'end' => 309.0, 'text' => 'Let us pray.'];
        }

        return new ValidationContext(
            recordingDuration: 2198.47,
            speechDuration: 300.0,
            cues: $cues,
            unobservableWindows: [['start' => $cueAfterSermon ? 310.6 : 300.302, 'end' => 2198.47, 'reason' => $windowReason]],
        );
    }

    #[Test]
    public function a_missing_sermon_is_not_a_hard_failure(): void
    {
        $structure = ServiceStructure::fromSections([
            $this->section('welcome', 0.0, 400.0),
            $this->section('song', 400.0, 1200.0),
            $this->section('prayer', 1200.0, 2300.0),
        ]);

        $result = $this->validator->validate($structure, $this->context());

        $this->assertTrue($result->passed());
    }

    #[Test]
    public function an_unknown_oos_item_fails_hard(): void
    {
        $structure = ServiceStructure::fromSections([
            $this->section('welcome', 0.0, 400.0, oosItemId: 999),
            $this->section('sermon', 500.0, 2200.0),
        ]);

        $result = $this->validator->validate($structure, $this->context());

        $this->assertContains('unknown_oos_item', $result->failureCodes());
    }

    #[Test]
    public function a_duplicated_oos_item_fails_hard(): void
    {
        $structure = ServiceStructure::fromSections([
            $this->section('song', 0.0, 400.0, oosItemId: 2),
            $this->section('song', 500.0, 900.0, oosItemId: 2),
            $this->section('sermon', 1000.0, 2300.0),
        ]);

        $result = $this->validator->validate($structure, $this->context());

        $this->assertContains('duplicate_oos_item', $result->failureCodes());
    }

    /**
     * 974 (operator, 2026-10-14): the slide deck shown through the reading and the sermon is
     * one order-of-service item describing both sections. An item that is not a performed
     * piece may be shared; it is flagged on both sections, never a failure.
     */
    #[Test]
    public function an_other_item_two_sections_share_is_flagged_not_failed(): void
    {
        $structure = ServiceStructure::fromSections([
            $this->section('bible_reading', 0.0, 300.0, oosItemId: 5),
            $this->section('sermon', 300.0, 2300.0, oosItemId: 5),
        ]);

        $result = $this->validator->validate($structure, $this->context());

        $this->assertNotContains('duplicate_oos_item', $result->failureCodes());
        foreach ($result->structure->sections as $section) {
            $this->assertContains(ServiceStructureValidator::FLAG_OOS_SHARED_ITEM, $section->reviewFlags);
        }
    }

    /** A named reading claimed twice is still one item claimed by two sections. */
    #[Test]
    public function a_typed_item_two_sections_share_still_fails_hard(): void
    {
        $structure = ServiceStructure::fromSections([
            $this->section('bible_reading', 0.0, 300.0, oosItemId: 3),
            $this->section('bible_reading', 400.0, 600.0, oosItemId: 3),
            $this->section('sermon', 700.0, 2300.0),
        ]);

        $this->assertContains('duplicate_oos_item', $this->validator->validate($structure, $this->context())->failureCodes());
    }

    #[Test]
    public function a_type_incompatible_oos_item_fails_hard(): void
    {
        $structure = ServiceStructure::fromSections([
            $this->section('song', 0.0, 400.0, oosItemId: 4), // item 4 is a sermon
            $this->section('sermon', 500.0, 2200.0),
        ]);

        $result = $this->validator->validate($structure, $this->context());

        $this->assertContains('incompatible_oos_item', $result->failureCodes());
    }

    /**
     * The mirror of F15. An OoS item typed `other` may anchor any section, but
     * until 2026-09-05 an `other` *section* claiming a typed item failed the
     * whole run — six of the nine `incompatible_oos_item` failures on record
     * were exactly that, every one an `other` section over an OoS `song`. The
     * section makes no positive claim, so there is nothing to contradict.
     */
    #[Test]
    public function an_untyped_section_claiming_a_typed_oos_item_is_flagged_not_failed(): void
    {
        $structure = ServiceStructure::fromSections([
            $this->section('other', 0.0, 400.0, oosItemId: 2), // item 2 is a song
            $this->section('sermon', 500.0, 2200.0),
        ]);

        $result = $this->validator->validate($structure, $this->context());

        $this->assertNotContains('incompatible_oos_item', $result->failureCodes());
        $this->assertContains(
            ServiceStructureValidator::FLAG_OOS_TYPE_UNRESOLVED,
            $result->structure->sections[0]->reviewFlags,
        );
    }

    /**
     * Ruling D22: 954's "Report from Men's Event" is a talk, and the order of service lists it
     * as notices. Three of four draws said so and every one of them was discarded. A report is
     * listed the way notices are, so the two types are not a contradiction worth a run.
     */
    #[Test]
    public function a_talk_claiming_a_notices_item_is_flagged_not_failed(): void
    {
        $structure = ServiceStructure::fromSections([
            $this->section('short_talk', 0.0, 400.0, oosItemId: 6),
            $this->section('sermon', 500.0, 2200.0),
        ]);

        $result = $this->validator->validate($structure, $this->contextWithNotices());

        $this->assertNotContains('incompatible_oos_item', $result->failureCodes());
        $this->assertContains(ServiceStructureValidator::FLAG_OOS_TYPE_UNRESOLVED, $result->structure->sections[0]->reviewFlags);
        $this->assertSame(ServiceSectionType::ShortTalk, $result->structure->sections[0]->type);
    }

    /**
     * 1297's two draws anchoring a talk to "Matthew 6:1-18" anchored it to the wrong item.
     */
    #[Test]
    public function a_talk_claiming_a_reading_still_fails_hard(): void
    {
        $structure = ServiceStructure::fromSections([
            $this->section('short_talk', 0.0, 400.0, oosItemId: 3),
            $this->section('sermon', 500.0, 2200.0),
        ]);

        $this->assertContains('incompatible_oos_item', $this->validator->validate($structure, $this->contextWithNotices())->failureCodes());
    }

    #[Test]
    public function same_type_oos_items_claimed_out_of_planned_order_are_flagged_not_failed(): void
    {
        // Two songs claimed against inverted planned positions. This was a hard
        // failure on the premise that only a detector swap could produce it; the
        // 2023-08-20 corpus run showed the service leader reordering songs live
        // and the detector reading it correctly, so it is a review flag now.
        $structure = ServiceStructure::fromSections([
            $this->section('welcome', 0.0, 120.0, oosItemId: 1),
            $this->section('song', 120.0, 420.0, oosItemId: 6),
            $this->section('song', 420.0, 720.0, oosItemId: 2),
            $this->section('sermon', 720.0, 2300.0, oosItemId: 4),
        ]);

        $result = $this->validator->validate($structure, $this->contextWithSongBlock());

        $this->assertNotContains('out_of_order_oos_items', $result->failureCodes());
        $this->assertContains(
            ServiceStructureValidator::FLAG_OOS_SAME_TYPE_INVERSION,
            $result->structure->sections[2]->reviewFlags,
        );
    }

    #[Test]
    public function block_grouped_songs_interleaved_with_other_types_pass_with_a_soft_flag(): void
    {
        // OpenLP exports group songs into a block (positions 2 and 3 here), so
        // a service that interleaves a reading between them claims positions
        // 1, 2, 4, 3, 5 — a legitimate authoring style, not a detector swap.
        $structure = ServiceStructure::fromSections([
            $this->section('welcome', 0.0, 120.0, oosItemId: 1),
            $this->section('song', 120.0, 420.0, oosItemId: 2),
            $this->section('bible_reading', 420.0, 600.0, oosItemId: 3),
            $this->section('song', 600.0, 840.0, oosItemId: 6),
            $this->section('sermon', 840.0, 2430.0, oosItemId: 4),
        ]);

        $result = $this->validator->validate($structure, $this->contextWithSongBlock());

        $this->assertNotContains('out_of_order_oos_items', $result->failureCodes());
        $this->assertTrue($result->passed(), $result->failureSummary());
        $this->assertContains(
            ServiceStructureValidator::FLAG_OOS_CROSS_TYPE_INVERSION,
            $result->structure->sections[3]->reviewFlags
        );
        $this->assertSame([], $result->structure->sections[1]->reviewFlags, 'In-order claims are unflagged.');
        $this->assertSame([], $result->structure->sections[4]->reviewFlags);
    }

    #[Test]
    public function semantic_other_items_of_different_raw_types_claimed_out_of_printed_order_pass_with_a_soft_flag(): void
    {
        // The 2024-05-05 corpus run: a `custom` "Reading" slide (position 6)
        // anchored the opening Psalm and the `presentations` children's-talk
        // PowerPoint (position 3) followed it. Both map to semantic `other`,
        // but they were never a same-type block in the printed OoS, so the
        // hard out_of_order_oos_items rule must not fire — the inversion is a
        // cross-type one and earns only the soft review flag.
        $structure = ServiceStructure::fromSections([
            $this->section('welcome', 0.0, 120.0, oosItemId: 1),
            $this->section('bible_reading', 120.0, 300.0, oosItemId: 7),
            $this->section('childrens_talk', 300.0, 800.0, oosItemId: 8),
            $this->section('sermon', 800.0, 2200.0, oosItemId: 4),
        ]);

        $result = $this->validator->validate($structure, $this->contextWithSemanticOtherCollision());

        $this->assertTrue($result->passed());
        $this->assertNotContains('out_of_order_oos_items', $result->failureCodes());
        $this->assertContains(
            ServiceStructureValidator::FLAG_OOS_CROSS_TYPE_INVERSION,
            $result->structure->sections[2]->reviewFlags
        );
    }

    /**
     * Register S17: a service's slide decks and images are separate things (a notices loop,
     * a talk, the sermon), not one authored block, so their printed order says nothing about
     * the performed one. All 28 such inversions on 481 banked runs named the right item.
     */
    #[Test]
    #[DataProvider('separatelyAuthoredRawTypes')]
    public function separately_authored_items_claimed_out_of_printed_order_receive_only_a_soft_flag(string $rawType): void
    {
        $structure = ServiceStructure::fromSections([
            $this->section('welcome', 0.0, 120.0, oosItemId: 1),
            $this->section('other', 120.0, 300.0, oosItemId: 9),
            $this->section('childrens_talk', 300.0, 800.0, oosItemId: 8),
            $this->section('sermon', 800.0, 2200.0, oosItemId: 4),
        ]);
        $context = new ValidationContext(
            recordingDuration: 2430.0,
            speechDuration: 2300.0,
            oosItemTypes: [
                1 => ServiceSectionType::Welcome,
                4 => ServiceSectionType::Sermon,
                8 => ServiceSectionType::Other,
                9 => ServiceSectionType::Other,
            ],
            oosItemPositions: [1 => 1, 8 => 3, 4 => 5, 9 => 7],
            oosItemRawTypes: [8 => $rawType, 9 => $rawType],
        );

        $result = $this->validator->validate($structure, $context);

        $this->assertNotContains(
            ServiceStructureValidator::FLAG_OOS_SAME_TYPE_INVERSION,
            $result->structure->sections[2]->reviewFlags,
        );
        $this->assertContains(
            ServiceStructureValidator::FLAG_OOS_CROSS_TYPE_INVERSION,
            $result->structure->sections[2]->reviewFlags,
        );
    }

    /**
     * @return array<string, array{string}>
     */
    public static function separatelyAuthoredRawTypes(): array
    {
        return [
            'slide decks' => ['presentations'],
            'images' => ['images'],
            'custom slides' => ['custom'],
        ];
    }

    #[Test]
    public function custom_items_claimed_out_of_printed_order_receive_only_a_soft_flag(): void
    {
        $structure = ServiceStructure::fromSections([
            $this->section('welcome', 0.0, 120.0, oosItemId: 1),
            $this->section('prayer', 120.0, 420.0, oosItemId: 8),
            $this->section('sermon', 420.0, 2200.0, oosItemId: 7),
            $this->section('song', 2200.0, 2430.0, oosItemId: 2),
        ]);
        $context = new ValidationContext(
            recordingDuration: 2430.0,
            speechDuration: 2300.0,
            oosItemTypes: [
                1 => ServiceSectionType::Welcome,
                2 => ServiceSectionType::Song,
                7 => ServiceSectionType::Sermon,
                8 => ServiceSectionType::Prayer,
            ],
            oosItemPositions: [1 => 1, 2 => 2, 7 => 3, 8 => 6],
            oosItemRawTypes: [7 => 'custom', 8 => 'custom'],
        );

        $result = $this->validator->validate($structure, $context);

        $this->assertTrue($result->passed(), $result->failureSummary());
        $this->assertNotContains('out_of_order_oos_items', $result->failureCodes());
        $this->assertContains(
            ServiceStructureValidator::FLAG_OOS_CROSS_TYPE_INVERSION,
            $result->structure->sections[2]->reviewFlags,
        );
    }

    #[Test]
    public function items_claimed_in_planned_order_with_gaps_pass(): void
    {
        $structure = ServiceStructure::fromSections([
            $this->section('song', 0.0, 400.0, oosItemId: 2),
            $this->section('sermon', 500.0, 2200.0, oosItemId: 4),
        ]);

        $result = $this->validator->validate($structure, $this->context());

        $this->assertNotContains('out_of_order_oos_items', $result->failureCodes());
        $this->assertTrue($result->passed(), $result->failureSummary());
    }

    #[Test]
    public function a_generic_other_oos_item_may_anchor_any_section_type(): void
    {
        // Item 5 is semantic type "other" ("Andrew Talk.pptx") anchoring the sermon — F15.
        $structure = ServiceStructure::fromSections([
            $this->section('welcome', 0.0, 400.0, oosItemId: 1),
            $this->section('sermon', 500.0, 2200.0, oosItemId: 5),
        ]);

        $result = $this->validator->validate($structure, $this->context());

        $this->assertTrue($result->passed(), $result->failureSummary());
    }

    #[Test]
    public function low_confidence_sections_get_a_soft_flag(): void
    {
        $structure = ServiceStructure::fromSections([
            $this->section('welcome', 0.0, 400.0, confidence: 0.5),
            $this->section('sermon', 500.0, 2200.0, confidence: 0.95),
        ]);

        $result = $this->validator->validate($structure, $this->context());

        $this->assertTrue($result->passed());
        $this->assertContains(ServiceStructureValidator::FLAG_LOW_CONFIDENCE, $result->structure->sections[0]->reviewFlags);
        $this->assertSame([], $result->structure->sections[1]->reviewFlags);
    }

    #[Test]
    public function micro_sections_get_a_soft_flag(): void
    {
        $structure = ServiceStructure::fromSections([
            $this->section('other', 0.0, 10.0), // below 15 s
            $this->section('sermon', 500.0, 2200.0),
            $this->section('song', 2210.0, 2400.0),
        ]);

        $result = $this->validator->validate($structure, $this->context());

        $this->assertTrue($result->passed());
        $this->assertContains(ServiceStructureValidator::FLAG_MICRO_SECTION, $result->structure->sections[0]->reviewFlags);
    }

    /**
     * Section 1977, sermon 1043: 29.5 minutes claimed as one song on a 30-second
     * spoken announcement, scored 0.94, and previously flagged by nothing at all.
     */
    #[Test]
    public function a_song_longer_than_a_sung_item_can_plausibly_run_gets_a_soft_flag(): void
    {
        $structure = ServiceStructure::fromSections([
            $this->section('song', 0.0, 700.0, confidence: 0.94),
            $this->section('sermon', 700.0, 2400.0),
        ]);

        $result = $this->validator->validate($structure, $this->context());

        $this->assertTrue($result->passed());
        $this->assertContains(ServiceStructureValidator::FLAG_MACRO_SECTION, $result->structure->sections[0]->reviewFlags);
    }

    /**
     * High confidence must not suppress the flag: the detector's confidence
     * describes how it typed the section, not what underwrites the span.
     */
    #[Test]
    public function a_confident_over_long_song_is_still_flagged(): void
    {
        $structure = ServiceStructure::fromSections([
            $this->section('song', 0.0, 424.0, confidence: 0.97),
            $this->section('sermon', 500.0, 2200.0),
        ]);

        $result = $this->validator->validate($structure, $this->context());

        $flags = $result->structure->sections[0]->reviewFlags;

        $this->assertContains(ServiceStructureValidator::FLAG_MACRO_SECTION, $flags);
        $this->assertNotContains(ServiceStructureValidator::FLAG_LOW_CONFIDENCE, $flags);
    }

    /**
     * 1,049 of the corpus's 1,078 songs sit inside the ceiling; a six-minute
     * hymn is ordinary and must not be held.
     */
    #[Test]
    public function a_song_within_the_plausible_ceiling_is_not_flagged(): void
    {
        $structure = ServiceStructure::fromSections([
            $this->section('song', 100.0, 455.0),
            $this->section('sermon', 500.0, 2200.0),
        ]);

        $result = $this->validator->validate($structure, $this->context());

        $this->assertNotContains(ServiceStructureValidator::FLAG_MACRO_SECTION, $result->structure->sections[0]->reviewFlags);
    }

    /**
     * Only types with an established ceiling carry one. A sermon runs 26 minutes
     * on average and `other` is a catch-all, so neither may be held by length.
     */
    #[Test]
    public function types_without_a_plausible_ceiling_are_never_flagged_for_length(): void
    {
        $structure = ServiceStructure::fromSections([
            $this->section('other', 0.0, 700.0),
            $this->section('sermon', 700.0, 2400.0),
        ]);

        $result = $this->validator->validate($structure, $this->context());

        foreach ($result->structure->sections as $section) {
            $this->assertNotContains(ServiceStructureValidator::FLAG_MACRO_SECTION, $section->reviewFlags);
        }
    }

    #[Test]
    public function a_short_reading_at_the_end_of_the_service_is_flagged_as_a_possible_benediction(): void
    {
        $structure = ServiceStructure::fromSections([
            $this->section('bible_reading', 100.0, 300.0, oosItemId: 3),
            $this->section('sermon', 400.0, 2100.0, oosItemId: 4),
            $this->section('bible_reading', 2370.0, 2420.0), // 50 s, ends 10 s before the recording ends
        ]);

        $result = $this->validator->validate($structure, $this->context());

        $this->assertTrue($result->passed());
        $this->assertSame([], $result->structure->sections[0]->reviewFlags, 'The mid-service reading is untouched.');
        $this->assertContains(
            ServiceStructureValidator::FLAG_BENEDICTION_SUSPECT,
            $result->structure->sections[2]->reviewFlags
        );
    }

    /**
     * Run 1356's shape: a children's talk reads Psalm 150 and then finishes, and the detector
     * split the reading out and typed the talk's ending as a second talk.
     */
    #[Test]
    public function a_talk_resumed_after_a_reading_flags_both_talks(): void
    {
        $structure = ServiceStructure::fromSections([
            $this->section('welcome', 0.0, 200.0),
            $this->section('short_talk', 204.0, 449.0),
            $this->section('bible_reading', 449.0, 490.0),
            $this->section('short_talk', 490.0, 522.0),
            $this->section('song', 522.0, 700.0),
            $this->section('sermon', 700.0, 2400.0),
        ]);

        $sections = $this->validator->validate($structure, $this->context())->structure->sections;

        $this->assertContains(ServiceStructureValidator::FLAG_TALK_INTERRUPTED, $sections[1]->reviewFlags);
        $this->assertContains(ServiceStructureValidator::FLAG_TALK_INTERRUPTED, $sections[3]->reviewFlags);
        $this->assertNotContains(ServiceStructureValidator::FLAG_TALK_INTERRUPTED, $sections[2]->reviewFlags, 'The reading is what a reviewer would absorb, not what is in question.');
    }

    /**
     * Run 1117's shape: an Open Doors talk, a prayer for the persecuted church, then "Moving on"
     * into a separate talk. The pattern cannot tell this from a resumed talk, so it asks.
     */
    #[Test]
    public function a_talk_after_a_prayer_following_another_talk_is_flagged_too(): void
    {
        $structure = ServiceStructure::fromSections([
            $this->section('welcome', 0.0, 700.0),
            $this->section('short_talk', 713.0, 1242.0),
            $this->section('prayer', 1244.0, 1527.0),
            $this->section('short_talk', 1535.0, 1714.0),
            $this->section('sermon', 1714.0, 2400.0),
        ]);

        $sections = $this->validator->validate($structure, $this->context())->structure->sections;

        $this->assertContains(ServiceStructureValidator::FLAG_TALK_INTERRUPTED, $sections[1]->reviewFlags);
        $this->assertContains(ServiceStructureValidator::FLAG_TALK_INTERRUPTED, $sections[3]->reviewFlags);
    }

    #[Test]
    public function several_interruptions_in_a_row_still_join_the_two_talks(): void
    {
        $structure = ServiceStructure::fromSections([
            $this->section('short_talk', 0.0, 400.0),
            $this->section('bible_reading', 400.0, 480.0),
            $this->section('prayer', 480.0, 600.0),
            $this->section('short_talk', 600.0, 700.0),
            $this->section('sermon', 700.0, 2400.0),
        ]);

        $sections = $this->validator->validate($structure, $this->context())->structure->sections;

        $this->assertContains(ServiceStructureValidator::FLAG_TALK_INTERRUPTED, $sections[0]->reviewFlags);
        $this->assertContains(ServiceStructureValidator::FLAG_TALK_INTERRUPTED, $sections[3]->reviewFlags);
    }

    /**
     * @param  list<string>  $between
     */
    #[Test]
    #[TestWith([['song']], 'a song separates two talks')]
    #[TestWith([['bible_reading', 'song']], 'a song after the reading still separates them')]
    #[TestWith([['notices']], 'notices are not an interruption of a talk')]
    #[TestWith([[]], 'adjacent talks are a same-type merge, not an interruption')]
    public function talks_not_separated_by_only_readings_or_prayers_are_not_flagged(array $between): void
    {
        $sections = [$this->section('short_talk', 0.0, 400.0)];
        $cursor = 400.0;

        foreach ($between as $type) {
            $sections[] = $this->section($type, $cursor, $cursor + 100.0);
            $cursor += 100.0;
        }

        $sections[] = $this->section('short_talk', $cursor, $cursor + 200.0);
        $sections[] = $this->section('sermon', $cursor + 200.0, 2400.0);

        $result = $this->validator->validate(ServiceStructure::fromSections($sections), $this->context());

        foreach ($result->structure->sections as $section) {
            $this->assertNotContains(ServiceStructureValidator::FLAG_TALK_INTERRUPTED, $section->reviewFlags);
        }
    }

    #[Test]
    public function a_reading_between_a_talk_and_the_sermon_is_not_a_talk_interruption(): void
    {
        $structure = ServiceStructure::fromSections([
            $this->section('short_talk', 0.0, 400.0),
            $this->section('bible_reading', 400.0, 600.0),
            $this->section('sermon', 600.0, 2400.0),
        ]);

        foreach ($this->validator->validate($structure, $this->context())->structure->sections as $section) {
            $this->assertNotContains(ServiceStructureValidator::FLAG_TALK_INTERRUPTED, $section->reviewFlags);
        }
    }

    #[Test]
    public function reannotation_derives_the_talk_interruption_from_a_banked_structure(): void
    {
        $structure = ServiceStructure::fromSections([
            $this->section('short_talk', 0.0, 400.0),
            $this->section('bible_reading', 400.0, 480.0),
            $this->section('short_talk', 480.0, 540.0),
            $this->section('sermon', 540.0, 2400.0),
        ]);

        $sections = $this->validator->reannotate($structure, $this->context())->sections;

        $this->assertContains(ServiceStructureValidator::FLAG_TALK_INTERRUPTED, ServiceStructureValidator::REANNOTATED_FLAGS);
        $this->assertContains(ServiceStructureValidator::FLAG_TALK_INTERRUPTED, $sections[0]->reviewFlags);
        $this->assertContains(ServiceStructureValidator::FLAG_TALK_INTERRUPTED, $sections[2]->reviewFlags);
    }

    /**
     * Across 196 talks in the historic corpus the only two under a minute were "Children
     * dismissed" (14 s) and "Children come forward" (23 s); the shortest real talk in the
     * 2026-09-28 answer key is a 96 s testimony.
     */
    #[Test]
    #[TestWith([14.0], 'children dismissed')]
    #[TestWith([59.0], 'just under a minute')]
    public function a_talk_under_a_minute_is_flagged_as_a_fragment(float $seconds): void
    {
        $structure = ServiceStructure::fromSections([
            $this->section('welcome', 0.0, 400.0),
            $this->section('short_talk', 400.0, 400.0 + $seconds),
            $this->section('sermon', 400.0 + $seconds, 2400.0),
        ]);

        $sections = $this->validator->validate($structure, $this->context())->structure->sections;

        $this->assertContains(ServiceStructureValidator::FLAG_TALK_FRAGMENT, $sections[1]->reviewFlags);
    }

    #[Test]
    public function a_talk_of_a_minute_or_more_is_not_a_fragment(): void
    {
        $structure = ServiceStructure::fromSections([
            $this->section('welcome', 0.0, 400.0),
            $this->section('short_talk', 400.0, 460.0),
            $this->section('sermon', 460.0, 2400.0),
        ]);

        $sections = $this->validator->validate($structure, $this->context())->structure->sections;

        $this->assertNotContains(ServiceStructureValidator::FLAG_TALK_FRAGMENT, $sections[1]->reviewFlags);
    }

    #[Test]
    public function only_talks_are_checked_for_fragments(): void
    {
        $structure = ServiceStructure::fromSections([
            $this->section('welcome', 0.0, 30.0),
            $this->section('prayer', 30.0, 400.0),
            $this->section('sermon', 400.0, 2400.0),
        ]);

        foreach ($this->validator->validate($structure, $this->context())->structure->sections as $section) {
            $this->assertNotContains(ServiceStructureValidator::FLAG_TALK_FRAGMENT, $section->reviewFlags);
        }
    }

    #[Test]
    public function reannotation_derives_the_talk_fragment_from_a_banked_structure(): void
    {
        $structure = ServiceStructure::fromSections([
            $this->section('short_talk', 0.0, 23.0),
            $this->section('sermon', 23.0, 2400.0),
        ]);

        $sections = $this->validator->reannotate($structure, $this->context())->sections;

        $this->assertContains(ServiceStructureValidator::FLAG_TALK_FRAGMENT, ServiceStructureValidator::REANNOTATED_FLAGS);
        $this->assertContains(ServiceStructureValidator::FLAG_TALK_FRAGMENT, $sections[0]->reviewFlags);
    }

    #[Test]
    public function unmatched_oos_items_are_reported_softly(): void
    {
        $result = $this->validator->validate($this->cleanStructure(), $this->context());
        $this->assertSame([], $result->unmatchedOosItemIds);

        $structure = ServiceStructure::fromSections([
            $this->section('welcome', 0.0, 400.0, oosItemId: 1),
            $this->section('sermon', 500.0, 2200.0, oosItemId: 4),
        ]);

        $result = $this->validator->validate($structure, $this->context());

        $this->assertTrue($result->passed());
        $this->assertSame([2, 3, 5], $result->unmatchedOosItemIds);
    }

    /**
     * A structure that satisfies every rule against context(): chronological,
     * covering, one plausible sermon, every OoS item claimed compatibly.
     */
    private function cleanStructure(): ServiceStructure
    {
        return ServiceStructure::fromSections([
            $this->section('welcome', 0.0, 120.0, oosItemId: 1),
            $this->section('song', 120.0, 420.0, oosItemId: 2),
            $this->section('bible_reading', 420.0, 600.0, oosItemId: 3),
            $this->section('sermon', 600.0, 2200.0, oosItemId: 4),
            $this->section('prayer', 2200.0, 2430.0, oosItemId: 5),
        ]);
    }

    /**
     * 2430 s recording with 2300 s of speech; OoS items 1–5 in planned order
     * (5 is generic "other").
     */
    private function context(): ValidationContext
    {
        return new ValidationContext(
            recordingDuration: 2430.0,
            speechDuration: 2300.0,
            oosItemTypes: [
                1 => ServiceSectionType::Welcome,
                2 => ServiceSectionType::Song,
                3 => ServiceSectionType::BibleReading,
                4 => ServiceSectionType::Sermon,
                5 => ServiceSectionType::Other,
            ],
            oosItemPositions: [1 => 1, 2 => 2, 3 => 3, 4 => 4, 5 => 5],
        );
    }

    private function contextWithNotices(): ValidationContext
    {
        return new ValidationContext(
            recordingDuration: 2430.0,
            speechDuration: 2300.0,
            oosItemTypes: [3 => ServiceSectionType::BibleReading, 6 => ServiceSectionType::Notices],
            oosItemPositions: [3 => 1, 6 => 2],
        );
    }

    /**
     * Like context(), but with two songs authored as a block (positions 2 and
     * 3) ahead of the reading — the OpenLP grouped-by-type export shape.
     */
    private function contextWithSongBlock(): ValidationContext
    {
        return new ValidationContext(
            recordingDuration: 2430.0,
            speechDuration: 2300.0,
            oosItemTypes: [
                1 => ServiceSectionType::Welcome,
                2 => ServiceSectionType::Song,
                6 => ServiceSectionType::Song,
                3 => ServiceSectionType::BibleReading,
                4 => ServiceSectionType::Sermon,
            ],
            oosItemPositions: [1 => 1, 2 => 2, 6 => 3, 3 => 4, 4 => 5],
        );
    }

    /**
     * OoS items where two different raw OpenLP types (`custom` "Reading" at
     * position 6, `presentations` PowerPoints at positions 3 and 7) collapse
     * into the same semantic `other` bucket — the 2024-05-05 corpus shape.
     */
    private function contextWithSemanticOtherCollision(): ValidationContext
    {
        return new ValidationContext(
            recordingDuration: 2430.0,
            speechDuration: 2300.0,
            oosItemTypes: [
                1 => ServiceSectionType::Welcome,
                8 => ServiceSectionType::Other,
                4 => ServiceSectionType::Sermon,
                7 => ServiceSectionType::Other,
                9 => ServiceSectionType::Other,
            ],
            oosItemPositions: [1 => 1, 8 => 3, 4 => 5, 7 => 6, 9 => 7],
            oosItemRawTypes: [
                7 => 'custom',
                8 => 'presentations',
                9 => 'presentations',
            ],
        );
    }

    /**
     * Both pairs are the real 2026-08-26 defects, pinned verbatim: section 508
     * scored 0.980 and section 519 scored 1.000, and neither was flagged.
     */
    #[Test]
    public function a_song_section_named_differently_from_its_chapter_marker_is_flagged(): void
    {
        foreach ([
            ['How Lovely On The Mountains', 'Jesus Is Lord'],
            ['Almighty Lord Most High Draw Near', 'God of Glory'],
        ] as [$sectionTitle, $markerTitle]) {
            $result = $this->validator->validate(
                $this->structureWithSongMarker($sectionTitle, $markerTitle),
                $this->context(),
            );

            $this->assertSame(
                [ServiceStructureValidator::FLAG_SONG_TITLE_MARKER_MISMATCH],
                $this->songSectionFlags($result),
                "{$sectionTitle} vs {$markerTitle}",
            );
        }
    }

    #[Test]
    public function a_song_section_agreeing_with_its_chapter_marker_is_not_flagged(): void
    {
        $result = $this->validator->validate(
            $this->structureWithSongMarker('God Of Glory', 'God of Glory'),
            $this->context(),
        );

        $this->assertSame([], $this->songSectionFlags($result));
    }

    /**
     * The benign difference in the corpus: the catalogue carries a hymnbook
     * number the marker does not. Containment must treat that as agreement, or
     * the guard flags six correct sections for every real defect it finds.
     */
    #[Test]
    public function a_hymnbook_number_or_casing_difference_is_not_a_mismatch(): void
    {
        foreach ([
            ['Come And See #415', 'Come and See'],
            ['All Praise To Him', 'All Praise to Him'],
            ['What A Friend We Have In Jesus #614', 'What a Friend We Have in Jesus'],
        ] as [$sectionTitle, $markerTitle]) {
            $result = $this->validator->validate(
                $this->structureWithSongMarker($sectionTitle, $markerTitle),
                $this->context(),
            );

            $this->assertSame([], $this->songSectionFlags($result), "{$sectionTitle} vs {$markerTitle}");
        }
    }

    /**
     * Twelve of the fourteen sections this flag held on 2026-09-03 looked like this: a
     * correctly-detected song sitting inside a chapter marker that describes the slot rather
     * than naming the song. The flag was firing *because* the alignment was right.
     */
    #[Test]
    public function a_marker_that_names_no_song_is_never_a_mismatch(): void
    {
        foreach ([
            ['Only A Holy God', 'Opening worship'],
            ['God, we praise you', 'Opening hymn'],
            ['These Are The Facts', 'Closing song'],
            ['Glory be to God the Father', 'Congregational singing'],
            ['Bless the Lord, O my soul (10,000 Reasons)', 'Opening Songs'],
            ['My Heart Is Filled With Thankfulness', "Sermon: The Importance of Jesus' Burial"],
            ['We Have Heard a Joyful Sound', 'Colossians 1:13-23'],
        ] as [$sectionTitle, $markerTitle]) {
            $result = $this->validator->validate(
                $this->structureWithSongMarker($sectionTitle, $markerTitle),
                $this->context(),
            );

            $this->assertSame([], $this->songSectionFlags($result), "{$sectionTitle} vs {$markerTitle}");
        }
    }

    /**
     * The thirteenth: the marker names the song by its catalogued title and the section by
     * its opening line. Resolving both to the same catalogue row reads them as the agreement
     * they are, where no comparison of the two strings could.
     */
    #[Test]
    public function two_namings_of_one_catalogued_song_agree(): void
    {
        $result = $this->validator->validate(
            $this->structureWithSongMarker('Who has held the oceans in His hands', 'Behold Our God'),
            $this->context(),
        );

        $this->assertSame([], $this->songSectionFlags($result));
    }

    /**
     * The catalogue carries duplicates, so two different rows are not evidence of two
     * different songs. Reading the ids as a contradiction flagged a section whose marker
     * names precisely the hymn it found — the catalogue may prove agreement, never
     * disagreement.
     */
    #[Test]
    public function two_catalogue_rows_for_one_hymn_are_not_a_mismatch(): void
    {
        $result = $this->validator->validate(
            $this->structureWithSongMarker('My hope is built on nothing less', 'My Hope Is Built'),
            $this->context(),
        );

        $this->assertSame([], $this->songSectionFlags($result));
    }

    /**
     * The one live section that survives the gate, and the shape the flag exists for: two
     * markedly similar titles that are two different hymns.
     */
    #[Test]
    public function two_catalogued_songs_that_are_not_the_same_song_are_flagged(): void
    {
        $result = $this->validator->validate(
            $this->structureWithSongMarker('What a Friend We Have in Jesus', 'Who Can Cheer the Heart Like Jesus?'),
            $this->context(),
        );

        $this->assertSame(
            [ServiceStructureValidator::FLAG_SONG_TITLE_MARKER_MISMATCH],
            $this->songSectionFlags($result),
        );
    }

    #[Test]
    public function a_song_section_with_no_covering_marker_is_not_flagged(): void
    {
        $result = $this->validator->validate(
            $this->structureWithSongMarker('How Lovely On The Mountains', 'Jesus Is Lord', markerStart: 1800.0, markerEnd: 1900.0),
            $this->context(),
        );

        $this->assertSame([], $this->songSectionFlags($result));
    }

    #[Test]
    public function a_non_song_section_is_never_flagged_for_naming_its_marker_differently(): void
    {
        $structure = ServiceStructure::fromSections(
            [$this->section('prayer', 120.0, 420.0, oosItemId: 5)],
            chapterMarkers: [['title' => 'Opening prayer', 'start_time' => 120.0, 'end_time' => 420.0]],
        );

        $result = $this->validator->validate($structure, $this->context());

        $flags = $result->structure->sections[0]->reviewFlags;

        $this->assertNotContains(ServiceStructureValidator::FLAG_SONG_TITLE_MARKER_MISMATCH, $flags);
    }

    /**
     * Snapping moves section edges to silence after the markers are written, so
     * the two almost never share a boundary. Overlap, not equality, decides.
     */
    #[Test]
    public function a_marker_is_matched_by_overlap_not_by_exact_boundaries(): void
    {
        $result = $this->validator->validate(
            $this->structureWithSongMarker('How Lovely On The Mountains', 'Jesus Is Lord', markerStart: 118.4, markerEnd: 423.9),
            $this->context(),
        );

        $this->assertSame(
            [ServiceStructureValidator::FLAG_SONG_TITLE_MARKER_MISMATCH],
            $this->songSectionFlags($result),
        );
    }

    /**
     * A song section spanning two markers takes the one it overlaps most, not
     * the first one it touches.
     */
    #[Test]
    public function the_most_overlapping_marker_wins_when_a_section_spans_two(): void
    {
        $structure = ServiceStructure::fromSections(
            [$this->songSection('God Of Glory')],
            chapterMarkers: [
                ['title' => 'Call to worship', 'start_time' => 100.0, 'end_time' => 140.0],
                ['title' => 'God of Glory', 'start_time' => 140.0, 'end_time' => 420.0],
            ],
        );

        $result = $this->validator->validate($structure, $this->context());

        $this->assertSame([], $this->songSectionFlags($result));
    }

    /**
     * A concatenated historic recording is assembled from the fragments that
     * survive between the songs, which were excised for copyright — the
     * 2024-12-22 evening service is 10 fragments against 9 songs on record, and
     * 10 fragments have exactly 9 gaps. A song section there is necessarily wrong.
     */
    #[Test]
    public function song_sections_are_reclassified_on_a_recording_that_omits_songs(): void
    {
        $structure = ServiceStructure::fromSections([
            $this->section('bible_reading', 0.0, 120.0, oosItemId: 3),
            $this->songSection('O Come All You Faithful'),
        ]);

        $result = $this->validator->validate($structure, $this->songLessContext());

        $song = $result->structure->sections[1];

        $this->assertSame(ServiceSectionType::Other, $song->type);
        $this->assertNull($song->songTitle);
        $this->assertNull($song->oosItemId, 'a song section must not keep its claim on an OoS item');
    }

    #[Test]
    public function a_song_less_recording_keeps_the_window_it_reclassifies(): void
    {
        $structure = ServiceStructure::fromSections([$this->songSection('O Come All You Faithful')]);

        $result = $this->validator->validate($structure, $this->songLessContext());

        $this->assertCount(1, $result->structure->sections, 'the window is reclassified, never dropped');
        $this->assertSame(120.0, $result->structure->sections[0]->startTime);
        $this->assertSame(420.0, $result->structure->sections[0]->endTime);
    }

    /**
     * The 2026-08-26 defect: four song sections over the unhearable first
     * nineteen minutes of the carol service, anchored to carol items out of
     * printed order, failing hard on a sequence the audio cannot establish.
     */
    #[Test]
    public function reclassifying_songs_removes_the_out_of_order_failure_they_caused(): void
    {
        $context = new ValidationContext(
            recordingDuration: 2430.0,
            speechDuration: 2300.0,
            oosItemTypes: [7 => ServiceSectionType::Song, 8 => ServiceSectionType::Song],
            oosItemPositions: [7 => 2, 8 => 1],
            oosItemRawTypes: [7 => 'songs', 8 => 'songs'],
            recordingOmitsSongs: true,
        );

        $structure = ServiceStructure::fromSections([
            $this->section('song', 120.0, 300.0, oosItemId: 7),
            $this->section('song', 300.0, 480.0, oosItemId: 8),
        ]);

        $withSongs = $this->validator->validate(
            $structure,
            new ValidationContext(
                recordingDuration: 2430.0,
                speechDuration: 2300.0,
                oosItemTypes: [7 => ServiceSectionType::Song, 8 => ServiceSectionType::Song],
                oosItemPositions: [7 => 2, 8 => 1],
                oosItemRawTypes: [7 => 'songs', 8 => 'songs'],
            ),
        );

        // Dropping the songs the recording cannot contain also drops the claims
        // that could invert, so only the songs-present arm carries the flag.
        $this->assertContains(
            ServiceStructureValidator::FLAG_OOS_SAME_TYPE_INVERSION,
            $withSongs->structure->sections[1]->reviewFlags,
        );
        $this->assertSame([], $this->validator->validate($structure, $context)->structure->sections[0]->reviewFlags);
    }

    #[Test]
    public function a_normal_recording_keeps_its_song_sections(): void
    {
        $structure = ServiceStructure::fromSections([$this->songSection('O Come All You Faithful')]);

        $result = $this->validator->validate($structure, $this->context());

        $this->assertSame(ServiceSectionType::Song, $result->structure->sections[0]->type);
        $this->assertSame('O Come All You Faithful', $result->structure->sections[0]->songTitle);
    }

    private function songLessContext(): ValidationContext
    {
        return new ValidationContext(
            recordingDuration: 2430.0,
            speechDuration: 2300.0,
            oosItemTypes: [2 => ServiceSectionType::Song, 3 => ServiceSectionType::BibleReading],
            oosItemPositions: [2 => 2, 3 => 3],
            recordingOmitsSongs: true,
        );
    }

    private function structureWithSongMarker(
        string $sectionTitle,
        string $markerTitle,
        float $markerStart = 120.0,
        float $markerEnd = 420.0,
    ): ServiceStructure {
        return ServiceStructure::fromSections(
            [$this->songSection($sectionTitle)],
            chapterMarkers: [['title' => $markerTitle, 'start_time' => $markerStart, 'end_time' => $markerEnd]],
        );
    }

    private function songSection(string $songTitle): ServiceStructureSection
    {
        $section = ServiceStructureSection::fromArray([
            'type' => 'song',
            'start_time' => 120.0,
            'end_time' => 420.0,
            'confidence' => 0.98,
            'oos_item_id' => 2,
            'song_title' => $songTitle,
        ]);

        assert($section instanceof ServiceStructureSection);

        return $section;
    }

    /**
     * @return array<int, string>
     */
    private function songSectionFlags(ValidationResult $result): array
    {
        foreach ($result->structure->sections as $section) {
            if ($section->type === ServiceSectionType::Song) {
                return array_values(array_filter(
                    $section->reviewFlags,
                    static fn (string $flag): bool => $flag === ServiceStructureValidator::FLAG_SONG_TITLE_MARKER_MISMATCH,
                ));
            }
        }

        return [];
    }

    private function section(
        string $type,
        float $start,
        float $end,
        ?int $oosItemId = null,
        float $confidence = 0.95,
    ): ServiceStructureSection {
        $section = ServiceStructureSection::fromArray([
            'type' => $type,
            'start_time' => $start,
            'end_time' => $end,
            'confidence' => $confidence,
            'oos_item_id' => $oosItemId,
        ]);

        assert($section instanceof ServiceStructureSection);

        return $section;
    }
}
