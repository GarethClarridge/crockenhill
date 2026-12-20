<?php

declare(strict_types=1);

namespace Tests\Feature\Jobs;

use App\Actions\HoldSectionForContentReview;
use App\Data\ChurchServiceTranscript;
use App\Data\SuspectTranscriptBlock;
use App\Enums\ChurchServiceItemSource;
use App\Enums\ContentHoldCheck;
use App\Enums\ProcessingStatus;
use App\Enums\ServiceSectionSongMatchType;
use App\Enums\ServiceSectionType;
use App\Jobs\MatchSongsFromTranscript;
use App\Models\ChurchService;
use App\Models\ChurchServiceItem;
use App\Models\MediaProcessingLog;
use App\Models\ServiceSection;
use App\Models\Song;
use App\Queries\ReviewInboxQuery;
use App\Queries\ServiceReviewDashboardQuery;
use App\Services\ChurchService\Structure\ServiceStructureValidator;
use App\Services\Processing\StorageAdapterHelper;
use App\Services\Song\SongLyricOcrService;
use App\Services\Song\SongLyricsMatchingService;
use App\Services\Song\UnmatchedSongReviewApplicator;
use App\Support\SongCatalogueTitlePolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Storage;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class MatchSongsFromTranscriptTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Storage::fake('public');

        Config::set('media-processing.storage.sermon_disk', 'local');
        Config::set('media-processing.storage.temp_disk', 'local');
        Config::set('media-processing.song_matching.enabled', true);
        Config::set('media-processing.song_matching.ocr_enabled', false);
        Config::set('media-processing.song_matching.lyrics_threshold', 0.6);
    }

    // ---- Disabled / skipped paths ----

    #[Test]
    public function it_skips_when_song_matching_is_disabled(): void
    {
        Config::set('media-processing.song_matching.enabled', false);

        $log = MediaProcessingLog::factory()->livestream()->pending()->create();

        // The disabled feature flag must short-circuit the job with no side effects.
        $this->expectNotToPerformAssertions();

        (new MatchSongsFromTranscript($log))->handle(
            app(SongLyricsMatchingService::class),
            app(StorageAdapterHelper::class),
            app(SongLyricOcrService::class),
            app(UnmatchedSongReviewApplicator::class),
        );

    }

    #[Test]
    public function it_skips_for_non_livestream_processing_type(): void
    {
        $log = MediaProcessingLog::factory()->audio()->pending()->create();

        // A non-livestream processing type must short-circuit with no side effects.
        $this->expectNotToPerformAssertions();

        (new MatchSongsFromTranscript($log))->handle(
            app(SongLyricsMatchingService::class),
            app(StorageAdapterHelper::class),
            app(SongLyricOcrService::class),
            app(UnmatchedSongReviewApplicator::class),
        );
    }

    #[Test]
    public function it_skips_when_there_are_no_unmatched_song_sections(): void
    {
        $log = MediaProcessingLog::factory()->livestream()->pending()->create();

        ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id,
            'section_type' => ServiceSectionType::Song->value,
            'song_match_type' => ServiceSectionSongMatchType::Confirmed->value,
            'metadata' => ['classification_mode' => 'audio_only'],
        ]);

        (new MatchSongsFromTranscript($log))->handle(
            app(SongLyricsMatchingService::class),
            app(StorageAdapterHelper::class),
            app(SongLyricOcrService::class),
            app(UnmatchedSongReviewApplicator::class),
        );

        // No unmatched sections exist, so the job leaves the confirmed section as-is.
        $this->assertDatabaseHas('service_sections', [
            'media_processing_log_id' => $log->id,
            'song_match_type' => ServiceSectionSongMatchType::Confirmed->value,
        ]);
    }

    /**
     * A reconcile re-detection clears every unreviewed song match on a completed run, so matching
     * runs after it (2026-12-15: 159 songs left unmatched, 118 public song items hidden). It must
     * restore the match without re-opening the run: nothing downstream would complete it again.
     */
    #[Test]
    public function a_reconcile_match_restores_the_song_without_reopening_the_completed_run(): void
    {
        $song = Song::factory()->create([
            'title' => 'Be Thou My Vision',
            'canonical_key' => 'be thou my vision',
            'lyrics_plain' => null,
        ]);
        $log = MediaProcessingLog::factory()->livestream()->completed()->create(['current_step' => 'completed']);
        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id,
            'section_type' => ServiceSectionType::Song->value,
            'song_match_type' => null,
            'start_time' => 100.0,
            'end_time' => 300.0,
            'metadata' => ['classification_mode' => 'audio_only', 'song_title_hint' => 'Be Thou My Vision'],
        ]);
        $this->planSong($log, $song->id);

        (new MatchSongsFromTranscript($log, reconcile: true))->handle(
            app(SongLyricsMatchingService::class),
            app(StorageAdapterHelper::class),
            app(SongLyricOcrService::class),
            app(UnmatchedSongReviewApplicator::class),
        );

        $this->assertSame(ServiceSectionSongMatchType::Confirmed, $section->fresh()->song_match_type);
        $log->refresh();
        $this->assertSame(ProcessingStatus::Completed, $log->status);
        $this->assertSame('completed', $log->current_step);
    }

    // ---- Title-hint matching via canonical key ----

    #[Test]
    public function a_bare_title_preserves_the_linked_numbered_edition_only_when_the_plan_agrees(): void
    {
        $bare = Song::factory()->create(['title' => 'Here Is Love', 'canonical_key' => 'here is love', 'praise_number' => null]);
        $numbered = Song::factory()->create(['title' => 'Here Is Love #424', 'canonical_key' => 'here is love 424', 'praise_number' => '424']);

        foreach ([424 => $numbered, 425 => $bare] as $number => $expected) {
            $log = MediaProcessingLog::factory()->livestream()->pending()->create(['church_service_id' => ChurchService::factory()]);
            $item = ChurchServiceItem::factory()->create([
                'church_service_id' => $log->church_service_id,
                'source' => ChurchServiceItemSource::Livestream,
                'source_title' => "$number 'Here is Love, vast as the Ocean'",
                'song_id' => $numbered->id,
            ]);
            $section = $this->hintedSongSection($log, 'Here Is Love');
            $section->update(['church_service_item_id' => $item->id]);

            $this->runSongMatching($log);

            $this->assertSame($expected->id, $section->refresh()->metadata['transcript_song_match']['song_id']);
        }
    }

    #[Test]
    public function it_matches_an_unmatched_song_section_via_title_hint_canonical_key(): void
    {
        $song = Song::factory()->create([
            'title' => 'Be Thou My Vision',
            'canonical_key' => 'be thou my vision',
            'lyrics_plain' => null,
        ]);

        $log = MediaProcessingLog::factory()->livestream()->pending()->create();
        $log->putServiceTranscriptPath('service-transcripts/looped.normalized.json', [], [
            (new SuspectTranscriptBlock(
                start: 400.0,
                end: 520.0,
                reason: SuspectTranscriptBlock::REASON_REPEATED_PHRASE,
                words: 96,
                wordsPerMinute: 48.0,
                phrase: 'words from another section',
                repeats: 24,
            ))->toArray(),
        ]);

        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id,
            'section_type' => ServiceSectionType::Song->value,
            'song_match_type' => ServiceSectionSongMatchType::Unmatched->value,
            'start_time' => 100.0,
            'end_time' => 300.0,
            'needs_manual_review' => true,
            'metadata' => [
                'classification_mode' => 'audio_only',
                'song_title_hint' => 'Be Thou My Vision',
                'review_flags' => ['unmatched_song_section'],
                'review_reason' => 'unmatched_song_section',
            ],
        ]);

        $this->planSong($log, $song->id);

        (new MatchSongsFromTranscript($log))->handle(
            app(SongLyricsMatchingService::class),
            app(StorageAdapterHelper::class),
            app(SongLyricOcrService::class),
            app(UnmatchedSongReviewApplicator::class),
        );

        $section->refresh();

        $this->assertSame(ServiceSectionSongMatchType::Confirmed, $section->song_match_type);
        $this->assertFalse($section->needs_manual_review);

        $match = $section->metadata['transcript_song_match'] ?? null;
        $this->assertIsArray($match);
        $this->assertSame($song->id, $match['song_id']);
        $this->assertSame('Be Thou My Vision', $match['title']);
        $this->assertSame(1.0, (float) $match['confidence']);
        $this->assertSame('title_hint_canonical', $match['match_source']);
    }

    #[Test]
    public function it_does_not_confirm_a_title_hint_from_a_suspect_transcript_block(): void
    {
        Song::factory()->create([
            'title' => 'Be Thou My Vision',
            'canonical_key' => 'be thou my vision',
            'lyrics_plain' => 'Be thou my vision O Lord of my heart',
        ]);

        $log = MediaProcessingLog::factory()->livestream()->pending()->create();
        $log->putServiceTranscriptPath('service-transcripts/looped.normalized.json', [], [
            (new SuspectTranscriptBlock(
                start: 100.0,
                end: 220.0,
                reason: SuspectTranscriptBlock::REASON_REPEATED_PHRASE,
                words: 96,
                wordsPerMinute: 48.0,
                phrase: 'be thou my vision',
                repeats: 24,
            ))->toArray(),
        ]);

        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id,
            'section_type' => ServiceSectionType::Song->value,
            'song_match_type' => ServiceSectionSongMatchType::Unmatched->value,
            'start_time' => 100.0,
            'end_time' => 300.0,
            'needs_manual_review' => true,
            'metadata' => [
                'classification_mode' => 'audio_only',
                'song_title_hint' => 'Be Thou My Vision',
                'review_flags' => ['unmatched_song_section'],
            ],
        ]);

        (new MatchSongsFromTranscript($log))->handle(
            app(SongLyricsMatchingService::class),
            app(StorageAdapterHelper::class),
            app(SongLyricOcrService::class),
            app(UnmatchedSongReviewApplicator::class),
        );

        $section->refresh();

        $this->assertSame(ServiceSectionSongMatchType::Inferred, $section->song_match_type);
        $this->assertTrue($section->needs_manual_review);
        $this->assertContains('song_identity_unverified_from_suspect_transcript', $section->metadata['review_flags'] ?? []);
    }

    // ---- Lyric identity check ----

    #[Test]
    public function it_does_not_confirm_a_title_hint_whose_sung_lyrics_are_another_song(): void
    {
        // The §4.1a mechanism: the leader names the song, the hint resolves to
        // a song sharing its title words, and what was sung is something else.
        Song::factory()->create(['title' => 'Be Thou My Vision', 'canonical_key' => 'be thou my vision', 'lyrics_plain' => self::BE_THOU_MY_VISION]);
        $sung = Song::factory()->create(['title' => 'Amazing Grace', 'canonical_key' => 'amazing grace', 'lyrics_plain' => self::AMAZING_GRACE]);

        $log = $this->runWithSungTranscript(self::AMAZING_GRACE);
        $section = $this->hintedSongSection($log, 'Be Thou My Vision');

        $this->runSongMatching($log);
        $section->refresh();

        $this->assertSame(ServiceSectionSongMatchType::Inferred, $section->song_match_type);
        $this->assertTrue($section->needs_manual_review);
        $this->assertContains(SongCatalogueTitlePolicy::FLAG_IDENTITY_CONTRADICTED_BY_LYRICS, $section->metadata['review_flags']);
        $this->assertSame('Be Thou My Vision', $section->title, 'A contradicted match must not display the catalogue title.');

        $check = $section->metadata['lyric_identity_check'];
        $this->assertSame('contradicted', $check['verdict']);
        $this->assertSame($sung->id, $check['rival_song_id']);
    }

    #[Test]
    public function it_confirms_a_title_hint_whose_sung_lyrics_agree(): void
    {
        $bound = Song::factory()->create(['title' => 'Be Thou My Vision', 'canonical_key' => 'be thou my vision', 'lyrics_plain' => self::BE_THOU_MY_VISION]);
        Song::factory()->create(['title' => 'Amazing Grace', 'canonical_key' => 'amazing grace', 'lyrics_plain' => self::AMAZING_GRACE]);

        $log = $this->runWithSungTranscript(self::BE_THOU_MY_VISION);
        $section = $this->hintedSongSection($log, 'Be Thou My Vision');

        $this->runSongMatching($log);
        $section->refresh();

        $this->assertSame(ServiceSectionSongMatchType::Confirmed, $section->song_match_type);
        $this->assertFalse($section->needs_manual_review);
        $this->assertNotContains(SongCatalogueTitlePolicy::FLAG_IDENTITY_CONTRADICTED_BY_LYRICS, $section->metadata['review_flags']);
        $this->assertSame('consistent', $section->metadata['lyric_identity_check']['verdict']);
        $this->assertSame($bound->id, $section->metadata['lyric_identity_check']['bound_song_id']);
    }

    #[Test]
    public function it_records_the_check_as_unavailable_when_the_run_has_no_readable_transcript(): void
    {
        // Undecided is not doubted: the check only ever vetoes on evidence.
        Song::factory()->create(['title' => 'Be Thou My Vision', 'canonical_key' => 'be thou my vision', 'lyrics_plain' => self::BE_THOU_MY_VISION]);

        $log = MediaProcessingLog::factory()->livestream()->pending()->create();
        $log->putServiceTranscriptPath('service-transcripts/missing.json');
        $section = $this->hintedSongSection($log, 'Be Thou My Vision');

        $this->planSong($log, (int) Song::query()->latest('id')->value('id'));

        $this->runSongMatching($log);
        $section->refresh();

        $this->assertSame(ServiceSectionSongMatchType::Confirmed, $section->song_match_type);
        $this->assertSame('unavailable', $section->metadata['lyric_identity_check']['verdict']);
    }

    #[Test]
    public function a_contradicted_section_is_retried_and_ocr_of_the_projected_slides_settles_it(): void
    {
        Config::set('media-processing.song_matching.ocr_enabled', true);
        $bound = Song::factory()->create(['title' => 'Be Thou My Vision', 'canonical_key' => 'be thou my vision', 'lyrics_plain' => self::BE_THOU_MY_VISION]);

        $log = MediaProcessingLog::factory()->livestream()->pending()->create();
        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id,
            'section_type' => ServiceSectionType::Song->value,
            'song_match_type' => ServiceSectionSongMatchType::Inferred->value,
            'start_time' => 100.0,
            'end_time' => 300.0,
            'needs_manual_review' => true,
            'metadata' => [
                'classification_mode' => 'audio_only',
                'review_flags' => [SongCatalogueTitlePolicy::FLAG_IDENTITY_CONTRADICTED_BY_LYRICS],
                'song_ocr_text' => self::BE_THOU_MY_VISION,
            ],
        ]);

        $this->planSong($log, $bound->id);

        $this->runSongMatching($log);
        $section->refresh();

        $this->assertSame(ServiceSectionSongMatchType::Confirmed, $section->song_match_type);
        $this->assertSame($bound->id, $section->metadata['transcript_song_match']['song_id']);
        $this->assertNotContains(SongCatalogueTitlePolicy::FLAG_IDENTITY_CONTRADICTED_BY_LYRICS, $section->metadata['review_flags']);
    }

    #[Test]
    public function it_leaves_the_hand_applied_transcript_contradiction_in_place(): void
    {
        // §335/§1121/§1254 were held by a person in the 09-10/11 review; a
        // re-run agreeing with itself is not a re-decision of that ruling.
        Song::factory()->create(['title' => 'Be Thou My Vision', 'canonical_key' => 'be thou my vision', 'lyrics_plain' => self::BE_THOU_MY_VISION]);

        $log = $this->runWithSungTranscript(self::BE_THOU_MY_VISION);
        $section = $this->hintedSongSection($log, 'Be Thou My Vision', ['unmatched_song_section', 'song_identity_contradicted_by_transcript']);

        $this->runSongMatching($log);
        $section->refresh();

        $this->assertContains('song_identity_contradicted_by_transcript', $section->metadata['review_flags']);
        $this->assertTrue($section->needs_manual_review);
    }

    // ---- Two independent sources ----

    #[Test]
    public function a_heard_title_alone_is_not_confirmed(): void
    {
        // The §4.1a mis-bindings each rested on the announcement alone: one
        // source, however confident, is not two.
        Song::factory()->create(['title' => 'Be Thou My Vision', 'canonical_key' => 'be thou my vision', 'lyrics_plain' => self::BE_THOU_MY_VISION]);

        $log = $this->runWithSungTranscript('Thank you. Thank you.');
        $section = $this->hintedSongSection($log, 'Be Thou My Vision');

        $this->runSongMatching($log);
        $section->refresh();

        $this->assertSame(ServiceSectionSongMatchType::Inferred, $section->song_match_type);
        $this->assertContains(SongCatalogueTitlePolicy::FLAG_IDENTITY_SINGLE_SOURCE, $section->metadata['review_flags']);
        $this->assertSame(['heard'], $section->metadata['identity_sources']);
        $this->assertNotContains('unmatched_song_section', $section->metadata['review_flags'], 'A song is bound; it waits for a second source, not for a match.');
    }

    /**
     * A bound song still waiting for corroboration is not an unmatched song, so the
     * unmatched-song pass must neither flag it nor retype a speech-classified one away.
     */
    #[Test]
    public function a_single_source_match_is_left_to_its_own_flag_by_the_unmatched_song_pass(): void
    {
        Song::factory()->create(['title' => 'Be Thou My Vision', 'canonical_key' => 'be thou my vision', 'lyrics_plain' => self::BE_THOU_MY_VISION]);

        $log = $this->runWithSungTranscript('Thank you. Thank you.');
        $section = $this->hintedSongSection($log, 'Be Thou My Vision');
        $section->forceFill(['confidence' => 0.8, 'metadata' => [...$section->metadata->toArray(), 'detected_segment_class' => 'speech']])->save();

        $this->runSongMatching($log);
        $section->refresh();

        $this->assertSame(ServiceSectionType::Song, $section->section_type);
        $this->assertSame(ServiceSectionSongMatchType::Inferred, $section->song_match_type);
        $this->assertNotContains('unmatched_song_section', $section->metadata['review_flags']);
        $this->assertTrue($section->needs_manual_review);
    }

    #[Test]
    public function a_heard_title_the_order_of_service_plans_is_confirmed(): void
    {
        // Planned and announced are different lineages, so they corroborate
        // each other even where the transcript caught none of the singing.
        $song = Song::factory()->create(['title' => 'Be Thou My Vision', 'canonical_key' => 'be thou my vision', 'lyrics_plain' => self::BE_THOU_MY_VISION]);

        $log = $this->runWithSungTranscript('Thank you. Thank you.');
        $service = ChurchService::factory()->create();
        $log->forceFill(['church_service_id' => $service->id])->save();
        ChurchServiceItem::factory()->create(['church_service_id' => $service->id, 'source' => ChurchServiceItemSource::OpenLp->value, 'song_id' => $song->id]);
        $section = $this->hintedSongSection($log, 'Be Thou My Vision');

        $this->runSongMatching($log);
        $section->refresh();

        $this->assertSame(ServiceSectionSongMatchType::Confirmed, $section->song_match_type);
        $this->assertSame(['heard', 'planned'], $section->metadata['identity_sources']);
    }

    /**
     * The model writes the title "as heard" with the order of service in its prompt, so inside a
     * damaged block "heard" can echo "planned". The two are one source there.
     */
    #[Test]
    public function a_planned_song_heard_in_a_suspect_transcript_block_stays_inferred(): void
    {
        $song = Song::factory()->create(['title' => 'Be Thou My Vision', 'canonical_key' => 'be thou my vision', 'lyrics_plain' => self::BE_THOU_MY_VISION]);

        $log = $this->runWithSungTranscript('Thank you. Thank you.');
        $log->putServiceTranscriptPath((string) $log->serviceTranscriptPath(), [], [
            (new SuspectTranscriptBlock(0.0, 5000.0, SuspectTranscriptBlock::REASON_REPEATED_PHRASE, 96, 48.0))->toArray(),
        ]);
        $this->planSong($log, $song->id);
        $section = $this->hintedSongSection($log, 'Be Thou My Vision');

        $this->runSongMatching($log);
        $section->refresh();

        $this->assertSame(['heard', 'planned'], $section->metadata['identity_sources']);
        $this->assertContains(SongCatalogueTitlePolicy::FLAG_IDENTITY_UNVERIFIED_FROM_SUSPECT_TRANSCRIPT, $section->metadata['review_flags']);
        $this->assertSame(ServiceSectionSongMatchType::Inferred, $section->song_match_type);
    }

    /**
     * Register S13: a birthday song keeps its place in the order of service, but is never a
     * song output or a question.
     */
    #[Test]
    public function a_birthday_song_makes_no_match_and_asks_no_question(): void
    {
        $log = $this->runWithSungTranscript('Happy birthday to you, happy birthday to you.');
        $section = $this->hintedSongSection($log, 'Happy birthday to you');
        $section->forceFill(['title' => 'Happy Birthday', 'confidence' => 0.6])->save();

        $this->runSongMatching($log);
        $section->refresh();

        $this->assertSame(ServiceSectionType::Song, $section->section_type);
        $this->assertNull($section->song_match_type);
        $this->assertFalse($section->needs_manual_review);
        $this->assertSame([], $section->metadata->toArray()['review_flags'] ?? []);
        $this->assertTrue($section->isBirthdaySong());
        $this->assertSame([], app(ServiceReviewDashboardQuery::class)->reviewReasons($section));
        $this->assertSame(0, app(ServiceReviewDashboardQuery::class)->reviewCandidateSectionCount());
    }

    /**
     * Operator 11-26 (register S14): songs are sung out of printed order. The flag guards against
     * the detector swapping two songs, which the section's own sung words rule out.
     */
    #[Test]
    public function a_song_out_of_printed_order_the_singing_identifies_is_not_asked_about(): void
    {
        $song = Song::factory()->create(['title' => 'Be Thou My Vision', 'canonical_key' => 'be thou my vision', 'lyrics_plain' => self::BE_THOU_MY_VISION]);

        $log = $this->runWithSungTranscript(self::BE_THOU_MY_VISION);
        $this->planSong($log, $song->id);
        $section = $this->hintedSongSection($log, 'Be Thou My Vision', ['unmatched_song_section', ServiceStructureValidator::FLAG_OOS_SAME_TYPE_INVERSION]);

        $this->runSongMatching($log);
        $section->refresh();

        $this->assertContains('sung', $section->metadata['identity_sources']);
        $this->assertNotContains(ServiceStructureValidator::FLAG_OOS_SAME_TYPE_INVERSION, $section->metadata['review_flags']);
        $this->assertFalse($section->needs_manual_review);
    }

    /** A plan and an announcement name the song, but nothing heard or seen was performed there. */
    #[Test]
    public function a_song_out_of_printed_order_known_only_by_name_is_still_asked_about(): void
    {
        $song = Song::factory()->create(['title' => 'Be Thou My Vision', 'canonical_key' => 'be thou my vision', 'lyrics_plain' => self::BE_THOU_MY_VISION]);

        $log = $this->runWithSungTranscript('Thank you. Thank you.');
        $this->planSong($log, $song->id);
        $section = $this->hintedSongSection($log, 'Be Thou My Vision', ['unmatched_song_section', ServiceStructureValidator::FLAG_OOS_SAME_TYPE_INVERSION]);

        $this->runSongMatching($log);
        $section->refresh();

        $this->assertContains(ServiceStructureValidator::FLAG_OOS_SAME_TYPE_INVERSION, $section->metadata['review_flags']);
        $this->assertTrue($section->needs_manual_review);
    }

    /**
     * The plan corroborates the section only at the section's own place in it: a song
     * planned elsewhere in the service (sung later, or listed twice) says nothing
     * about what this section sang.
     */
    #[Test]
    public function a_song_planned_elsewhere_in_the_service_does_not_count(): void
    {
        $song = Song::factory()->create(['title' => 'Be Thou My Vision', 'canonical_key' => 'be thou my vision', 'lyrics_plain' => self::BE_THOU_MY_VISION]);
        $other = Song::factory()->create(['title' => 'Crown Him With Many Crowns', 'canonical_key' => 'crown him with many crowns']);

        $log = $this->runWithSungTranscript('Thank you. Thank you.');
        $service = ChurchService::factory()->create();
        $log->forceFill(['church_service_id' => $service->id])->save();
        $elsewhere = ChurchServiceItem::factory()->create(['church_service_id' => $service->id, 'source' => ChurchServiceItemSource::OpenLp->value, 'song_id' => $song->id]);
        $ownItem = ChurchServiceItem::factory()->create(['church_service_id' => $service->id, 'source' => ChurchServiceItemSource::OpenLp->value, 'song_id' => $other->id]);
        $section = $this->hintedSongSection($log, 'Be Thou My Vision');
        $section->forceFill(['church_service_item_id' => $ownItem->id])->save();
        // The song's planned place is another section's.
        ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id,
            'section_type' => ServiceSectionType::Song->value,
            'church_service_item_id' => $elsewhere->id,
            'start_time' => 1200.0,
            'end_time' => 1400.0,
            'song_match_type' => ServiceSectionSongMatchType::Confirmed->value,
        ]);

        $this->runSongMatching($log);
        $section->refresh();

        $this->assertSame(['heard'], $section->metadata['identity_sources']);
        $this->assertSame(ServiceSectionSongMatchType::Inferred, $section->song_match_type);
    }

    /**
     * Song matching settles the run's bindings, so a lyric-comparison hold is re-read
     * against them here, not only at structure detection before any song was bound.
     */
    #[Test]
    public function a_lyric_hold_is_rechecked_against_the_binding_matching_settles(): void
    {
        Song::factory()->create(['title' => 'Be Thou My Vision', 'canonical_key' => 'be thou my vision', 'lyrics_plain' => self::BE_THOU_MY_VISION]);
        Song::factory()->create(['title' => 'Amazing Grace', 'canonical_key' => 'amazing grace', 'lyrics_plain' => self::AMAZING_GRACE]);

        $log = $this->runWithSungTranscript(self::BE_THOU_MY_VISION);
        $section = $this->hintedSongSection($log, 'Be Thou My Vision');
        app(HoldSectionForContentReview::class)($section, 'Wrong song: the sung words name another song', 'census register', ContentHoldCheck::LyricComparison);

        $this->runSongMatching($log);

        $record = $section->refresh()->metadata->toArray()[HoldSectionForContentReview::METADATA_KEY][0];
        $this->assertSame('lyric_comparison', $record['cleared_by'] ?? null, 'The hold was found before any song was bound; the binding matching settled now agrees with the sung words.');
    }

    #[Test]
    public function an_order_of_service_item_written_from_the_match_does_not_count(): void
    {
        // A livestream item is authored from this very match; counting it
        // would let the match vouch for itself.
        $song = Song::factory()->create(['title' => 'Be Thou My Vision', 'canonical_key' => 'be thou my vision', 'lyrics_plain' => self::BE_THOU_MY_VISION]);

        $log = $this->runWithSungTranscript('Thank you. Thank you.');
        $service = ChurchService::factory()->create();
        $log->forceFill(['church_service_id' => $service->id])->save();
        ChurchServiceItem::factory()->create(['church_service_id' => $service->id, 'source' => ChurchServiceItemSource::Livestream->value, 'song_id' => $song->id]);
        $section = $this->hintedSongSection($log, 'Be Thou My Vision');

        $this->runSongMatching($log);
        $section->refresh();

        $this->assertSame(ServiceSectionSongMatchType::Inferred, $section->song_match_type);
    }

    private const AMAZING_GRACE = 'Amazing grace how sweet the sound that saved a wretch like me. I once was lost but now am found, was blind but now I see. Twas grace that taught my heart to fear and grace my fears relieved. How precious did that grace appear the hour I first believed.';

    private const BE_THOU_MY_VISION = 'Be thou my vision O Lord of my heart, naught be all else to me save that thou art. Thou my best thought by day or by night, waking or sleeping thy presence my light. Be thou my wisdom and thou my true word, I ever with thee and thou with me Lord.';

    private function runWithSungTranscript(string $sung): MediaProcessingLog
    {
        Config::set('media-processing.storage.transcript_disk', 'local');
        $log = MediaProcessingLog::factory()->livestream()->pending()->create();
        $path = 'service-transcripts/'.$log->processing_id.'.json';
        Storage::disk('local')->put($path, json_encode(ChurchServiceTranscript::fromCues([
            ['start' => 60.0, 'end' => 90.0, 'text' => 'Let us stand and sing Be Thou My Vision.'],
            ['start' => 120.0, 'end' => 280.0, 'text' => $sung],
        ], 600.0, ChurchServiceTranscript::SOURCE_LOCAL_WHISPER)->toArray(), JSON_THROW_ON_ERROR));
        $log->putServiceTranscriptPath($path);

        return $log;
    }

    /**
     * @param  list<string>  $reviewFlags
     */
    private function hintedSongSection(MediaProcessingLog $log, string $titleHint, array $reviewFlags = ['unmatched_song_section']): ServiceSection
    {
        return ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id,
            'section_type' => ServiceSectionType::Song->value,
            'song_match_type' => ServiceSectionSongMatchType::Unmatched->value,
            'title' => $titleHint,
            'start_time' => 100.0,
            'end_time' => 300.0,
            'needs_manual_review' => true,
            'metadata' => [
                'classification_mode' => 'audio_only',
                'song_title_hint' => $titleHint,
                'song_title' => $titleHint,
                'review_flags' => $reviewFlags,
            ],
        ]);
    }

    #[Test]
    public function it_corroborates_a_suspect_title_with_ocr_in_the_same_pass(): void
    {
        $this->assertSuspectTitleCanBeCorroborated(ServiceSectionSongMatchType::Unmatched);
    }

    #[Test]
    public function it_retries_ocr_for_a_previously_demoted_suspect_title(): void
    {
        $this->assertSuspectTitleCanBeCorroborated(ServiceSectionSongMatchType::Inferred);
    }

    #[Test]
    public function it_keeps_a_suspect_title_held_when_ocr_is_unavailable(): void
    {
        $this->assertSuspectTitleCanBeCorroborated(ServiceSectionSongMatchType::Inferred, hasOcrEvidence: false);
    }

    private function assertSuspectTitleCanBeCorroborated(ServiceSectionSongMatchType $matchType, bool $hasOcrEvidence = true): void
    {
        Config::set('media-processing.song_matching.ocr_enabled', true);
        $lyrics = 'Come people of the risen King who delight in songs of praising';
        $song = Song::factory()->create([
            'title' => 'Come People of the Risen King',
            'canonical_key' => 'come people of the risen king',
            'lyrics_plain' => $lyrics,
        ]);
        $log = MediaProcessingLog::factory()->livestream()->pending()->create();
        $log->putServiceTranscriptPath('service-transcripts/looped.normalized.json', [], [
            (new SuspectTranscriptBlock(100.0, 220.0, SuspectTranscriptBlock::REASON_REPEATED_PHRASE, 96, 48.0))->toArray(),
        ]);
        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id,
            'section_type' => ServiceSectionType::Song,
            'song_match_type' => $matchType,
            'start_time' => 100.0,
            'end_time' => 300.0,
            'needs_manual_review' => true,
            'metadata' => [
                'classification_mode' => 'audio_only',
                'song_title_hint' => $song->title,
                'song_ocr_text' => $hasOcrEvidence ? $lyrics : null,
                'review_flags' => $matchType === ServiceSectionSongMatchType::Unmatched
                    ? ['unmatched_song_section']
                    : ['song_identity_unverified_from_suspect_transcript'],
            ],
        ]);

        (new MatchSongsFromTranscript($log))->handle(
            app(SongLyricsMatchingService::class),
            app(StorageAdapterHelper::class),
            app(SongLyricOcrService::class),
            app(UnmatchedSongReviewApplicator::class),
        );

        $section->refresh();

        if (! $hasOcrEvidence) {
            $this->assertSame(ServiceSectionSongMatchType::Inferred, $section->song_match_type);
            $this->assertTrue($section->needs_manual_review);
            $this->assertContains('song_identity_unverified_from_suspect_transcript', $section->metadata['review_flags']);

            return;
        }

        $this->assertSame(ServiceSectionSongMatchType::Confirmed, $section->song_match_type);
        $this->assertFalse($section->needs_manual_review);
        $this->assertSame('ocr', $section->metadata['transcript_song_match']['match_source']);
        $this->assertSame($song->id, $section->metadata['transcript_song_match']['song_id']);
        $this->assertNotContains('song_identity_unverified_from_suspect_transcript', $section->metadata['review_flags']);
    }

    #[Test]
    public function a_confirmed_match_does_not_restore_review_for_a_demoted_structure_flag(): void
    {
        Song::factory()->create([
            'title' => 'Be Thou My Vision',
            'canonical_key' => 'be thou my vision',
            'lyrics_plain' => null,
        ]);

        $log = MediaProcessingLog::factory()->livestream()->pending()->create();

        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id,
            'section_type' => ServiceSectionType::Song->value,
            'song_match_type' => ServiceSectionSongMatchType::Unmatched->value,
            'needs_manual_review' => true,
            'metadata' => [
                'classification_mode' => 'audio_only',
                'song_title_hint' => 'Be Thou My Vision',
                'review_flags' => [
                    'unmatched_song_section',
                    ServiceStructureValidator::FLAG_OOS_CROSS_TYPE_INVERSION,
                ],
                'review_reason' => 'unmatched_song_section',
            ],
        ]);

        $this->planSong($log, (int) Song::query()->latest('id')->value('id'));

        (new MatchSongsFromTranscript($log))->handle(
            app(SongLyricsMatchingService::class),
            app(StorageAdapterHelper::class),
            app(SongLyricOcrService::class),
            app(UnmatchedSongReviewApplicator::class),
        );

        $section->refresh();

        $this->assertSame(ServiceSectionSongMatchType::Confirmed, $section->song_match_type);
        $this->assertSame(
            [ServiceStructureValidator::FLAG_OOS_CROSS_TYPE_INVERSION],
            $section->metadata['review_flags'] ?? [],
        );
        $this->assertFalse($section->needs_manual_review);
    }

    #[Test]
    public function it_matches_a_first_line_hint_and_displays_the_catalogued_title(): void
    {
        // The heard "title" is the opening line, not the catalogued title.
        $song = Song::factory()->create([
            'title' => 'His Mercy Is More',
            'canonical_key' => 'his mercy is more',
            'first_line_key' => 'what love could remember no wrongs we have done',
            'lyrics_plain' => null,
        ]);

        $log = MediaProcessingLog::factory()->livestream()->pending()->create();

        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id,
            'section_type' => ServiceSectionType::Song->value,
            'song_match_type' => ServiceSectionSongMatchType::Unmatched->value,
            'title' => 'What love could remember',
            'needs_manual_review' => true,
            'metadata' => [
                'classification_mode' => 'audio_only',
                'song_title_hint' => 'What love could remember no wrongs we have done',
                'review_flags' => ['unmatched_song_section'],
            ],
        ]);

        $this->planSong($log, $song->id);

        (new MatchSongsFromTranscript($log))->handle(
            app(SongLyricsMatchingService::class),
            app(StorageAdapterHelper::class),
            app(SongLyricOcrService::class),
            app(UnmatchedSongReviewApplicator::class),
        );

        $section->refresh();

        $match = $section->metadata['transcript_song_match'] ?? null;
        $this->assertIsArray($match);
        $this->assertSame($song->id, $match['song_id']);
        $this->assertSame('title_hint_first_line', $match['match_source']);
        $this->assertSame(0.95, (float) $match['confidence']);

        // The catalogued title is displayed; the heard text stays as evidence.
        $this->assertSame('His Mercy Is More', $section->title);
        $this->assertSame('His Mercy Is More', $section->metadata['song_title']);
        $this->assertSame('What love could remember no wrongs we have done', $section->metadata['song_title_hint']);
    }

    #[Test]
    public function it_strips_a_hymn_book_number_suffix_from_the_displayed_title(): void
    {
        // Catalogue titles imported from OpenLP can carry hymn-book numbers
        // ("#305"); they are catalogue bookkeeping, not part of the title.
        $song = Song::factory()->create([
            'title' => 'Jesus Shall Take The Highest Honour #305',
            'canonical_key' => 'jesus shall take the highest honour',
            'first_line_key' => null,
            'lyrics_plain' => null,
        ]);

        $log = MediaProcessingLog::factory()->livestream()->pending()->create();

        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id,
            'section_type' => ServiceSectionType::Song->value,
            'song_match_type' => ServiceSectionSongMatchType::Unmatched->value,
            'title' => 'Jesus shall take the highest honour',
            'needs_manual_review' => true,
            'metadata' => [
                'classification_mode' => 'audio_only',
                'song_title_hint' => 'Jesus shall take the highest honour',
                'review_flags' => ['unmatched_song_section'],
            ],
        ]);

        $this->planSong($log, $song->id);

        (new MatchSongsFromTranscript($log))->handle(
            app(SongLyricsMatchingService::class),
            app(StorageAdapterHelper::class),
            app(SongLyricOcrService::class),
            app(UnmatchedSongReviewApplicator::class),
        );

        $section->refresh();

        $match = $section->metadata['transcript_song_match'] ?? null;
        $this->assertIsArray($match);
        $this->assertSame($song->id, $match['song_id']);

        // Display fields lose the "#305"; the raw catalogue title stays in the
        // match evidence.
        $this->assertSame('Jesus Shall Take The Highest Honour', $section->title);
        $this->assertSame('Jesus Shall Take The Highest Honour', $section->metadata['song_title']);
        $this->assertSame('Jesus Shall Take The Highest Honour #305', $match['title']);
    }

    #[Test]
    public function it_does_not_pick_arbitrarily_between_songs_sharing_a_first_line(): void
    {
        // first_line_key is non-unique: two catalogued songs open identically.
        // Neither may be persisted on the key alone.
        foreach (['Amazing Grace', 'Amazing Grace (My Chains Are Gone)'] as $title) {
            Song::factory()->create([
                'title' => $title,
                'canonical_key' => strtolower($title),
                'first_line_key' => 'amazing grace how sweet the sound',
                'lyrics_plain' => null,
            ]);
        }

        $log = MediaProcessingLog::factory()->livestream()->pending()->create();

        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id,
            'section_type' => ServiceSectionType::Song->value,
            'song_match_type' => ServiceSectionSongMatchType::Unmatched->value,
            'needs_manual_review' => true,
            'metadata' => [
                'classification_mode' => 'audio_only',
                'song_title_hint' => 'Amazing grace how sweet the sound',
                'review_flags' => ['unmatched_song_section'],
            ],
        ]);

        (new MatchSongsFromTranscript($log))->handle(
            app(SongLyricsMatchingService::class),
            app(StorageAdapterHelper::class),
            app(SongLyricOcrService::class),
            app(UnmatchedSongReviewApplicator::class),
        );

        $section->refresh();

        $this->assertSame(ServiceSectionSongMatchType::Unmatched, $section->song_match_type);
        $this->assertArrayNotHasKey('transcript_song_match', $section->metadata->toArray());
    }

    #[Test]
    public function it_keeps_the_heard_title_when_match_confidence_is_below_the_writeback_threshold(): void
    {
        config(['media-processing.song_matching.title_writeback_min_confidence' => 0.99]);

        Song::factory()->create([
            'title' => 'His Mercy Is More',
            'canonical_key' => 'his mercy is more',
            'first_line_key' => 'what love could remember no wrongs we have done',
            'lyrics_plain' => null,
        ]);

        $log = MediaProcessingLog::factory()->livestream()->pending()->create();

        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id,
            'section_type' => ServiceSectionType::Song->value,
            'song_match_type' => ServiceSectionSongMatchType::Unmatched->value,
            'title' => 'What love could remember',
            'needs_manual_review' => true,
            'metadata' => [
                'classification_mode' => 'audio_only',
                'song_title_hint' => 'What love could remember no wrongs we have done',
                'review_flags' => ['unmatched_song_section'],
            ],
        ]);

        (new MatchSongsFromTranscript($log))->handle(
            app(SongLyricsMatchingService::class),
            app(StorageAdapterHelper::class),
            app(SongLyricOcrService::class),
            app(UnmatchedSongReviewApplicator::class),
        );

        $section->refresh();

        // The match is recorded, but a sub-threshold confidence must not
        // present a possibly wrong catalogue title as the display title.
        $this->assertSame('title_hint_first_line', $section->metadata['transcript_song_match']['match_source'] ?? null);
        $this->assertSame(ServiceSectionSongMatchType::Inferred, $section->song_match_type);
        $this->assertSame('What love could remember', $section->title);
        $this->assertArrayNotHasKey('song_title', $section->metadata->toArray());
        $this->assertSame(1, app(ReviewInboxQuery::class)->build()['counts']['sections']);
    }

    /**
     * The 2026-08-26 defect: the detector named a song twice for the same window and
     * disagreed with itself, then a 1.000-confidence match wrote the wrong catalogue
     * title over the heard one and broke the merge into the planned item. Confidence
     * cannot arbitrate that, so a flagged section keeps its heard title regardless.
     */
    #[Test]
    public function it_withholds_the_catalogue_title_when_the_section_contradicts_its_chapter_marker(): void
    {
        config(['media-processing.song_matching.title_writeback_min_confidence' => 0.5]);

        $song = Song::factory()->create([
            'title' => 'His Mercy Is More',
            'canonical_key' => 'his mercy is more',
            'first_line_key' => 'what love could remember no wrongs we have done',
            'lyrics_plain' => null,
        ]);

        $log = MediaProcessingLog::factory()->livestream()->pending()->create();

        $item = ChurchServiceItem::factory()->create([
            'title' => 'What love could remember',
            'song_id' => null,
        ]);

        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id,
            'section_type' => ServiceSectionType::Song->value,
            'song_match_type' => ServiceSectionSongMatchType::Unmatched->value,
            'church_service_item_id' => $item->id,
            'title' => 'What love could remember',
            'needs_manual_review' => true,
            'metadata' => [
                'classification_mode' => 'audio_only',
                'song_title_hint' => 'What love could remember no wrongs we have done',
                'review_flags' => [
                    'unmatched_song_section',
                    ServiceStructureValidator::FLAG_SONG_TITLE_MARKER_MISMATCH,
                ],
            ],
        ]);

        (new MatchSongsFromTranscript($log))->handle(
            app(SongLyricsMatchingService::class),
            app(StorageAdapterHelper::class),
            app(SongLyricOcrService::class),
            app(UnmatchedSongReviewApplicator::class),
        );

        $section->refresh();
        $item->refresh();

        // The match is still recorded — the guard withholds the title, not the evidence.
        $this->assertSame($song->id, $section->metadata['transcript_song_match']['song_id'] ?? null);
        $this->assertSame('What love could remember', $section->title);
        $this->assertArrayNotHasKey('song_title', $section->metadata->toArray());
        $this->assertSame(ServiceSectionSongMatchType::Inferred, $section->song_match_type);

        // The linked item keeps the heard title and gains no link.
        $this->assertSame('What love could remember', $item->title);
        $this->assertNull($item->song_id);

        // The disagreement is unresolved, so the flag and the review survive.
        $this->assertContains(
            ServiceStructureValidator::FLAG_SONG_TITLE_MARKER_MISMATCH,
            $section->metadata['review_flags'] ?? [],
        );
        $this->assertTrue($section->needs_manual_review);
    }

    #[Test]
    public function it_does_not_write_a_sub_threshold_match_to_the_linked_church_service_item(): void
    {
        config(['media-processing.song_matching.title_writeback_min_confidence' => 0.99]);

        Song::factory()->create([
            'title' => 'His Mercy Is More',
            'canonical_key' => 'his mercy is more',
            'first_line_key' => 'what love could remember no wrongs we have done',
            'lyrics_plain' => null,
        ]);

        $log = MediaProcessingLog::factory()->livestream()->pending()->create();

        $item = ChurchServiceItem::factory()->create([
            'title' => 'Song',
            'song_id' => null,
        ]);

        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id,
            'section_type' => ServiceSectionType::Song->value,
            'song_match_type' => ServiceSectionSongMatchType::Unmatched->value,
            'church_service_item_id' => $item->id,
            'title' => 'What love could remember',
            'needs_manual_review' => true,
            'metadata' => [
                'classification_mode' => 'audio_only',
                'song_title_hint' => 'What love could remember no wrongs we have done',
                'review_flags' => ['unmatched_song_section'],
            ],
        ]);

        (new MatchSongsFromTranscript($log))->handle(
            app(SongLyricsMatchingService::class),
            app(StorageAdapterHelper::class),
            app(SongLyricOcrService::class),
            app(UnmatchedSongReviewApplicator::class),
        );

        $section->refresh();
        $item->refresh();

        // The match is recorded on the section as evidence, but a sub-threshold
        // confidence must not commit the catalogue song to the linked item —
        // the review timeline derives the displayed title from item->song.
        $this->assertSame('title_hint_first_line', $section->metadata['transcript_song_match']['match_source'] ?? null);
        $this->assertNull($item->song_id);
        $this->assertSame('Song', $item->title);
    }

    #[Test]
    public function it_updates_a_livestream_owned_item_title_and_song_id_on_match(): void
    {
        $song = Song::factory()->create([
            'title' => 'In Christ Alone',
            'canonical_key' => 'in christ alone',
            'lyrics_plain' => null,
        ]);

        $log = MediaProcessingLog::factory()->livestream()->pending()->create();

        $item = ChurchServiceItem::factory()->livestream()->create([
            'title' => 'Song',
            'song_id' => null,
        ]);

        $section = $this->unmatchedSongSectionFor($log, $item, 'In Christ Alone');

        $this->planSong($log, $song->id);

        $this->runSongMatching($log);

        $section->refresh();
        $item->refresh();

        $this->assertSame(ServiceSectionSongMatchType::Confirmed, $section->song_match_type);
        $this->assertSame($song->id, $item->song_id);
        $this->assertSame('In Christ Alone', $item->title, 'The run authored this item, so the match owns its title.');
    }

    #[Test]
    public function a_run_item_drops_a_song_its_rematched_section_only_infers(): void
    {
        $heard = Song::factory()->create(['title' => 'Behold Our God', 'canonical_key' => 'behold our god', 'lyrics_plain' => null]);
        $earlier = Song::factory()->create(['title' => 'All glory be to Christ', 'canonical_key' => 'all glory be to christ', 'lyrics_plain' => null]);

        $log = MediaProcessingLog::factory()->livestream()->pending()->create();
        $item = ChurchServiceItem::factory()->livestream()->create(['title' => 'All glory be to Christ', 'song_id' => $earlier->id]);
        $section = $this->unmatchedSongSectionFor($log, $item, 'Behold Our God');
        $section->forceFill(['title' => 'Behold Our God'])->save();

        $this->runSongMatching($log);

        $section->refresh();
        $item->refresh();

        $this->assertSame(ServiceSectionSongMatchType::Inferred, $section->song_match_type, 'One source alone infers.');
        $this->assertNull($item->song_id, 'The run wrote this item from an earlier binding; an inferred match may not keep it there.');
        $this->assertSame('Behold Our God', $item->title);
        $this->assertSame($heard->id, $section->resolvedSongId());
    }

    #[Test]
    public function an_uncatalogued_song_stays_unbound_despite_an_older_title_in_its_item_evidence(): void
    {
        $other = Song::factory()->create([
            'title' => "Nobody's A Nobody", 'canonical_key' => 'nobodys a nobody',
            'first_line_key' => "nobody's a nobody,",
            'lyrics_plain' => "Nobody's a nobody,\nbelieve me 'cause it's true!\nBut did you know I'm special,\nIn fact I'm quite unique!",
        ]);
        $log = MediaProcessingLog::factory()->livestream()->pending()->create();
        $item = ChurchServiceItem::factory()->livestream()->create([
            'title' => 'Did You Know?', 'song_id' => $other->id,
            'metadata' => ['source_evidence' => ['livestream' => ['titles' => ['Did You Know?', "Nobody's A Nobody"]]]],
        ]);
        $section = $this->unmatchedSongSectionFor($log, $item, 'Did You Know?');
        $section->forceFill(['title' => 'Did You Know?'])->save();

        $this->runSongMatching($log);

        $this->assertNull($section->fresh()->resolvedSongId());
        $this->assertNull($item->fresh()->song_id);
        $this->assertSame('Did You Know?', $item->fresh()->title);
        $this->assertTrue($section->fresh()->needs_manual_review);
    }

    #[Test]
    public function a_run_item_drops_a_song_its_rematched_section_no_longer_matches(): void
    {
        $earlier = Song::factory()->create(['title' => 'Almighty Lord Most High', 'canonical_key' => 'almighty lord most high', 'lyrics_plain' => null]);

        $log = MediaProcessingLog::factory()->livestream()->pending()->create();
        $item = ChurchServiceItem::factory()->livestream()->create(['title' => 'Almighty Lord Most High', 'song_id' => $earlier->id]);
        $section = $this->unmatchedSongSectionFor($log, $item, 'Nothing In The Catalogue');
        $section->forceFill(['title' => 'Nothing In The Catalogue'])->save();

        $this->runSongMatching($log);

        $section->refresh();
        $item->refresh();

        $this->assertNull($item->song_id);
        $this->assertSame('Nothing In The Catalogue', $item->title);
        $this->assertNull($section->resolvedSongId());
    }

    #[Test]
    public function a_run_item_keeps_a_song_a_person_linked(): void
    {
        $chosen = Song::factory()->create(['title' => 'Who has held the oceans', 'canonical_key' => 'who has held the oceans', 'lyrics_plain' => null]);

        $log = MediaProcessingLog::factory()->livestream()->pending()->create();
        $item = ChurchServiceItem::factory()->livestream()->create([
            'title' => 'Who has held the oceans',
            'song_id' => $chosen->id,
            'metadata' => ['linked_song_canonical_key' => 'who has held the oceans'],
        ]);
        $this->unmatchedSongSectionFor($log, $item, 'Nothing In The Catalogue');

        $this->runSongMatching($log);

        $this->assertSame($chosen->id, $item->refresh()->song_id);
    }

    #[Test]
    public function a_run_item_keeps_a_song_an_independent_source_later_attested(): void
    {
        $attested = Song::factory()->create(['title' => 'All glory be to Christ', 'canonical_key' => 'all glory be to christ', 'lyrics_plain' => null]);

        $log = MediaProcessingLog::factory()->livestream()->pending()->create();
        // The run wrote the item first, so `source` still reads livestream; OpenLP attested it since.
        $item = ChurchServiceItem::factory()->livestream()->create([
            'title' => 'All glory be to Christ',
            'song_id' => $attested->id,
            'metadata' => ['source_evidence' => [
                'livestream' => ['recorded_at' => '2020-03-22T10:00:00Z'],
                'openlp' => ['recorded_at' => '2020-03-22T10:00:00Z'],
            ]],
        ]);
        $this->unmatchedSongSectionFor($log, $item, 'Nothing In The Catalogue');

        $this->runSongMatching($log);

        $item->refresh();

        $this->assertSame($attested->id, $item->song_id, 'OpenLP attested this song; a failed transcript match is no evidence against it.');
        $this->assertSame('All glory be to Christ', $item->title);
    }

    #[Test]
    public function it_leaves_an_order_of_service_item_untouched(): void
    {
        Song::factory()->create([
            'title' => 'In Christ Alone',
            'canonical_key' => 'in christ alone',
            'lyrics_plain' => null,
        ]);

        $log = MediaProcessingLog::factory()->livestream()->pending()->create();

        $item = ChurchServiceItem::factory()->create([
            'title' => 'In Christ Alone (My Hope Is Found)',
            'song_id' => null,
            'source' => ChurchServiceItemSource::OpenLp->value,
        ]);

        $section = $this->unmatchedSongSectionFor($log, $item, 'In Christ Alone');

        $this->planSong($log, (int) Song::query()->latest('id')->value('id'));

        $this->runSongMatching($log);

        $section->refresh();
        $item->refresh();

        $this->assertSame(ServiceSectionSongMatchType::Confirmed, $section->song_match_type);
        $this->assertSame(
            'In Christ Alone (My Hope Is Found)',
            $item->title,
            'OpenLP identifies songs more reliably than audio matching, so its title stands.',
        );

        // The song link is a merge decision, so it belongs to the projection and
        // its authority rules. Writing it here would also let the next projection
        // read this id back as independent corroboration of the same match.
        $this->assertNull(
            $item->song_id,
            'The audio match must not attribute a catalogue song to a planned item behind the merge.',
        );
    }

    private function unmatchedSongSectionFor(
        MediaProcessingLog $log,
        ChurchServiceItem $item,
        string $titleHint,
    ): ServiceSection {
        return ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id,
            'section_type' => ServiceSectionType::Song->value,
            'song_match_type' => ServiceSectionSongMatchType::Unmatched->value,
            'church_service_item_id' => $item->id,
            'needs_manual_review' => true,
            'metadata' => [
                'classification_mode' => 'audio_only',
                'song_title_hint' => $titleHint,
                'review_flags' => ['unmatched_song_section'],
            ],
        ]);
    }

    /**
     * Put the song in the run's order of service as a planned (OpenLP) item: the second
     * independent source a test needs when its subject is not identity corroboration itself.
     */
    private function planSong(MediaProcessingLog $log, int $songId): void
    {
        if ($log->church_service_id === null) {
            $log->forceFill(['church_service_id' => ChurchService::factory()->create()->id])->save();
        }

        ChurchServiceItem::factory()->create([
            'church_service_id' => $log->church_service_id,
            'source' => ChurchServiceItemSource::OpenLp->value,
            'song_id' => $songId,
        ]);
    }

    private function runSongMatching(MediaProcessingLog $log): void
    {
        (new MatchSongsFromTranscript($log))->handle(
            app(SongLyricsMatchingService::class),
            app(StorageAdapterHelper::class),
            app(SongLyricOcrService::class),
            app(UnmatchedSongReviewApplicator::class),
        );
    }

    // ---- Title-hint fuzzy fallback ----

    #[Test]
    public function it_falls_back_to_fuzzy_lyrics_matching_when_canonical_key_has_no_result(): void
    {
        $song = Song::factory()->create([
            'title' => 'How Great Thou Art',
            'canonical_key' => 'how great thou art',
            'lyrics_plain' => 'O Lord my God when I in awesome wonder consider all the worlds thy hands have made',
        ]);

        $log = MediaProcessingLog::factory()->livestream()->pending()->create();

        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id,
            'section_type' => ServiceSectionType::Song->value,
            'song_match_type' => ServiceSectionSongMatchType::Unmatched->value,
            'needs_manual_review' => true,
            'metadata' => [
                'classification_mode' => 'audio_only',
                // Hint doesn't exactly match the canonical key.
                'song_title_hint' => 'O Lord my God when I in awesome wonder',
                'review_flags' => ['unmatched_song_section'],
            ],
        ]);

        $this->planSong($log, $song->id);

        (new MatchSongsFromTranscript($log))->handle(
            app(SongLyricsMatchingService::class),
            app(StorageAdapterHelper::class),
            app(SongLyricOcrService::class),
            app(UnmatchedSongReviewApplicator::class),
        );

        $section->refresh();

        // Fuzzy match should have found the song via lyrics_plain.
        $this->assertSame(ServiceSectionSongMatchType::Confirmed, $section->song_match_type);

        $match = $section->metadata['transcript_song_match'] ?? null;
        $this->assertIsArray($match);
        $this->assertSame($song->id, $match['song_id']);
    }

    // ---- Transcript-to-lyrics fallback removal ----

    #[Test]
    public function it_leaves_a_lyric_like_service_transcript_unmatched_when_title_hint_and_ocr_fail(): void
    {
        Config::set('media-processing.song_matching.ocr_enabled', false);

        Song::factory()->create([
            'title' => 'To God Be the Glory',
            'canonical_key' => 'to god be the glory',
            'lyrics_plain' => 'To God be the glory great things he hath done so loved he the world that he gave us his son',
        ]);

        $log = MediaProcessingLog::factory()->livestream()->pending()->create();
        $transcriptPath = 'temp/service_transcript_'.$log->processing_id.'.json';
        Storage::disk('local')->put($transcriptPath, json_encode([
            'cues' => [
                ['start' => 100.0, 'end' => 180.0, 'text' => 'To God be the glory great things he hath done so loved he the world'],
            ],
            'duration' => 180.0,
            'source' => 'mock',
        ], JSON_THROW_ON_ERROR));
        $log->putServiceTranscriptPath($transcriptPath);

        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id,
            'section_type' => ServiceSectionType::Song->value,
            'song_match_type' => ServiceSectionSongMatchType::Unmatched->value,
            'start_time' => 100.0,
            'end_time' => 180.0,
            'needs_manual_review' => true,
            'metadata' => [
                'classification_mode' => 'llm_structure',
                'review_flags' => ['unmatched_song_section'],
            ],
        ]);

        (new MatchSongsFromTranscript($log))->handle(
            app(SongLyricsMatchingService::class),
            app(StorageAdapterHelper::class),
            app(SongLyricOcrService::class),
            app(UnmatchedSongReviewApplicator::class),
        );

        $section->refresh();

        $this->assertSame(ServiceSectionSongMatchType::Unmatched, $section->song_match_type);
        $this->assertArrayNotHasKey('transcript_song_match', $section->metadata->toArray());
        $this->assertContains('unmatched_song_section', $section->metadata['review_flags'] ?? []);
        $this->assertTrue($section->needs_manual_review);
    }

    #[Test]
    public function it_re_runs_unmatched_song_review_applicator_after_matching(): void
    {
        $song = Song::factory()->create([
            'title' => 'And Can It Be',
            'canonical_key' => 'and can it be',
            'lyrics_plain' => null,
        ]);

        $churchService = ChurchService::factory()->create();
        $log = MediaProcessingLog::factory()->livestream()->pending()->create([
            'church_service_id' => $churchService->id,
        ]);

        $unmatchedSection = ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id,
            'section_type' => ServiceSectionType::Song->value,
            'song_match_type' => ServiceSectionSongMatchType::Unmatched->value,
            'needs_manual_review' => true,
            'metadata' => [
                'classification_mode' => 'audio_only',
                'song_title_hint' => 'And Can It Be',
                'review_flags' => ['unmatched_song_section'],
            ],
        ]);

        $this->planSong($log, $song->id);

        (new MatchSongsFromTranscript($log))->handle(
            app(SongLyricsMatchingService::class),
            app(StorageAdapterHelper::class),
            app(SongLyricOcrService::class),
            app(UnmatchedSongReviewApplicator::class),
        );

        $unmatchedSection->refresh();

        // The section should now be inferred and the unmatched review flag cleared.
        $this->assertSame(ServiceSectionSongMatchType::Confirmed, $unmatchedSection->song_match_type);
        $this->assertNotContains('unmatched_song_section', $unmatchedSection->metadata['review_flags'] ?? []);

        // The church service review state should have been refreshed.
        $churchService->refresh();
        $this->assertFalse($churchService->needs_review);
    }

    // ---- No match available ----

    #[Test]
    public function it_leaves_section_unmatched_when_no_catalog_song_matches_title_hint(): void
    {
        Song::factory()->create([
            'title' => 'Completely Different Song',
            'canonical_key' => 'completely different song',
            'lyrics_plain' => null,
        ]);

        $log = MediaProcessingLog::factory()->livestream()->pending()->create();

        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id,
            'section_type' => ServiceSectionType::Song->value,
            'song_match_type' => ServiceSectionSongMatchType::Unmatched->value,
            'needs_manual_review' => true,
            'metadata' => [
                'classification_mode' => 'audio_only',
                'song_title_hint' => 'Unknown Hymn Not In Catalog',
                'review_flags' => ['unmatched_song_section'],
            ],
        ]);

        (new MatchSongsFromTranscript($log))->handle(
            app(SongLyricsMatchingService::class),
            app(StorageAdapterHelper::class),
            app(SongLyricOcrService::class),
            app(UnmatchedSongReviewApplicator::class),
        );

        $section->refresh();

        // Section remains unmatched.
        $this->assertSame(ServiceSectionSongMatchType::Unmatched, $section->song_match_type);
        $this->assertNull($section->metadata['transcript_song_match'] ?? null);
    }

    // ---- OCR matching strategy ----

    #[Test]
    public function it_matches_via_ocr_when_title_hint_absent_and_ocr_enabled(): void
    {
        Config::set('media-processing.song_matching.ocr_enabled', true);

        $song = Song::factory()->create([
            'title' => 'Come People of the Risen King',
            'canonical_key' => 'come people of the risen king',
            'lyrics_plain' => 'Come people of the risen King who delight in songs of praising',
        ]);

        $sourceFile = 'temp/service_source.mp4';
        Storage::disk('local')->put($sourceFile, 'fake-video-content');

        $log = MediaProcessingLog::factory()->livestream()->pending()->create([
            'source_file_path' => $sourceFile,
        ]);
        $log->putServiceTranscriptPath('service-transcripts/looped.normalized.json', [], [
            (new SuspectTranscriptBlock(
                start: 200.0,
                end: 320.0,
                reason: SuspectTranscriptBlock::REASON_REPEATED_PHRASE,
                words: 120,
                wordsPerMinute: 60.0,
                phrase: 'unrelated looping words',
                repeats: 20,
            ))->toArray(),
        ]);

        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id,
            'section_type' => ServiceSectionType::Song->value,
            'song_match_type' => ServiceSectionSongMatchType::Unmatched->value,
            'start_time' => 200.0,
            'end_time' => 400.0,
            'needs_manual_review' => true,
            'metadata' => [
                'classification_mode' => 'audio_only',
                'review_flags' => ['unmatched_song_section'],
            ],
        ]);

        $ocrText = 'Come people of the risen King who delight in songs of praising';

        $this->mock(SongLyricOcrService::class, function (MockInterface $mock) use ($ocrText): void {
            $mock->shouldReceive('extractLyricsSamples')
                ->once()
                ->andReturn([$ocrText]);
        });

        $this->planSong($log, $song->id);

        (new MatchSongsFromTranscript($log))->handle(
            app(SongLyricsMatchingService::class),
            app(StorageAdapterHelper::class),
            app(SongLyricOcrService::class),
            app(UnmatchedSongReviewApplicator::class),
        );

        $section->refresh();

        $this->assertSame(ServiceSectionSongMatchType::Confirmed, $section->song_match_type);
        $this->assertSame($ocrText, $section->metadata['song_ocr_text'] ?? null);

        $match = $section->metadata['transcript_song_match'] ?? null;
        $this->assertIsArray($match);
        $this->assertSame($song->id, $match['song_id']);
        $this->assertSame('ocr', $match['match_source']);
        $this->assertNotContains('song_identity_unverified_from_suspect_transcript', $section->metadata['review_flags'] ?? []);
    }

    #[Test]
    public function it_skips_ocr_when_ocr_is_disabled(): void
    {
        Config::set('media-processing.song_matching.ocr_enabled', false);

        $log = MediaProcessingLog::factory()->livestream()->pending()->create();

        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id,
            'section_type' => ServiceSectionType::Song->value,
            'song_match_type' => ServiceSectionSongMatchType::Unmatched->value,
            'metadata' => ['classification_mode' => 'audio_only'],
        ]);

        $mockOcr = $this->mock(SongLyricOcrService::class, function (MockInterface $mock): void {
            $mock->shouldNotReceive('extractLyricsSamples');
        });

        (new MatchSongsFromTranscript($log))->handle(
            app(SongLyricsMatchingService::class),
            app(StorageAdapterHelper::class),
            $mockOcr,
            app(UnmatchedSongReviewApplicator::class),
        );

        // OCR was skipped (Mockery's shouldNotReceive guards the call), so the
        // section stays unmatched rather than gaining an OCR-derived match.
        $this->assertSame(
            ServiceSectionSongMatchType::Unmatched,
            $section->refresh()->song_match_type,
        );
    }

    // ---- Inferred sections still flagged as unmatched are rescued ----

    #[Test]
    public function it_processes_inferred_sections_that_still_carry_the_unmatched_review_flag(): void
    {
        Config::set('media-processing.song_matching.ocr_enabled', true);

        $song = Song::factory()->create([
            'title' => 'In Christ Alone',
            'canonical_key' => 'in christ alone',
            'lyrics_plain' => 'In Christ alone my hope is found He is my light my strength my song',
        ]);

        $sourceFile = 'temp/service_source.mp4';
        Storage::disk('local')->put($sourceFile, 'fake-video-content');

        $log = MediaProcessingLog::factory()->livestream()->pending()->create([
            'source_file_path' => $sourceFile,
        ]);

        $item = ChurchServiceItem::factory()->create([
            'title' => 'In Christ Alone',
            'song_id' => null,
        ]);

        // OoS alignment inferred a positional label but found no catalog-backed
        // evidence, so the unmatched review flag is still present.
        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id,
            'section_type' => ServiceSectionType::Song->value,
            'song_match_type' => ServiceSectionSongMatchType::Inferred->value,
            'church_service_item_id' => $item->id,
            'start_time' => 200.0,
            'end_time' => 400.0,
            'needs_manual_review' => true,
            'metadata' => [
                'classification_mode' => 'audio_only',
                'review_flags' => ['song_alignment_inferred', 'unmatched_song_section'],
                'review_reason' => 'song_alignment_inferred',
            ],
        ]);

        $ocrText = 'In Christ alone my hope is found He is my light my strength my song';

        $this->mock(SongLyricOcrService::class, function (MockInterface $mock) use ($ocrText): void {
            $mock->shouldReceive('extractLyricsSamples')->once()->andReturn([$ocrText]);
        });

        $this->planSong($log, $song->id);

        (new MatchSongsFromTranscript($log))->handle(
            app(SongLyricsMatchingService::class),
            app(StorageAdapterHelper::class),
            app(SongLyricOcrService::class),
            app(UnmatchedSongReviewApplicator::class),
        );

        $section->refresh();
        $item->refresh();

        $match = $section->metadata['transcript_song_match'] ?? null;
        $this->assertIsArray($match);
        $this->assertSame($song->id, $match['song_id']);
        $this->assertSame('ocr', $match['match_source']);

        // The unmatched flag is cleared, but the positional-inference flag is kept
        // so a human still reviews the section.
        $this->assertNotContains('unmatched_song_section', $section->metadata['review_flags'] ?? []);
        $this->assertContains('song_alignment_inferred', $section->metadata['review_flags'] ?? []);
        $this->assertTrue($section->needs_manual_review);

        // The planned item is left alone: the song link is a merge decision, and
        // the refining projection applies it from the confirmed section.
        $this->assertNull($item->song_id);
    }

    #[Test]
    public function it_does_not_process_inferred_sections_without_the_unmatched_review_flag(): void
    {
        Song::factory()->create([
            'title' => 'Amazing Grace',
            'canonical_key' => 'amazing grace',
            'lyrics_plain' => null,
        ]);

        $log = MediaProcessingLog::factory()->livestream()->pending()->create();

        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id,
            'section_type' => ServiceSectionType::Song->value,
            'song_match_type' => ServiceSectionSongMatchType::Inferred->value,
            'needs_manual_review' => false,
            'metadata' => [
                'classification_mode' => 'audio_only',
                'song_title_hint' => 'Amazing Grace',
            ],
        ]);

        (new MatchSongsFromTranscript($log))->handle(
            app(SongLyricsMatchingService::class),
            app(StorageAdapterHelper::class),
            app(SongLyricOcrService::class),
            app(UnmatchedSongReviewApplicator::class),
        );

        $section->refresh();

        // Already-resolved inferred sections are left untouched even though a
        // matching title hint exists.
        $this->assertNull($section->metadata['transcript_song_match'] ?? null);
    }

    // ---- Regression: confirmed sections are not processed ----

    #[Test]
    public function it_does_not_process_sections_that_are_already_confirmed(): void
    {
        $song = Song::factory()->create([
            'title' => 'Already Matched Song',
            'canonical_key' => 'already matched song',
            'lyrics_plain' => null,
        ]);

        $log = MediaProcessingLog::factory()->livestream()->pending()->create();

        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id,
            'section_type' => ServiceSectionType::Song->value,
            'song_match_type' => ServiceSectionSongMatchType::Confirmed->value,
            'needs_manual_review' => false,
            'metadata' => [
                'classification_mode' => 'audio_only',
                'song_title_hint' => 'Already Matched Song',
            ],
        ]);

        (new MatchSongsFromTranscript($log))->handle(
            app(SongLyricsMatchingService::class),
            app(StorageAdapterHelper::class),
            app(SongLyricOcrService::class),
            app(UnmatchedSongReviewApplicator::class),
        );

        $section->refresh();

        // Should still be confirmed, not downgraded to inferred.
        $this->assertSame(ServiceSectionSongMatchType::Confirmed, $section->song_match_type);
        $this->assertNull($section->metadata['transcript_song_match'] ?? null);
    }

    // ---- LLM-first primary mode ----

    #[Test]
    public function it_confirms_an_llm_proposed_song_title_without_rerunning_oos_alignment_in_primary_mode(): void
    {
        config([
            'media-processing.service_structure.mode' => 'primary',
            'media-processing.song_matching.title_writeback_min_confidence' => 1.0,
        ]);

        $song = Song::factory()->create([
            'title' => 'Praise My Soul the King of Heaven',
            'canonical_key' => 'praise my soul the king of heaven',
            'lyrics_plain' => null,
        ]);

        $churchService = ChurchService::factory()->create();
        $item = ChurchServiceItem::factory()->create([
            'church_service_id' => $churchService->id,
            'type' => 'songs',
            'song_id' => null,
        ]);
        $log = MediaProcessingLog::factory()->livestream()->pending()->create([
            'church_service_id' => $churchService->id,
        ]);

        // The shape DetectServiceStructure persists: LLM anchoring already on
        // the section, the sung title carried as the first-choice hint.
        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id,
            'section_type' => ServiceSectionType::Song->value,
            'song_match_type' => null,
            'church_service_item_id' => $item->id,
            'needs_manual_review' => false,
            'metadata' => [
                'classification_mode' => 'llm_structure',
                'song_title' => 'Praise My Soul the King of Heaven',
                'song_title_hint' => 'Praise My Soul the King of Heaven',
                'review_flags' => [],
            ],
        ]);

        $this->planSong($log, $song->id);

        (new MatchSongsFromTranscript($log))->handle(
            app(SongLyricsMatchingService::class),
            app(StorageAdapterHelper::class),
            app(SongLyricOcrService::class),
            app(UnmatchedSongReviewApplicator::class),
        );

        $section->refresh();

        $this->assertSame(ServiceSectionSongMatchType::Confirmed, $section->song_match_type);
        $match = $section->metadata['transcript_song_match'] ?? null;
        $this->assertIsArray($match);
        $this->assertSame($song->id, $match['song_id']);
        $this->assertSame('title_hint_canonical', $match['match_source']);

        $log->forceFill(['status' => 'completed'])->save();

        $this->assertSame(0, app(ReviewInboxQuery::class)->build()['counts']['sections']);

        // The song link reaches the planned item through the refining projection,
        // not from this job — see LivestreamChurchServiceProjectionServiceTest's
        // end-to-end cover of the confirmed-section gap fill.
        $this->assertNull($item->refresh()->song_id);
    }

    #[Test]
    public function it_flags_a_song_that_stays_unmatched_for_review(): void
    {
        config(['media-processing.service_structure.mode' => 'primary']);
        Config::set('media-processing.song_matching.ocr_enabled', false);

        $log = MediaProcessingLog::factory()->livestream()->pending()->create();

        // An LLM-proposed title with no catalogue counterpart: every matching
        // strategy fails, so the section must still reach manual review.
        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id,
            'section_type' => ServiceSectionType::Song->value,
            'song_match_type' => null,
            'needs_manual_review' => false,
            'metadata' => [
                'classification_mode' => 'llm_structure',
                'song_title' => 'A Hymn Nobody Has Catalogued',
                'song_title_hint' => 'A Hymn Nobody Has Catalogued',
                'review_flags' => [],
            ],
        ]);

        (new MatchSongsFromTranscript($log))->handle(
            app(SongLyricsMatchingService::class),
            app(StorageAdapterHelper::class),
            app(SongLyricOcrService::class),
            app(UnmatchedSongReviewApplicator::class),
        );

        $section->refresh();

        $this->assertTrue($section->needs_manual_review);
        $this->assertSame(ServiceSectionSongMatchType::Unmatched, $section->song_match_type);
        $this->assertContains('unmatched_song_section', $section->metadata['review_flags'] ?? []);
        $this->assertSame('unmatched_song_section', $section->metadata['review_reason'] ?? null);
    }
}
