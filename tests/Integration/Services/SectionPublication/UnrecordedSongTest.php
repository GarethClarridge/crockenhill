<?php

declare(strict_types=1);

namespace Tests\Integration\Services\SectionPublication;

use App\Actions\MarkPlayedRecordingSongs;
use App\Enums\ServiceSectionSongMatchType;
use App\Enums\ServiceSectionType;
use App\Jobs\MatchSongsFromTranscript;
use App\Models\ChurchService;
use App\Models\ChurchServiceItem;
use App\Models\MediaProcessingLog;
use App\Models\ServiceSection;
use App\Models\Song;
use App\Services\ChurchService\SectionPublication\SongPublicationHandler;
use App\Services\ChurchService\SectionPublication\UnrecordedSong;
use App\Services\ChurchService\Structure\ServiceStructureValidator;
use App\Support\SongCatalogueTitlePolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\AudioTimelineFixture;
use Tests\TestCase;

/**
 * Operator 11-04 (item 7): a song with no sung audio keeps its title in the order of service but
 * makes no clip. The 14 such sections are the hymn's announcement, after which the recording
 * ends (1068, 1381 …) or the feed carries digital zero while it is sung (1377 §4781, 18423).
 */
class UnrecordedSongTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        config(['media-processing.storage.service_artifact_disk' => 'local']);
    }

    /** 1381 §167073: "Just As I Am" announced, and the recording stops 2 s later. */
    #[Test]
    public function an_announced_song_the_recording_ends_after_makes_no_clip(): void
    {
        $section = $this->song(start: 1711.0, end: 1739.7, recordingEnd: 1741.8, music: 0.02);

        $this->assertSame('recording_ends', app(UnrecordedSong::class)->observe($section)['reason'] ?? null);
        $this->assertFalse(app(SongPublicationHandler::class)->isEligible($section));
    }

    /** 1377 §4781: the announcement, then 123 s of digital zero while the hymn is sung, then the prayer. */
    #[Test]
    public function an_announced_song_sung_over_a_muted_feed_makes_no_clip(): void
    {
        $section = $this->song(start: 4228.1, end: 4244.5, recordingEnd: 4400.0, music: 0.01, zeros: [4244.5, 4368.0]);

        $this->assertSame('feed_muted', app(UnrecordedSong::class)->observe($section)['reason'] ?? null);
        $this->assertFalse(app(SongPublicationHandler::class)->isEligible($section));
    }

    #[Test]
    public function a_muted_song_with_live_audio_at_both_ends_makes_no_clip(): void
    {
        $section = $this->song(start: 100.0, end: 318.0, recordingEnd: 500.0, music: 0.01, zeros: [117.0, 310.0]);

        $this->assertSame('feed_muted', app(UnrecordedSong::class)->observe($section)['reason'] ?? null);
        $this->assertFalse(app(SongPublicationHandler::class)->isEligible($section));
    }

    #[Test]
    public function a_partial_dropout_leaves_a_possible_unaccompanied_song_for_review(): void
    {
        $section = $this->song(start: 100.0, end: 318.0, recordingEnd: 500.0, music: 0.01, zeros: [117.0, 160.0]);

        $this->assertNull(app(UnrecordedSong::class)->observe($section));
    }

    #[Test]
    public function a_brief_music_window_before_a_sustained_dropout_does_not_make_a_song_clip(): void
    {
        $section = $this->song(start: 100.0, end: 300.0, recordingEnd: 500.0, music: 0.8,
            zeros: [125.0, 295.0], musicEnd: 105.0, dropoutLevel: '-90.0');

        $this->assertSame('feed_muted', app(UnrecordedSong::class)->observe($section)['reason'] ?? null);
        $this->assertFalse(app(SongPublicationHandler::class)->isEligible($section));
    }

    #[Test]
    public function a_recorded_verse_before_a_long_dropout_stays_for_review(): void
    {
        $section = $this->song(start: 100.0, end: 300.0, recordingEnd: 500.0, music: 0.8,
            zeros: [140.0, 300.0], musicEnd: 140.0);

        $this->assertNull(app(UnrecordedSong::class)->observe($section));
    }

    /** 1252's "Happy Birthday": no music to the classifier, but sung, and the service goes on. */
    #[Test]
    public function a_song_without_music_the_service_continues_after_keeps_its_clip(): void
    {
        $section = $this->song(start: 285.7, end: 316.0, recordingEnd: 4000.0, music: 0.15);

        $this->assertNull(app(UnrecordedSong::class)->observe($section));
        $this->assertTrue(app(SongPublicationHandler::class)->isEligible($section));
    }

    /** A song heard as music whose recording ends with it is a recorded song. */
    #[Test]
    public function a_song_with_music_the_recording_ends_after_keeps_its_clip(): void
    {
        $section = $this->song(start: 1500.0, end: 1700.0, recordingEnd: 1701.0, music: 0.8);

        $this->assertNull(app(UnrecordedSong::class)->observe($section));
        $this->assertTrue(app(SongPublicationHandler::class)->isEligible($section));
    }

    /** A pause of digital zero shorter than a dropout is not a muted feed. */
    #[Test]
    public function a_short_run_of_digital_zero_after_the_song_is_not_a_muted_feed(): void
    {
        $section = $this->song(start: 4228.1, end: 4244.5, recordingEnd: 4400.0, music: 0.01, zeros: [4244.5, 4254.5]);

        $this->assertNull(app(UnrecordedSong::class)->observe($section));
    }

    /** A run with no classifier timeline has nothing to judge music by. */
    #[Test]
    public function a_run_without_a_timeline_is_not_judged(): void
    {
        $section = $this->song(start: 1711.0, end: 1739.7, recordingEnd: 1741.8, music: null);

        $this->assertNull(app(UnrecordedSong::class)->observe($section));
        $this->assertTrue(app(SongPublicationHandler::class)->isEligible($section));
    }

    /**
     * 1029 §1404: the sermon, "Introduction to a hymn", and the recording ends. The detector
     * typed the announcement as filler over the hymn's own item and asked whether it was a song.
     */
    #[Test]
    public function the_announcement_of_a_song_never_recorded_is_not_asked_about(): void
    {
        $section = $this->announcement(recordingEnd: 1741.8, music: 0.02);

        $this->artisan('services:recompute-section-review-flags', ['--execute' => true])->assertSuccessful();

        $section->refresh();
        $this->assertSame([], $section->metadata->toArray()['review_flags'] ?? []);
        $this->assertFalse($section->needs_manual_review);
        $this->assertSame(ServiceSectionType::Other, $section->section_type);
    }

    /** A fresh run settles it in the song step, after structure detection. */
    #[Test]
    public function song_matching_settles_the_announcement_on_a_fresh_run(): void
    {
        $section = $this->announcement(recordingEnd: 1741.8, music: 0.02);

        app()->call([new MatchSongsFromTranscript($section->processingLog), 'handle']);

        $this->assertFalse($section->refresh()->needs_manual_review);
        $this->assertSame([], $section->metadata->toArray()['review_flags'] ?? []);
    }

    #[Test]
    public function an_announcement_the_service_continues_after_is_still_asked_about(): void
    {
        $section = $this->announcement(recordingEnd: 4000.0, music: 0.02);

        $this->artisan('services:recompute-section-review-flags', ['--execute' => true])->assertSuccessful();

        $this->assertTrue($section->refresh()->needs_manual_review);
    }

    #[Test]
    public function an_announcement_with_music_in_it_is_still_asked_about(): void
    {
        $section = $this->announcement(recordingEnd: 1741.8, music: 0.8);

        $this->artisan('services:recompute-section-review-flags', ['--execute' => true])->assertSuccessful();

        $this->assertTrue($section->refresh()->needs_manual_review);
    }

    /**
     * E26: no clip, so nothing about a clip is a question. Which song it was still counts in
     * the service record, so an identity doubt stays.
     */
    #[Test]
    public function a_song_never_recorded_asks_nothing_about_a_clip(): void
    {
        $section = $this->song(start: 1711.0, end: 1739.7, recordingEnd: 1741.8, music: 0.02);
        $section->forceFill(['needs_manual_review' => true, 'metadata' => [
            'review_flags' => [ServiceStructureValidator::FLAG_MICRO_SECTION, ServiceStructureValidator::FLAG_LOW_CONFIDENCE],
            'song_publication_review' => ['reasons' => [['kind' => 'short_song_clip', 'detail' => 'Short.']], 'decided_at' => '2026-11-01T00:00:00Z'],
        ]])->save();

        $this->artisan('services:recompute-section-review-flags', ['--execute' => true])->assertSuccessful();

        $section->refresh();
        $this->assertSame([], $section->metadata->toArray()['review_flags'] ?? []);
        $this->assertArrayNotHasKey('song_publication_review', $section->metadata->toArray());
        $this->assertFalse($section->needs_manual_review);
    }

    /** A publication-review reason is asked on the dashboard whether or not the section is held. */
    #[Test]
    public function the_stored_pass_reaches_a_publication_review_on_an_unheld_section(): void
    {
        $section = $this->song(start: 1711.0, end: 1739.7, recordingEnd: 1741.8, music: 0.02);
        $section->forceFill(['needs_manual_review' => false, 'metadata' => [
            'song_publication_review' => ['reasons' => [['kind' => 'short_song_clip', 'detail' => 'Short.']], 'decided_at' => '2026-11-01T00:00:00Z'],
        ]])->save();

        $this->artisan('services:recompute-section-review-flags', ['--execute' => true])->assertSuccessful();

        $this->assertArrayNotHasKey('song_publication_review', $section->refresh()->metadata->toArray());
    }

    #[Test]
    public function an_identity_doubt_stays_on_a_song_never_recorded(): void
    {
        $section = $this->song(start: 1711.0, end: 1739.7, recordingEnd: 1741.8, music: 0.02);
        $flags = [ServiceStructureValidator::FLAG_MICRO_SECTION, SongCatalogueTitlePolicy::FLAG_IDENTITY_SINGLE_SOURCE];
        $section->forceFill(['needs_manual_review' => true, 'song_match_type' => ServiceSectionSongMatchType::Inferred, 'metadata' => ['review_flags' => $flags]])->save();

        $this->artisan('services:recompute-section-review-flags', ['--execute' => true])->assertSuccessful();

        $section->refresh();
        $this->assertSame([SongCatalogueTitlePolicy::FLAG_IDENTITY_SINGLE_SOURCE], $section->metadata->toArray()['review_flags']);
        $this->assertTrue($section->needs_manual_review);
    }

    /** Which song it was still counts, so the inferred-match question outlives the clip. */
    #[Test]
    public function an_inferred_match_question_stays_on_a_song_never_recorded(): void
    {
        $section = $this->song(start: 1711.0, end: 1739.7, recordingEnd: 1741.8, music: 0.02);
        $section->forceFill(['needs_manual_review' => true, 'song_match_type' => ServiceSectionSongMatchType::Inferred, 'metadata' => [
            'review_flags' => [ServiceStructureValidator::FLAG_MICRO_SECTION],
            'song_publication_review' => ['reasons' => [
                ['kind' => 'inferred_song_match', 'detail' => 'Inferred.'],
                ['kind' => 'short_song_clip', 'detail' => 'Short.'],
            ], 'decided_at' => '2026-11-01T00:00:00Z'],
        ]])->save();

        $this->artisan('services:recompute-section-review-flags', ['--execute' => true])->assertSuccessful();

        $section->refresh();
        $this->assertSame(['inferred_song_match'], array_column($section->metadata->toArray()['song_publication_review']['reasons'], 'kind'));
        $this->assertSame([], $section->metadata->toArray()['review_flags']);
        $this->assertTrue($section->needs_manual_review);
    }

    /**
     * Register S18: a played recording makes no clip either, so its clip questions go the same way,
     * while which song it was still counts.
     */
    #[Test]
    public function a_played_recording_asks_nothing_about_a_clip_but_keeps_its_identity_doubt(): void
    {
        $section = $this->song(start: 285.7, end: 316.0, recordingEnd: 4000.0, music: 0.9);
        $section->forceFill(['needs_manual_review' => true, 'metadata' => [
            MarkPlayedRecordingSongs::METADATA_KEY => ['partners' => [3345]],
            'review_flags' => [ServiceStructureValidator::FLAG_MICRO_SECTION, SongCatalogueTitlePolicy::FLAG_IDENTITY_SINGLE_SOURCE],
            'song_publication_review' => ['reasons' => [['kind' => 'short_song_clip', 'detail' => 'Short.']], 'decided_at' => '2026-11-01T00:00:00Z'],
        ]])->save();

        $this->artisan('services:recompute-section-review-flags', ['--execute' => true])->assertSuccessful();

        $section->refresh();
        $this->assertSame([SongCatalogueTitlePolicy::FLAG_IDENTITY_SINGLE_SOURCE], $section->metadata->toArray()['review_flags']);
        $this->assertArrayNotHasKey('song_publication_review', $section->metadata->toArray());
    }

    #[Test]
    public function a_recorded_short_song_keeps_its_questions(): void
    {
        $section = $this->song(start: 285.7, end: 316.0, recordingEnd: 4000.0, music: 0.02);
        $section->forceFill(['needs_manual_review' => true, 'metadata' => ['review_flags' => [ServiceStructureValidator::FLAG_MICRO_SECTION]]])->save();

        $this->artisan('services:recompute-section-review-flags', ['--execute' => true])->assertSuccessful();

        $this->assertSame([ServiceStructureValidator::FLAG_MICRO_SECTION], $section->refresh()->metadata->toArray()['review_flags']);
        $this->assertTrue($section->needs_manual_review);
    }

    private function announcement(float $recordingEnd, float $music): ServiceSection
    {
        $section = $this->song(start: 1711.0, end: 1739.7, recordingEnd: $recordingEnd, music: $music);
        $section->churchServiceItem->forceFill(['type' => 'songs'])->save();
        $section->forceFill([
            'section_type' => ServiceSectionType::Other,
            'song_match_type' => null,
            'needs_manual_review' => true,
            'metadata' => ['review_flags' => [ServiceStructureValidator::FLAG_OOS_TYPE_UNRESOLVED]],
        ])->save();

        return $section->fresh();
    }

    /**
     * A confirmed song section with a timeline scoring `$music` over it (none when null) and live
     * audio at −40 dB to the recording's end, except a dropout over `$zeros`.
     *
     * @param  array{0: float, 1: float}|null  $zeros
     */
    private function song(float $start, float $end, float $recordingEnd, ?float $music, ?array $zeros = null, ?float $musicEnd = null, string $dropoutLevel = '-inf'): ServiceSection
    {
        $churchService = ChurchService::factory()->create(['date' => '2021-05-02']);
        $item = ChurchServiceItem::factory()->create([
            'church_service_id' => $churchService->id,
            'song_id' => Song::factory()->create()->id,
        ]);
        $log = MediaProcessingLog::factory()->livestream()->completed()->create(['church_service_id' => $churchService->id]);

        $lines = [];
        for ($time = 0.0; $time <= $recordingEnd; $time += 0.5) {
            $zero = $zeros !== null && $time >= $zeros[0] && $time < $zeros[1];
            $lines[] = sprintf('pts_time:%.3f', $time);
            $lines[] = $zero ? 'lavfi.astats.Overall.RMS_level='.$dropoutLevel : 'lavfi.astats.Overall.RMS_level=-40.0';
        }
        $rmsPath = 'service-transcripts/test-'.$log->processing_id.'.rms.json';
        Storage::disk('local')->put($rmsPath, implode("\n", $lines));
        $log->forceFill(['rms_log_path' => $rmsPath])->save();

        if ($music !== null) {
            $timelinePath = 'service-transcripts/test-'.$log->processing_id.'.classes.json';
            Storage::disk('local')->put($timelinePath, AudioTimelineFixture::json([[0, $start, 0.02, 0.85], [$start, $musicEnd ?? $end, $music, 0.9], [$end, $recordingEnd, 0.02, 0.85]], $recordingEnd));
            $log->forceFill(['audio_timeline_path' => $timelinePath])->save();
        }

        return ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id,
            'church_service_item_id' => $item->id,
            'section_type' => ServiceSectionType::Song->value,
            'song_match_type' => ServiceSectionSongMatchType::Confirmed->value,
            'start_time' => $start,
            'end_time' => $end,
        ])->fresh();
    }
}
