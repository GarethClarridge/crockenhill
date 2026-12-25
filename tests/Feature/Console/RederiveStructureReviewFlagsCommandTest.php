<?php

declare(strict_types=1);

namespace Tests\Feature\Console;

use App\Actions\HoldSectionForContentReview;
use App\Enums\ServiceSectionSongMatchType;
use App\Enums\ServiceSectionType;
use App\Models\ChurchService;
use App\Models\MediaProcessingLog;
use App\Models\ServiceSection;
use App\Models\Song;
use App\Services\ChurchService\Structure\ServiceStructureValidator;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class RederiveStructureReviewFlagsCommandTest extends TestCase
{
    use DatabaseTransactions;

    /**
     * The class the marker-mismatch flag was mostly holding: a correctly-detected song
     * inside a chapter marker that labels the slot rather than naming the song.
     */
    #[Test]
    public function it_withdraws_a_flag_the_current_rules_would_not_raise(): void
    {
        [$service, $section] = $this->runWithMarkerMismatch('Only A Holy God', 'Opening worship');

        $this->artisan('services:rederive-structure-review-flags', ['--execute' => true])
            ->assertSuccessful();

        $section->refresh();

        $this->assertSame([], $section->metadata?->reviewFlags);
        $this->assertFalse($section->needs_manual_review);
        $this->assertFalse($service->fresh()->needs_review);
    }

    #[Test]
    public function it_is_a_dry_run_by_default(): void
    {
        [, $section] = $this->runWithMarkerMismatch('Only A Holy God', 'Opening worship');

        $this->artisan('services:rederive-structure-review-flags')
            ->expectsOutputToContain('DRY RUN')
            ->assertSuccessful();

        $this->assertTrue($section->fresh()->needs_manual_review);
    }

    /**
     * A real disagreement — two catalogued hymns — survives the pass untouched.
     */
    #[Test]
    public function it_keeps_a_flag_the_current_rules_still_raise(): void
    {
        Song::factory()->create(['title' => 'What A Friend We Have In Jesus', 'canonical_key' => 'what a friend we have in jesus']);
        Song::factory()->create(['title' => 'Who Can Cheer The Heart Like Jesus', 'canonical_key' => 'who can cheer the heart like jesus']);

        [, $section] = $this->runWithMarkerMismatch(
            'What a Friend We Have in Jesus',
            'Who Can Cheer the Heart Like Jesus?',
        );

        $this->artisan('services:rederive-structure-review-flags', ['--execute' => true])
            ->assertSuccessful();

        $section->refresh();

        $this->assertSame(
            [ServiceStructureValidator::FLAG_SONG_TITLE_MARKER_MISMATCH],
            $section->metadata?->reviewFlags,
        );
        $this->assertTrue($section->needs_manual_review);
    }

    /**
     * The pass re-derives only what the banked structure can answer for. A flag another
     * stage owns is carried across untouched even when it is the only thing holding the
     * section — withdrawing it would be asserting an answer this pass has no evidence for.
     */
    #[Test]
    public function it_leaves_flags_it_does_not_own_alone(): void
    {
        [, $section] = $this->runWithMarkerMismatch(
            'Only A Holy God',
            'Opening worship',
            extraFlags: ['talk_speaker_review'],
        );

        $this->artisan('services:rederive-structure-review-flags', ['--execute' => true])
            ->assertSuccessful();

        $section->refresh();

        $this->assertSame(['talk_speaker_review'], $section->metadata?->reviewFlags);
        $this->assertTrue($section->needs_manual_review);
    }

    /**
     * An operator's content hold is the case where "a flag another stage owns" matters
     * most: nothing in the banked structure can see the defect it records.
     */
    #[Test]
    public function it_keeps_an_operator_content_hold(): void
    {
        [, $section] = $this->runWithMarkerMismatch(
            'Only A Holy God',
            'Opening worship',
            extraFlags: [HoldSectionForContentReview::FLAG],
        );

        $this->artisan('services:rederive-structure-review-flags', ['--execute' => true])
            ->assertSuccessful();

        $section->refresh();

        $this->assertSame([HoldSectionForContentReview::FLAG], $section->metadata?->reviewFlags);
        $this->assertTrue($section->needs_manual_review);
    }

    /**
     * The banked structure describes the rows it wrote. When it no longer does, something
     * else has edited the run and the pass must say so rather than re-derive against a
     * structure that is not this run's reading any more.
     */
    #[Test]
    public function it_skips_a_run_whose_sections_no_longer_match_its_structure(): void
    {
        [, $section] = $this->runWithMarkerMismatch('Only A Holy God', 'Opening worship');

        $section->forceFill(['start_time' => 900.0, 'end_time' => 1200.0, 'duration' => 300.0])->saveQuietly();

        $this->artisan('services:rederive-structure-review-flags', ['--execute' => true])
            ->expectsOutputToContain('drifted from the banked structure')
            ->assertSuccessful();

        $this->assertTrue($section->fresh()->needs_manual_review);
    }

    /**
     * Saving a section in the admin can change its type and leave its times alone. Rules that
     * depend on the type must then be asked of the row, not of what the run first called it.
     */
    #[Test]
    public function it_judges_a_retyped_section_by_its_own_type(): void
    {
        $run = MediaProcessingLog::factory()->livestream()->create([
            'church_service_id' => ChurchService::factory()->create()->id,
            'duration' => 3600.0,
            'processing_metadata' => ['service_structure' => ['sections' => [[
                'type' => ServiceSectionType::ShortTalk->value,
                'start_time' => 120.0,
                'end_time' => 165.0,
                'confidence' => 0.98,
            ]]]],
        ]);

        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id,
            'church_service_item_id' => null,
            'section_type' => ServiceSectionType::Prayer,
            'section_order' => 1,
            'start_time' => 120.0,
            'end_time' => 165.0,
            'duration' => 45.0,
            'confidence' => 0.98,
            'needs_manual_review' => false,
            'metadata' => ['classification_mode' => 'llm_structure', 'review_flags' => []],
        ]);

        $this->artisan('services:rederive-structure-review-flags', ['--execute' => true])
            ->assertSuccessful();

        $section->refresh();

        $this->assertSame([], $section->metadata?->reviewFlags);
        $this->assertFalse($section->needs_manual_review);
    }

    /**
     * Superseded runs are invisible to the operator, so re-deriving them would report work
     * nobody can see — the same filter the review dashboard already applies.
     */
    #[Test]
    public function it_ignores_superseded_runs(): void
    {
        [, $section] = $this->runWithMarkerMismatch('Only A Holy God', 'Opening worship');

        $section->processingLog->forceFill(['superseded_at' => now()])->saveQuietly();

        $this->artisan('services:rederive-structure-review-flags', ['--execute' => true])
            ->assertSuccessful();

        $this->assertTrue($section->fresh()->needs_manual_review);
    }

    /**
     * A flag whose raise site has been deleted is withdrawn wherever it sits — including on
     * a heuristic-era run that banked no structure at all, which is where all three live
     * `reading_reference_conflict` sections were found.
     */
    #[Test]
    public function it_withdraws_a_retired_flag_from_a_run_with_no_banked_structure(): void
    {
        $service = ChurchService::factory()->create(['needs_review' => true]);

        $run = MediaProcessingLog::factory()->livestream()->create([
            'church_service_id' => $service->id,
            'processing_metadata' => [],
        ]);

        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id,
            'church_service_item_id' => null,
            'section_type' => ServiceSectionType::BibleReading,
            'section_order' => 1,
            'needs_manual_review' => true,
            'metadata' => ['review_flags' => ['reading_reference_conflict']],
        ]);

        $this->artisan('services:rederive-structure-review-flags', ['--execute' => true])
            ->assertSuccessful();

        $section->refresh();

        $this->assertSame([], $section->metadata?->reviewFlags);
        $this->assertFalse($section->needs_manual_review);
        $this->assertFalse($service->fresh()->needs_review);
    }

    /**
     * A retired flag alongside a live one withdraws only itself: the live flag is still a
     * question somebody has to answer.
     */
    #[Test]
    public function a_retired_flag_alongside_a_live_one_does_not_release_the_section(): void
    {
        $service = ChurchService::factory()->create(['needs_review' => true]);

        $run = MediaProcessingLog::factory()->livestream()->create([
            'church_service_id' => $service->id,
            'processing_metadata' => [],
        ]);

        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id,
            'church_service_item_id' => null,
            'section_type' => ServiceSectionType::ShortTalk,
            'section_order' => 1,
            'needs_manual_review' => true,
            'metadata' => ['review_flags' => ['heuristic_demotion', 'oos_structure_mismatch']],
        ]);

        $this->artisan('services:rederive-structure-review-flags', ['--execute' => true])
            ->assertSuccessful();

        $section->refresh();

        $this->assertSame(['oos_structure_mismatch'], $section->metadata?->reviewFlags);
        $this->assertTrue($section->needs_manual_review);
    }

    /**
     * `unmatched_song_section` on a section the deleted `audio_only` heuristic classifier
     * produced is released outright: no current review action can turn a listen into an
     * identity, and publication already excludes an Unmatched section regardless of the flag.
     */
    #[Test]
    public function it_releases_a_song_the_deleted_audio_only_classifier_left_unmatched(): void
    {
        [$service, $section] = $this->audioOnlyUnmatchedSong('audio_only_song_segment');

        $this->artisan('services:rederive-structure-review-flags', ['--execute' => true])
            ->assertSuccessful();

        $section->refresh();

        $this->assertSame([], $section->metadata?->reviewFlags);
        $this->assertNull($section->metadata?->reviewReason);
        $this->assertFalse($section->needs_manual_review);
        $this->assertFalse($service->fresh()->needs_review);
    }

    /**
     * The other sub-label the same heuristic classifier wrote — a musical intro it could
     * not place — releases for the same reason.
     */
    #[Test]
    public function it_releases_the_possible_musical_intro_sub_label_too(): void
    {
        [, $section] = $this->audioOnlyUnmatchedSong('possible_musical_intro');

        $this->artisan('services:rederive-structure-review-flags', ['--execute' => true])
            ->assertSuccessful();

        $this->assertSame([], $section->fresh()->metadata?->reviewFlags);
    }

    /**
     * The current pipeline still raises `unmatched_song_section` for real — a genuine
     * transcript with no catalogue entry — and that must not be swept up by the fossil rule
     * just because it shares a flag name with the heuristic-era cases.
     */
    #[Test]
    public function it_keeps_an_unmatched_song_from_the_current_pipeline(): void
    {
        $service = ChurchService::factory()->create(['needs_review' => true]);

        $run = MediaProcessingLog::factory()->livestream()->create([
            'church_service_id' => $service->id,
            'processing_metadata' => [],
        ]);

        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id,
            'church_service_item_id' => null,
            'section_type' => ServiceSectionType::Song,
            'section_order' => 1,
            'needs_manual_review' => true,
            'metadata' => [
                'classification_mode' => 'llm_structure',
                'review_reason' => 'unmatched_song_section',
                'review_flags' => ['unmatched_song_section'],
            ],
        ]);

        $this->artisan('services:rederive-structure-review-flags', ['--execute' => true])
            ->assertSuccessful();

        $section->refresh();

        $this->assertSame(['unmatched_song_section'], $section->metadata?->reviewFlags);
        $this->assertTrue($section->needs_manual_review);
    }

    /**
     * 26 of the 74 live runs on 2026-09-03 banked no structure, and they held 7 of the 10
     * remaining `structure_low_confidence` flags. Three of the four re-derived flags are made
     * only of facts the row itself carries, so a missing structure is no reason to leave them
     * unasked — and the run says so, rather than reporting the same silence as agreement.
     */
    #[Test]
    public function it_re_derives_row_facts_for_a_run_that_banked_no_structure(): void
    {
        [$service, $section] = $this->structurelessRun('llm_structure', 0.95, [
            ServiceStructureValidator::FLAG_LOW_CONFIDENCE,
        ]);

        $this->artisan('services:rederive-structure-review-flags', ['--execute' => true])
            ->expectsOutputToContain('no structure was banked')
            ->assertSuccessful();

        $section->refresh();

        $this->assertSame([], $section->metadata?->reviewFlags);
        $this->assertFalse($section->needs_manual_review);
        $this->assertFalse($service->fresh()->needs_review);
    }

    /**
     * The guard that keeps the previous test from inflating the queue instead of draining it.
     *
     * A heuristic classifier wrote a `confidence` too, on a scale of its own, and
     * `ServiceSectionConfidence::HIGH_THRESHOLD` was calibrated on neither. Measured over the
     * live corpus, re-deriving every structure-less row would have raised 44 new
     * `structure_low_confidence` flags — every one on an `audio_only` or `ai_transcript` row,
     * none on an `llm_structure` row. Comparing that number against this threshold is the
     * same category error the marker flag was just released from.
     */
    #[Test]
    public function it_does_not_judge_a_heuristic_era_confidence_by_the_current_threshold(): void
    {
        [, $section] = $this->structurelessRun('ai_transcript', 0.60, []);

        $this->artisan('services:rederive-structure-review-flags', ['--execute' => true])
            ->assertSuccessful();

        $section->refresh();

        $this->assertSame([], $section->metadata?->reviewFlags);
        $this->assertFalse($section->needs_manual_review);
    }

    /**
     * The marker flag is the one of the four that a row cannot answer: the chapter markers it
     * compares against live in the banked structure alone. Re-deriving it from a structure
     * with no markers would find no disagreement anywhere and withdraw it from every section
     * carrying it, having looked at nothing.
     */
    #[Test]
    public function it_will_not_withdraw_the_marker_flag_without_the_markers(): void
    {
        [, $section] = $this->structurelessRun('llm_structure', 0.98, [
            ServiceStructureValidator::FLAG_SONG_TITLE_MARKER_MISMATCH,
        ]);

        $this->artisan('services:rederive-structure-review-flags', ['--execute' => true])
            ->assertSuccessful();

        $section->refresh();

        $this->assertSame(
            [ServiceStructureValidator::FLAG_SONG_TITLE_MARKER_MISMATCH],
            $section->metadata?->reviewFlags,
        );
        $this->assertTrue($section->needs_manual_review);
    }

    /**
     * @param  list<string>  $reviewFlags
     * @return array{0: ChurchService, 1: ServiceSection}
     */
    private function structurelessRun(string $classificationMode, float $confidence, array $reviewFlags): array
    {
        $service = ChurchService::factory()->create(['needs_review' => true]);

        $run = MediaProcessingLog::factory()->livestream()->create([
            'church_service_id' => $service->id,
            'duration' => 3600.0,
            'processing_metadata' => [],
        ]);

        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id,
            'church_service_item_id' => null,
            'section_type' => ServiceSectionType::Song,
            'section_order' => 1,
            'start_time' => 120.0,
            'end_time' => 420.0,
            'duration' => 300.0,
            'confidence' => $confidence,
            'needs_manual_review' => $reviewFlags !== [],
            'metadata' => [
                'classification_mode' => $classificationMode,
                'review_flags' => $reviewFlags,
            ],
        ]);

        return [$service, $section];
    }

    /**
     * @return array{0: ChurchService, 1: ServiceSection}
     */
    private function audioOnlyUnmatchedSong(string $reviewReason): array
    {
        $service = ChurchService::factory()->create(['needs_review' => true]);

        $run = MediaProcessingLog::factory()->livestream()->create([
            'church_service_id' => $service->id,
            'processing_metadata' => [],
        ]);

        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id,
            'church_service_item_id' => null,
            'section_type' => ServiceSectionType::Song,
            'song_match_type' => ServiceSectionSongMatchType::Unmatched,
            'section_order' => 1,
            'needs_manual_review' => true,
            'metadata' => [
                'classification_mode' => 'audio_only',
                'review_reason' => $reviewReason,
                'review_flags' => ['unmatched_song_section'],
            ],
        ]);

        return [$service, $section];
    }

    /**
     * @param  list<string>  $extraFlags
     * @return array{0: ChurchService, 1: ServiceSection}
     */
    private function runWithMarkerMismatch(
        string $songTitle,
        string $markerTitle,
        array $extraFlags = [],
    ): array {
        $service = ChurchService::factory()->create(['needs_review' => true]);

        $run = MediaProcessingLog::factory()->livestream()->create([
            'church_service_id' => $service->id,
            'duration' => 3600.0,
            'processing_metadata' => [
                'service_structure' => [
                    'sections' => [[
                        'type' => 'song',
                        'start_time' => 120.0,
                        'end_time' => 420.0,
                        'confidence' => 0.98,
                        'song_title' => $songTitle,
                        'review_flags' => [ServiceStructureValidator::FLAG_SONG_TITLE_MARKER_MISMATCH],
                    ]],
                    'chapter_markers' => [[
                        'title' => $markerTitle,
                        'start_time' => 120.0,
                        'end_time' => 420.0,
                    ]],
                ],
            ],
        ]);

        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id,
            'church_service_item_id' => null,
            'section_type' => ServiceSectionType::Song,
            'section_order' => 1,
            'start_time' => 120.0,
            'end_time' => 420.0,
            'duration' => 300.0,
            'confidence' => 0.98,
            'needs_manual_review' => true,
            'metadata' => [
                'song_title' => $songTitle,
                'review_reason' => ServiceStructureValidator::FLAG_SONG_TITLE_MARKER_MISMATCH,
                'review_flags' => [
                    ...$extraFlags,
                    ServiceStructureValidator::FLAG_SONG_TITLE_MARKER_MISMATCH,
                ],
            ],
        ]);

        return [$service, $section];
    }
}
