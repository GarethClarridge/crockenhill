<?php

declare(strict_types=1);

namespace Tests\Feature\Console;

use App\Enums\ServiceSectionSongMatchType;
use App\Enums\ServiceSectionType;
use App\Models\ChurchService;
use App\Models\ChurchServiceItem;
use App\Models\MediaProcessingLog;
use App\Models\ServiceSection;
use App\Services\ChurchService\SectionReviewFlagRecalculator;
use App\Services\ChurchService\Structure\ServiceStructureValidator;
use App\Support\SongCatalogueTitlePolicy;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class RecomputeSectionReviewFlagsCommandTest extends TestCase
{
    use DatabaseTransactions;

    #[Test]
    public function distinct_current_links_withdraw_only_the_shared_item_flag(): void
    {
        $service = ChurchService::factory()->create();
        $run = MediaProcessingLog::factory()->livestream()->create(['church_service_id' => $service->id]);
        $items = ChurchServiceItem::factory()->count(2)->create(['church_service_id' => $service->id]);
        $shared = ServiceStructureValidator::FLAG_OOS_SHARED_ITEM;
        $sections = ServiceSection::factory()->count(2)->create([
            'media_processing_log_id' => $run->id, 'church_service_item_id' => $items[0]->id,
            'section_type' => ServiceSectionType::ShortTalk, 'needs_manual_review' => true,
            'metadata' => ['review_flags' => [$shared, 'structure_talk_fragment'], 'review_reason' => $shared],
        ]);
        $recalculator = app(SectionReviewFlagRecalculator::class);
        $this->assertSame([], $recalculator->updatesFor($sections[0]));
        $sections[1]->update(['church_service_item_id' => null]);
        $this->assertSame([], $recalculator->updatesFor($sections[0]));
        $sections[1]->update(['church_service_item_id' => $items[1]->id]);
        foreach ($sections as $section) {
            $section->forceFill($recalculator->updatesFor($section))->saveQuietly();
            $this->assertSame(['structure_talk_fragment'], $section->refresh()->metadata->reviewFlags);
            $this->assertTrue($section->needs_manual_review);
            $this->assertSame([], $recalculator->updatesFor($section));
        }
        $this->assertNull($service->refresh()->reviewed_canonical_revision);
        $this->assertSame(0, $service->sourceRecords()->count());
    }

    #[Test]
    public function it_is_a_dry_run_by_default(): void
    {
        [$service, $staleSection] = $this->serviceWithStaleFillerFlag();

        $this->artisan('services:recompute-section-review-flags')
            ->expectsOutputToContain('DRY RUN')
            ->assertSuccessful();

        $this->assertTrue($staleSection->fresh()->needs_manual_review);
        $this->assertTrue($service->fresh()->needs_review);
    }

    #[Test]
    public function it_clears_stale_flags_and_resyncs_the_service_on_execute(): void
    {
        [$service, $staleSection] = $this->serviceWithStaleFillerFlag();

        $this->artisan('services:recompute-section-review-flags', ['--execute' => true])
            ->assertSuccessful();

        $this->assertFalse($staleSection->fresh()->needs_manual_review);
        $this->assertFalse($service->fresh()->needs_review);
    }

    #[Test]
    public function it_clears_a_pure_stale_boolean_with_no_review_flags(): void
    {
        $service = ChurchService::factory()->create(['needs_review' => true]);
        $run = $this->livestreamRun($service);
        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id,
            'section_type' => ServiceSectionType::Song,
            'song_match_type' => ServiceSectionSongMatchType::Confirmed,
            'needs_manual_review' => true,
            'metadata' => ['review_flags' => []],
        ]);

        $this->artisan('services:recompute-section-review-flags', ['--execute' => true])
            ->assertSuccessful();

        $this->assertFalse($section->fresh()->needs_manual_review);
        $this->assertFalse($service->fresh()->needs_review);
    }

    #[Test]
    public function it_confirms_an_inferred_song_match_above_the_writeback_threshold(): void
    {
        $service = ChurchService::factory()->create(['needs_review' => false]);
        $run = $this->livestreamRun($service);
        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id,
            'section_type' => ServiceSectionType::Song,
            'song_match_type' => ServiceSectionSongMatchType::Inferred,
            'needs_manual_review' => false,
            'metadata' => [
                'review_flags' => [],
                'transcript_song_match' => ['confidence' => 0.95],
            ],
        ]);

        $this->artisan('services:recompute-section-review-flags', ['--execute' => true])
            ->assertSuccessful();

        $this->assertSame(ServiceSectionSongMatchType::Confirmed, $section->fresh()->song_match_type);
    }

    /**
     * A marker mismatch is why these sections were demoted in the first place —
     * they score at or near 1.0 — so re-deriving from confidence alone promoted
     * exactly the rows the flag exists to hold back. Measured against the live
     * corpus, 13 of 14 pending promotions were this case.
     */
    #[Test]
    public function it_leaves_a_marker_mismatched_song_match_inferred_however_confident(): void
    {
        $service = ChurchService::factory()->create(['needs_review' => false]);
        $run = $this->livestreamRun($service);
        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id,
            'section_type' => ServiceSectionType::Song,
            'song_match_type' => ServiceSectionSongMatchType::Inferred,
            'needs_manual_review' => true,
            'metadata' => [
                'review_flags' => [ServiceStructureValidator::FLAG_SONG_TITLE_MARKER_MISMATCH],
                'transcript_song_match' => ['confidence' => 1.0],
            ],
        ]);

        $this->artisan('services:recompute-section-review-flags', ['--execute' => true])
            ->assertSuccessful();

        $this->assertSame(ServiceSectionSongMatchType::Inferred, $section->fresh()->song_match_type);
    }

    #[Test]
    public function it_leaves_a_suspect_transcript_song_match_inferred_until_independently_confirmed(): void
    {
        $service = ChurchService::factory()->create(['needs_review' => false]);
        $run = $this->livestreamRun($service);
        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id,
            'section_type' => ServiceSectionType::Song,
            'song_match_type' => ServiceSectionSongMatchType::Inferred,
            'needs_manual_review' => true,
            'metadata' => [
                'review_flags' => [SongCatalogueTitlePolicy::FLAG_IDENTITY_UNVERIFIED_FROM_SUSPECT_TRANSCRIPT],
                'transcript_song_match' => ['confidence' => 1.0],
            ],
        ]);

        $this->artisan('services:recompute-section-review-flags', ['--execute' => true])
            ->assertSuccessful();

        $this->assertSame(ServiceSectionSongMatchType::Inferred, $section->fresh()->song_match_type);
        $this->assertTrue($section->fresh()->needs_manual_review);
    }

    #[Test]
    public function it_strips_a_stale_service_level_structure_trigger_when_no_section_needs_review(): void
    {
        $service = ChurchService::factory()->create([
            'needs_review' => true,
            'import_metadata' => ['review_triggers' => ['oos_structure_mismatch']],
        ]);
        $run = $this->livestreamRun($service);
        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id,
            'section_type' => ServiceSectionType::Notices,
            'needs_manual_review' => true,
            'metadata' => ['review_flags' => ['oos_structure_mismatch']],
        ]);

        $this->artisan('services:recompute-section-review-flags', ['--execute' => true])
            ->assertSuccessful();

        $this->assertFalse($section->fresh()->needs_manual_review);
        $this->assertFalse($service->fresh()->needs_review);
        $this->assertEmpty($service->fresh()->import_metadata?->reviewTriggers ?? []);
    }

    #[Test]
    public function it_clears_orphan_service_triggers_that_no_allow_list_would_match(): void
    {
        // The two orphan triggers have no live producer, so a strip allow-list can
        // never match them — only a full recompute from live sections clears them.
        $service = ChurchService::factory()->create([
            'needs_review' => true,
            'import_metadata' => [
                'review_triggers' => ['ambiguous_sermon_detection', 'unmatched_song_sections'],
                'confidence_score' => 1,
            ],
        ]);
        $run = $this->livestreamRun($service);
        ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id,
            'section_type' => ServiceSectionType::Song,
            'song_match_type' => ServiceSectionSongMatchType::Confirmed,
            'needs_manual_review' => false,
            'metadata' => ['review_flags' => []],
        ]);

        $this->artisan('services:recompute-section-review-flags', ['--execute' => true])
            ->assertSuccessful();

        $service->refresh();
        $this->assertFalse($service->needs_review);
        $this->assertEmpty($service->import_metadata?->reviewTriggers ?? []);
    }

    #[Test]
    public function it_ignores_a_flagged_section_on_a_superseded_run(): void
    {
        // The phantom: a flagged section survives on a superseded run; the winning
        // run is clean, so the service should recompute to not-needing-review.
        $service = ChurchService::factory()->create([
            'needs_review' => true,
            'import_metadata' => ['review_triggers' => ['manual_review_sections'], 'confidence_score' => 1],
        ]);

        $supersededRun = MediaProcessingLog::factory()->livestream()->create([
            'church_service_id' => $service->id,
            'superseded_at' => now(),
        ]);
        ServiceSection::factory()->create([
            'media_processing_log_id' => $supersededRun->id,
            'section_type' => ServiceSectionType::Sermon,
            'needs_manual_review' => true,
            'metadata' => ['review_flags' => ['structure_low_confidence']],
        ]);

        $winningRun = $this->livestreamRun($service);
        ServiceSection::factory()->create([
            'media_processing_log_id' => $winningRun->id,
            'section_type' => ServiceSectionType::Song,
            'song_match_type' => ServiceSectionSongMatchType::Confirmed,
            'needs_manual_review' => false,
            'metadata' => ['review_flags' => []],
        ]);

        $this->artisan('services:recompute-section-review-flags', ['--execute' => true])
            ->assertSuccessful();

        $service->refresh();
        $this->assertFalse($service->needs_review);
        $this->assertEmpty($service->import_metadata?->reviewTriggers ?? []);
    }

    #[Test]
    public function it_leaves_a_genuinely_actionable_section_flagged(): void
    {
        $service = ChurchService::factory()->create(['needs_review' => true]);
        $run = $this->livestreamRun($service);
        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id,
            'section_type' => ServiceSectionType::Sermon,
            'needs_manual_review' => true,
            'metadata' => ['review_flags' => ['structure_low_confidence']],
        ]);

        $this->artisan('services:recompute-section-review-flags', ['--execute' => true])
            ->assertSuccessful();

        $this->assertTrue($section->fresh()->needs_manual_review);
        $this->assertTrue($service->fresh()->needs_review);
    }

    #[Test]
    public function it_can_be_scoped_to_specific_services(): void
    {
        [$target, $targetSection] = $this->serviceWithStaleFillerFlag();
        [$other, $otherSection] = $this->serviceWithStaleFillerFlag();

        $this->artisan('services:recompute-section-review-flags', [
            '--execute' => true,
            '--service' => [$target->id],
        ])->assertSuccessful();

        $this->assertFalse($targetSection->fresh()->needs_manual_review);
        $this->assertTrue($otherSection->fresh()->needs_manual_review);
    }

    #[Test]
    public function it_reclassifies_a_speech_detected_unmatched_song_as_other(): void
    {
        $service = ChurchService::factory()->create(['needs_review' => true]);
        $run = $this->livestreamRun($service);
        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id,
            'section_type' => ServiceSectionType::Song,
            'song_match_type' => ServiceSectionSongMatchType::Unmatched,
            'needs_manual_review' => true,
            'metadata' => [
                'detected_segment_class' => 'speech',
                'review_flags' => ['unmatched_song_section'],
                'review_reason' => 'unmatched_song_section',
            ],
        ]);

        $this->artisan('services:recompute-section-review-flags', ['--execute' => true])
            ->assertSuccessful();

        $fresh = $section->fresh();
        $this->assertSame(ServiceSectionType::Other, $fresh->section_type);
        $this->assertNull($fresh->song_match_type);
        $this->assertFalse($fresh->needs_manual_review);
        $this->assertNotContains('unmatched_song_section', $fresh->metadata?->toArray()['review_flags'] ?? []);
        $this->assertFalse($service->fresh()->needs_review);
    }

    /**
     * The retype originally stripped only `unmatched_song_section`, so a section
     * it moved to `other` kept `song_alignment_inferred` — a question about
     * alignment to a printed *song* item, on a row that is no longer a song.
     * Sections #123 and #220 are the live pair; the policy reads that residue as
     * review-worthy, so the two reconciliation passes disagreed about rows a
     * retype had deliberately quietened.
     */
    #[Test]
    public function it_strips_song_alignment_residue_from_a_retyped_section_without_reopening_review(): void
    {
        $service = ChurchService::factory()->create(['needs_review' => false]);
        $run = $this->livestreamRun($service);
        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id,
            'section_type' => ServiceSectionType::Other,
            'song_match_type' => null,
            'needs_manual_review' => false,
            'metadata' => [
                'review_flags' => ['song_alignment_inferred'],
                'review_reason' => 'song_alignment_inferred',
            ],
        ]);

        $this->artisan('services:recompute-section-review-flags', ['--execute' => true])
            ->assertSuccessful();

        $fresh = $section->fresh();
        $metadata = $fresh->metadata?->toArray() ?? [];

        self::assertSame([], $metadata['review_flags']);
        self::assertArrayNotHasKey('review_reason', $metadata);
        // The point of the fix: the residue goes, review does not come back.
        self::assertFalse($fresh->needs_manual_review);
    }

    /**
     * Section #46 is the live case: typed `other`, yet held in the queue by
     * "this song never matched a song".
     */
    #[Test]
    public function it_releases_a_retyped_section_held_in_review_by_a_song_alignment_flag(): void
    {
        $service = ChurchService::factory()->create(['needs_review' => true]);
        $run = $this->livestreamRun($service);
        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id,
            'section_type' => ServiceSectionType::Other,
            'needs_manual_review' => true,
            'metadata' => ['review_flags' => ['unmatched_song_section']],
        ]);

        $this->artisan('services:recompute-section-review-flags', ['--execute' => true])
            ->assertSuccessful();

        $fresh = $section->fresh();
        self::assertFalse($fresh->needs_manual_review);
        self::assertSame([], $fresh->metadata?->toArray()['review_flags'] ?? null);
    }

    /**
     * Stripping is scoped to the song-alignment set, not a licence to quieten a
     * row: a flag that stands on its own terms must survive the strip and keep
     * the section in review.
     */
    #[Test]
    public function it_keeps_a_retyped_section_flagged_when_another_reason_survives_the_strip(): void
    {
        $service = ChurchService::factory()->create(['needs_review' => true]);
        $run = $this->livestreamRun($service);
        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id,
            'section_type' => ServiceSectionType::Sermon,
            'needs_manual_review' => true,
            'metadata' => [
                'review_flags' => [
                    'song_alignment_inferred',
                    ServiceStructureValidator::FLAG_SERMON_BOUNDARY_MATERIAL_RISK,
                ],
            ],
        ]);

        $this->artisan('services:recompute-section-review-flags', ['--execute' => true])
            ->assertSuccessful();

        $fresh = $section->fresh();
        $flags = $fresh->metadata?->toArray()['review_flags'] ?? [];

        self::assertNotContains('song_alignment_inferred', $flags);
        self::assertContains(ServiceStructureValidator::FLAG_SERMON_BOUNDARY_MATERIAL_RISK, $flags);
        self::assertTrue($fresh->needs_manual_review);
    }

    /**
     * @return array{0: ChurchService, 1: ServiceSection}
     */
    private function serviceWithStaleFillerFlag(): array
    {
        $service = ChurchService::factory()->create(['needs_review' => true]);
        $run = $this->livestreamRun($service);
        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id,
            'section_type' => ServiceSectionType::Notices,
            'needs_manual_review' => true,
            'metadata' => ['review_flags' => ['oos_structure_mismatch']],
        ]);

        return [$service, $section];
    }

    /**
     * D5 retargeted `structure_missing_preached_reading`, so the eight sermons
     * it had already stopped have to come back down without re-running the LLM
     * pipeline. Six of them named their own passage.
     */
    #[Test]
    public function it_clears_a_missing_preached_reading_on_a_sermon_that_names_its_passage(): void
    {
        $service = ChurchService::factory()->create(['needs_review' => true]);
        $run = $this->livestreamRun($service);
        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id,
            'section_type' => ServiceSectionType::Sermon,
            'needs_manual_review' => true,
            'metadata' => [
                'review_flags' => [ServiceStructureValidator::FLAG_MISSING_PREACHED_READING],
                'sermon_reference' => 'Malachi 3:13-18',
            ],
        ]);

        $this->artisan('services:recompute-section-review-flags', ['--execute' => true])
            ->assertSuccessful();

        $this->assertFalse($section->fresh()->needs_manual_review);
        $this->assertFalse($service->fresh()->needs_review);
    }

    #[Test]
    public function it_keeps_a_missing_preached_reading_on_a_sermon_with_no_passage(): void
    {
        $service = ChurchService::factory()->create(['needs_review' => true]);
        $run = $this->livestreamRun($service);
        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id,
            'section_type' => ServiceSectionType::Sermon,
            'needs_manual_review' => true,
            'metadata' => [
                'review_flags' => [ServiceStructureValidator::FLAG_MISSING_PREACHED_READING],
                'sermon_reference' => null,
            ],
        ]);

        $this->artisan('services:recompute-section-review-flags', ['--execute' => true])
            ->assertSuccessful();

        $this->assertTrue($section->fresh()->needs_manual_review);
        $this->assertTrue($service->fresh()->needs_review);
    }

    /**
     * The publication review holds a song without a flag, so the flags alone read it as
     * "no flags, no hold". 35 of the 98 such holds on 10-25 would have been cleared, and
     * `service:demote-held-publications` would then never take a doubted clip down.
     */
    #[Test]
    public function it_keeps_a_song_held_by_its_publication_review(): void
    {
        $section = $this->songHeldForPublicationReview();

        $this->artisan('services:recompute-section-review-flags', ['--execute' => true])
            ->assertSuccessful();

        $this->assertTrue($section->fresh()->needs_manual_review);
    }

    #[Test]
    public function it_clears_a_publication_hold_the_operator_confirmed_after_it_was_decided(): void
    {
        $section = $this->songHeldForPublicationReview([
            'manual_review' => ['confirmed_at' => '2026-10-20T09:00:00+00:00'],
        ]);

        $this->artisan('services:recompute-section-review-flags', ['--execute' => true])
            ->assertSuccessful();

        $this->assertFalse($section->fresh()->needs_manual_review);
    }

    #[Test]
    public function it_clears_a_publication_hold_on_a_clip_approved_after_it_was_decided(): void
    {
        $section = $this->songHeldForPublicationReview([
            'publication' => ['approved_at' => '2026-10-20T09:00:00+00:00'],
        ]);

        $this->artisan('services:recompute-section-review-flags', ['--execute' => true])
            ->assertSuccessful();

        $this->assertFalse($section->fresh()->needs_manual_review);
    }

    #[Test]
    public function it_keeps_a_publication_hold_decided_after_the_operator_last_answered(): void
    {
        $section = $this->songHeldForPublicationReview([
            'manual_review' => ['confirmed_at' => '2026-10-10T09:00:00+00:00'],
        ]);

        $this->artisan('services:recompute-section-review-flags', ['--execute' => true])
            ->assertSuccessful();

        $this->assertTrue($section->fresh()->needs_manual_review);
    }

    /**
     * A song awaiting approval is held by its status; the backfill leaves its boolean
     * alone, and so must this — the guard keeps holds, it never raises them.
     */
    #[Test]
    public function it_does_not_raise_a_hold_from_publication_review_reasons(): void
    {
        $section = $this->songHeldForPublicationReview(needsManualReview: false);

        $this->artisan('services:recompute-section-review-flags', ['--execute' => true])
            ->assertSuccessful();

        $this->assertFalse($section->fresh()->needs_manual_review);
    }

    #[Test]
    public function it_does_not_keep_a_hold_on_a_section_that_is_no_longer_a_song(): void
    {
        $section = $this->songHeldForPublicationReview();
        $section->forceFill(['section_type' => ServiceSectionType::Notices, 'song_match_type' => null])->save();

        $this->artisan('services:recompute-section-review-flags', ['--execute' => true])
            ->assertSuccessful();

        $this->assertFalse($section->fresh()->needs_manual_review);
    }

    #[Test]
    public function it_confirms_a_stored_suspect_transcript_match_the_plan_and_the_slides_name(): void
    {
        $section = $this->inferredSong([
            'review_flags' => [SongCatalogueTitlePolicy::FLAG_IDENTITY_UNVERIFIED_FROM_SUSPECT_TRANSCRIPT],
            'transcript_song_match' => ['confidence' => 1.0],
            'identity_sources' => ['heard', 'planned', 'projected'],
        ]);

        $this->artisan('services:recompute-section-review-flags', ['--execute' => true])
            ->assertSuccessful();

        $section->refresh();
        $this->assertSame(ServiceSectionSongMatchType::Confirmed, $section->song_match_type);
        $this->assertSame([], $section->metadata['review_flags']);
        $this->assertFalse($section->needs_manual_review);
    }

    #[Test]
    public function it_keeps_a_stored_suspect_transcript_match_only_the_plan_and_the_damaged_words_name(): void
    {
        $section = $this->inferredSong([
            'review_flags' => [SongCatalogueTitlePolicy::FLAG_IDENTITY_UNVERIFIED_FROM_SUSPECT_TRANSCRIPT],
            'transcript_song_match' => ['confidence' => 1.0],
            'identity_sources' => ['heard', 'sung', 'planned'],
        ]);

        $this->artisan('services:recompute-section-review-flags', ['--execute' => true])
            ->assertSuccessful();

        $section->refresh();
        $this->assertSame(ServiceSectionSongMatchType::Inferred, $section->song_match_type);
        $this->assertSame([SongCatalogueTitlePolicy::FLAG_IDENTITY_UNVERIFIED_FROM_SUSPECT_TRANSCRIPT], $section->metadata['review_flags']);
        $this->assertTrue($section->needs_manual_review);
    }

    #[Test]
    public function it_confirms_a_stored_below_floor_match_the_slides_and_another_source_agree_on(): void
    {
        $section = $this->inferredSong([
            'review_flags' => [],
            'transcript_song_match' => ['confidence' => 0.62],
            'identity_sources' => ['heard', 'sung', 'projected'],
        ]);

        $this->artisan('services:recompute-section-review-flags', ['--execute' => true])
            ->assertSuccessful();

        $this->assertSame(ServiceSectionSongMatchType::Confirmed, $section->fresh()->song_match_type);
    }

    #[Test]
    public function it_stops_asking_about_a_stored_out_of_order_song_the_slides_identify(): void
    {
        $section = $this->inferredSong([
            'review_flags' => [ServiceStructureValidator::FLAG_OOS_SAME_TYPE_INVERSION],
            'identity_sources' => ['heard', 'projected', 'planned'],
        ]);
        $section->forceFill(['song_match_type' => ServiceSectionSongMatchType::Confirmed])->save();

        $this->artisan('services:recompute-section-review-flags', ['--execute' => true])->assertSuccessful();

        $section->refresh();
        $this->assertSame([], $section->metadata['review_flags']);
        $this->assertFalse($section->needs_manual_review);
    }

    #[Test]
    public function it_keeps_asking_about_an_unconfirmed_out_of_order_song(): void
    {
        $section = $this->inferredSong([
            'review_flags' => [ServiceStructureValidator::FLAG_OOS_SAME_TYPE_INVERSION],
            'identity_sources' => ['sung'],
        ]);

        $this->artisan('services:recompute-section-review-flags', ['--execute' => true])->assertSuccessful();

        $this->assertContains(ServiceStructureValidator::FLAG_OOS_SAME_TYPE_INVERSION, $section->fresh()->metadata['review_flags']);
        $this->assertTrue($section->fresh()->needs_manual_review);
    }

    #[Test]
    public function it_stops_asking_about_a_stored_birthday_song(): void
    {
        $service = ChurchService::factory()->create(['needs_review' => true]);
        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $this->livestreamRun($service)->id,
            'section_type' => ServiceSectionType::Song,
            'song_match_type' => ServiceSectionSongMatchType::Unmatched,
            'title' => 'Happy birthday',
            'needs_manual_review' => true,
            'metadata' => ['review_flags' => ['unmatched_song_section'], 'review_reason' => 'unmatched_song_section'],
        ]);

        $this->artisan('services:recompute-section-review-flags', ['--execute' => true])
            ->assertSuccessful();

        $section->refresh();
        $this->assertNull($section->song_match_type);
        $this->assertFalse($section->needs_manual_review);
        $this->assertTrue($section->isBirthdaySong());
        $this->assertArrayNotHasKey('review_reason', $section->metadata->toArray());
        $this->assertFalse($service->fresh()->needs_review);
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    private function inferredSong(array $metadata): ServiceSection
    {
        $service = ChurchService::factory()->create(['needs_review' => false]);

        return ServiceSection::factory()->create([
            'media_processing_log_id' => $this->livestreamRun($service)->id,
            'section_type' => ServiceSectionType::Song,
            'song_match_type' => ServiceSectionSongMatchType::Inferred,
            'needs_manual_review' => $metadata['review_flags'] !== [],
            'metadata' => $metadata,
        ]);
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    private function songHeldForPublicationReview(array $metadata = [], bool $needsManualReview = true): ServiceSection
    {
        $service = ChurchService::factory()->create(['needs_review' => $needsManualReview]);

        return ServiceSection::factory()->create([
            'media_processing_log_id' => $this->livestreamRun($service)->id,
            'section_type' => ServiceSectionType::Song,
            'song_match_type' => ServiceSectionSongMatchType::Confirmed,
            'needs_manual_review' => $needsManualReview,
            'metadata' => [
                'review_flags' => [],
                'song_publication_review' => [
                    'reasons' => [['kind' => 'song_boundary_end_unsupported', 'detail' => 'The clip ends mid-verse.']],
                    'decided_at' => '2026-10-17T12:00:00.000000Z',
                ],
                ...$metadata,
            ],
        ]);
    }

    private function livestreamRun(ChurchService $service): MediaProcessingLog
    {
        return MediaProcessingLog::factory()->livestream()->create([
            'church_service_id' => $service->id,
        ]);
    }
}
