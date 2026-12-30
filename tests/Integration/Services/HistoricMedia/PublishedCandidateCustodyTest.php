<?php

declare(strict_types=1);

namespace Tests\Integration\Services\HistoricMedia;

use App\Data\ServiceSectionMetadata;
use App\Enums\AudioProfile;
use App\Enums\MediaType;
use App\Enums\ProcessingStatus;
use App\Enums\SermonPublicationState;
use App\Enums\SermonService;
use App\Enums\ServiceSectionPublicationStatus;
use App\Enums\ServiceSectionSongMatchType;
use App\Enums\ServiceSectionType;
use App\Jobs\PrepareSectionPublicationCandidates;
use App\Jobs\PromoteHistoricAssets;
use App\Jobs\PublishApprovedServiceSection;
use App\Models\ChurchService;
use App\Models\ChurchServiceItem;
use App\Models\MediaProcessingLog;
use App\Models\Sermon;
use App\Models\ServiceSection;
use App\Models\Song;
use App\Models\SongVideo;
use App\Services\ChurchService\SectionPublication\SongPublicationHandler;
use App\Services\ChurchService\SectionPublication\TalkPublicationHandler;
use App\Services\HistoricMedia\HistoricAssetPromotion;
use App\Services\HistoricMedia\HistoricRerunWatch;
use App\Services\Media\Audio\LoudnessEnvelope;
use App\Services\Media\RecordedVideoOutput;
use App\Services\Media\Video\VideoExtractionService;
use App\Support\ServiceArtifactDisk;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Tests\Concerns\CreatesHistoricImportOperations;
use Tests\Support\PublicationCandidateFixture;
use Tests\Support\SyntheticLoudness;
use Tests\TestCase;

/**
 * A recorded candidate's file record has to follow every move of the file (run 991, 2026-12-05).
 *
 * With speakers identified in the round, a talk published itself, which moved its video off the
 * candidate path. The run's `media_outputs` record still named the candidate, and promotion refused
 * the run with `recorded_video_custody_mismatch`.
 */
class PublishedCandidateCustodyTest extends TestCase
{
    use CreatesHistoricImportOperations;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Storage::fake('historic_staging');
        Storage::fake('historic_quarantine');

        config()->set('media-processing.storage.historic_staging_disk', 'historic_staging');
        config()->set('media-processing.storage.historic_quarantine_disk', 'historic_quarantine');
        config()->set('media-processing.storage.temp_disk', 'local');
        config()->set('media-processing.storage.sermon_disk', 'historic_staging');
        config()->set('media-processing.storage.transcript_disk', 'historic_staging');
        config()->set('thumbnail-generation.storage.disk', 'historic_staging');
    }

    #[Test]
    public function a_talk_published_in_the_round_promotes_to_quarantine(): void
    {
        [$log, $section] = $this->talk('first video', 'first audio');

        app(TalkPublicationHandler::class)->publish($section);
        app(HistoricAssetPromotion::class)->promoteRun($log->fresh());

        $sermon = Sermon::findOrFail($section->fresh()->published_sermon_id);
        $this->assertSame('historic_quarantine', $sermon->asset_disk);
        $this->assertSame('first video', Storage::disk('historic_quarantine')->get($sermon->video_file_path));
        $this->assertSame('first audio', Storage::disk('historic_quarantine')->get($sermon->audio_file_path));
        $this->assertRecordNames($log, $section, 'historic_quarantine', $sermon->video_file_path);
        $this->assertSame('historic_quarantine', $section->fresh()->asset_disk);
        $this->assertWatcherFindsEveryFile($log);
    }

    /**
     * Runs 956 and 964, 2026-12-06: a talk published after its run had promoted waits for the next
     * promotion. The job saved its own earlier copy of the run's metadata after promoting, which
     * put the talk's output record back on staging while the file sat in quarantine.
     */
    #[Test]
    public function the_promotion_job_keeps_the_record_it_moved(): void
    {
        [$log, $section] = $this->talk('talk video', 'talk audio');
        app(TalkPublicationHandler::class)->publish($section);

        (new PromoteHistoricAssets($log->fresh()))->handle(app(HistoricAssetPromotion::class));

        $sermon = Sermon::findOrFail($section->fresh()->published_sermon_id);
        $this->assertSame('historic_quarantine', $sermon->asset_disk);
        $this->assertSame('talk video', Storage::disk('historic_quarantine')->get($sermon->video_file_path));
        $this->assertRecordNames($log, $section, 'historic_quarantine', $sermon->video_file_path);
        $record = $log->fresh()->processing_metadata->raw['media_outputs']['section_'.$section->id];
        $this->assertSame(hash('sha256', 'talk video'), $record['sha256']);
        $this->assertSame(1, $log->fresh()->processing_metadata->raw['historic_promotion']['sermons']);
    }

    #[Test]
    public function a_second_corpus_cut_publishes_beside_the_first(): void
    {
        $generation = (string) Str::uuid();
        [$log, $section] = $this->talk('first video', 'first audio', $generation);
        app(TalkPublicationHandler::class)->publish($section);
        $first = Sermon::findOrFail($section->fresh()->published_sermon_id);
        [$firstVideo, $firstAudio] = [$first->video_file_path, $first->audio_file_path];
        app(HistoricAssetPromotion::class)->promoteRun($log->fresh());

        $section = $this->recut($log, $section->fresh(), 'second video', 'second audio', $generation);
        $this->supersede($section, $first);
        app(TalkPublicationHandler::class)->publish($section);
        app(HistoricAssetPromotion::class)->promoteRun($log->fresh());

        $second = Sermon::findOrFail($first->id);
        $this->assertSame('second video', Storage::disk('historic_quarantine')->get($second->video_file_path));
        $this->assertSame('second audio', Storage::disk('historic_quarantine')->get($second->audio_file_path));
        $this->assertSame('first video', Storage::disk('historic_quarantine')->get($firstVideo));
        $this->assertSame('first audio', Storage::disk('historic_quarantine')->get($firstAudio));
        $this->assertSame('historic_quarantine', $second->asset_disk);
        $this->assertWatcherFindsEveryFile($log);
    }

    #[Test]
    #[TestWith(['original', true])]
    #[TestWith(['unrelated', false])]
    #[TestWith(['original', false, true])]
    public function a_weekly_recut_protects_the_detached_talk(string $audio, bool $matches, bool $otherRun = false): void
    {
        Storage::fake('public');
        config()->set('media-processing.storage.sermon_disk', 'public');
        [$run, $old] = $this->talk('first video', 'original');
        $run->update(['historic_import_operation_id' => null]);
        app(TalkPublicationHandler::class)->publish($old->fresh());
        $talk = Sermon::findOrFail($old->fresh()->published_sermon_id);
        if ($otherRun) {
            $talk->update(['livestream_processing_id' => MediaProcessingLog::factory()->livestream()->create()->processing_id]);
        }
        $old->delete();
        $next = $old->replicate();
        $next->published_sermon_id = null;
        $next->publication_status = ServiceSectionPublicationStatus::Approved;
        $next->save();
        $next = $this->recut($run, $next, 'new video', $audio, null);
        app()->call([new PublishApprovedServiceSection($next->id), 'handle']);

        $this->assertSame($matches ? $talk->id : null, $next->fresh()->published_sermon_id);
        $this->assertSame(! $matches, $next->fresh()->needs_manual_review);
        $this->assertSame('original', Storage::disk('public')->get($talk->audio_file_path));
        $this->assertSame('first video', Storage::disk('public')->get($talk->video_file_path));
        $this->assertSame($matches, $talk->fresh()->video_file_path !== $talk->video_file_path);
    }

    #[Test]
    #[TestWith([true, 'shifted', true])]
    #[TestWith([true, 'shortened', false])]
    #[TestWith([true, 'different ending', false])]
    #[TestWith([true, 'original', true])]
    #[TestWith([false, 'original', true])]
    #[TestWith([false, 'modified', false])]
    #[TestWith([false, 'modified', false, 'same_section'])]
    #[TestWith([true, 'original', true, 'same_section'])]
    #[TestWith([false, 'original', false, 'other_operation'])]
    #[TestWith([true, 'original', false, 'ambiguous'])]
    #[TestWith([true, 'original', false, 'claimed'])]
    #[TestWith([false, 'original', false, 'other_run'])]
    public function a_detached_historic_talk_needs_unique_matching_audio_before_rebinding(
        bool $promoted, string $audio, bool $recover, string $scenario = 'ordinary'
    ): void {
        [$log, $old] = $this->talk('first video', 'original', (string) Str::uuid());
        app(TalkPublicationHandler::class)->publish($old);
        $first = Sermon::findOrFail($old->fresh()->published_sermon_id);
        if ($promoted) {
            app(HistoricAssetPromotion::class)->promoteRun($log->fresh());
        }
        $first->refresh();
        $next = $old->fresh();
        if ($scenario !== 'same_section') {
            $old->delete();
            $next = $old->replicate();
        }
        $next->published_sermon_id = null;
        $next->published_at = null;
        $next->publication_status = ServiceSectionPublicationStatus::Approved;
        $next->save();
        $next = $this->recut($log, $next, 'new video', $audio, null);
        if ($scenario === 'ambiguous') {
            $duplicate = $first->replicate();
            $duplicate->slug = 'another-talk';
            $duplicate->save();
        } elseif ($scenario === 'claimed') {
            ServiceSection::factory()->create([
                'media_processing_log_id' => $log->id,
                'section_order' => $next->section_order + 1,
                'section_type' => ServiceSectionType::ShortTalk,
                'metadata' => ['superseded' => ['previous_published_sermon_id' => $first->id]],
            ]);
        } elseif ($scenario === 'other_operation') {
            $first->update(['historic_import_operation_id' => $this->createHistoricImportOperation()->id]);
        } elseif ($scenario === 'other_run') {
            $first->update(['livestream_processing_id' => MediaProcessingLog::factory()->livestream()->create()->processing_id]);
        }

        if (in_array($audio, ['shifted', 'shortened', 'different ending'], true)) {
            $signal = SyntheticLoudness::recording(13, 320);
            $candidate = match ($audio) {
                'shifted' => 'xx'.$signal,
                'shortened' => substr($signal, 0, 1700),
                default => substr($signal, 0, -300).str_repeat('X', 300),
            };
            $this->mock(LoudnessEnvelope::class)
                ->shouldReceive('fromStorage')->andReturn($candidate, $signal);
        }

        app()->call([new PublishApprovedServiceSection($next->id), 'handle']);

        $next->refresh();
        $this->assertSame($recover ? $first->id : null, $next->published_sermon_id);
        $this->assertSame(! $recover, $next->needs_manual_review);
        $this->assertSame('first video', Storage::disk($first->asset_disk)->get($first->video_file_path));
        $this->assertSame('original', Storage::disk($first->asset_disk)->get($first->audio_file_path));
        if (! $recover) {
            $this->assertSame($first->video_file_path, $first->fresh()->video_file_path);
            $this->assertSame(ServiceSectionPublicationStatus::PendingApproval, $next->publication_status);
            if ($scenario === 'same_section' || $scenario === 'ordinary') {
                app(HistoricAssetPromotion::class)->promoteRun($log->fresh());
                $this->assertSame('first video', Storage::disk('historic_quarantine')->get($first->video_file_path));
                $this->assertSame('new video', Storage::disk('historic_quarantine')->get($next->fresh()->extracted_video_path));
            }

            return;
        }

        $this->assertStringContainsString('/'.$next->id.'/'.$next->metadata->raw['publication_candidate_extraction']['candidate_id'].'/', $next->extracted_video_path);
        app(HistoricAssetPromotion::class)->promoteRun($log->fresh());
        $this->assertSame('new video', Storage::disk('historic_quarantine')->get($first->fresh()->video_file_path));
        $this->assertSame(1, Sermon::query()->count());
    }

    #[Test]
    public function an_unlinked_quarantined_talk_holds_the_recut_for_review_without_failing_promotion(): void
    {
        [$log, $section] = $this->talk('round video', 'round audio', (string) Str::uuid());
        app(TalkPublicationHandler::class)->publish($section);
        $round = Sermon::findOrFail($section->fresh()->published_sermon_id);
        app(HistoricAssetPromotion::class)->promoteRun($log->fresh());

        $log->fresh()->markAsReExtraction();
        $section = $this->recut($log, $section->fresh(), 'recut video', 'recut audio', null);
        $section->update(['published_sermon_id' => null, 'published_at' => null, 'publication_status' => ServiceSectionPublicationStatus::Approved]);

        app()->call([new PublishApprovedServiceSection($section->id), 'handle']);

        $section->refresh();
        $this->assertSame(ServiceSectionPublicationStatus::PendingApproval, $section->publication_status);
        $this->assertTrue($section->needs_manual_review);
        $this->assertNull($section->published_sermon_id);
        Storage::disk('historic_staging')->assertMissing('sermons/sections/'.$section->id.'/video.mp4');
        Storage::disk('historic_staging')->assertMissing('sermons/audio/'.basename((string) $section->extracted_audio_path));
        app(HistoricAssetPromotion::class)->promoteRun($log->fresh());
        $this->assertSame($round->video_file_path, $round->fresh()->video_file_path);
        $this->assertSame('round video', Storage::disk('historic_quarantine')->get($round->video_file_path));
        $this->assertSame('recut video', Storage::disk('historic_quarantine')->get($section->fresh()->extracted_video_path));
    }

    /** Outside a corpus re-run the paths are not the cut's own, so a quarantined talk is not replaced. */
    #[Test]
    public function an_ordinary_republication_does_not_replace_a_quarantined_talk(): void
    {
        [$log, $section] = $this->talk('first video', 'first audio');
        app(TalkPublicationHandler::class)->publish($section);
        $first = Sermon::findOrFail($section->fresh()->published_sermon_id);
        app(HistoricAssetPromotion::class)->promoteRun($log->fresh());

        $section = $this->recut($log, $section->fresh(), 'second video', 'second audio', null);
        $this->supersede($section, $first);

        $this->expectExceptionMessage('refusing media replacement');
        app(TalkPublicationHandler::class)->publish($section);
    }

    /**
     * A talk the round published to paths of its own keeps doing so. An ordinary re-cut of it then has paths
     * of its own too, so it replaces nothing and may publish over the quarantined row, as a corpus re-cut does
     * (run 947, 2026-12-15: talk 694 refused, which failed its run before its songs promoted).
     */
    #[Test]
    public function an_ordinary_recut_of_a_talk_kept_at_its_own_paths_publishes_beside_it(): void
    {
        $generation = (string) Str::uuid();
        [$log, $section] = $this->talk('round video', 'round audio', $generation);
        app(TalkPublicationHandler::class)->publish($section);
        $round = Sermon::findOrFail($section->fresh()->published_sermon_id);
        [$roundVideo, $roundAudio] = [$round->video_file_path, $round->audio_file_path];
        app(HistoricAssetPromotion::class)->promoteRun($log->fresh());

        $log->fresh()->markAsReExtraction();
        $section = $this->recut($log, $section->fresh(), 'recut video', 'recut audio', null);
        $this->supersede($section, $round);
        app(TalkPublicationHandler::class)->publish($section);
        app(HistoricAssetPromotion::class)->promoteRun($log->fresh());

        $recut = Sermon::findOrFail($round->id);
        $this->assertNotSame($roundVideo, $recut->video_file_path);
        $this->assertNotSame($roundAudio, $recut->audio_file_path);
        $this->assertSame('recut video', Storage::disk('historic_quarantine')->get($recut->video_file_path));
        $this->assertSame('recut audio', Storage::disk('historic_quarantine')->get($recut->audio_file_path));
        $this->assertSame('round video', Storage::disk('historic_quarantine')->get($roundVideo));
        $this->assertSame('round audio', Storage::disk('historic_quarantine')->get($roundAudio));
        $this->assertSame('historic_quarantine', $recut->asset_disk);
    }

    #[Test]
    public function a_published_talk_cut_again_does_not_stop_its_run_promoting(): void
    {
        $generation = (string) Str::uuid();
        [$log, $section] = $this->talk('first video', 'first audio', $generation);
        app(TalkPublicationHandler::class)->publish($section);

        $section = $this->recut($log, $section->fresh(), 'second video', 'second audio', $generation);
        app(HistoricAssetPromotion::class)->promoteRun($log->fresh());

        $sermon = Sermon::findOrFail($section->fresh()->published_sermon_id);
        $this->assertSame('historic_quarantine', $sermon->asset_disk);
        $this->assertSame('first video', Storage::disk('historic_quarantine')->get($sermon->video_file_path));
        $this->assertSame('second video', Storage::disk('historic_quarantine')->get((string) $section->extracted_video_path));
        $this->assertSame('second audio', Storage::disk('historic_quarantine')->get((string) $section->extracted_audio_path));
        $this->assertSame('historic_quarantine', $section->fresh()->asset_disk);
        $this->assertRecordNames($log, $section, 'historic_quarantine', (string) $section->extracted_video_path);
        $this->assertWatcherFindsEveryFile($log);
    }

    #[Test]
    public function a_failed_audio_copy_keeps_the_candidate_for_a_retry(): void
    {
        [$log, $section] = $this->talk('first video', 'first audio');
        $videoPath = $section->extracted_video_path;
        $blocked = 'sermons/audio/'.basename((string) $section->extracted_audio_path);
        Storage::disk('historic_staging')->makeDirectory($blocked);

        try {
            app(TalkPublicationHandler::class)->publish($section);
            $this->fail('Publication succeeded without its audio.');
        } catch (RuntimeException) {
        }

        $this->assertSame('first video', Storage::disk('historic_staging')->get($videoPath));
        $this->assertRecordNames($log, $section, 'historic_staging', $videoPath);
        Storage::disk('historic_staging')->deleteDirectory($blocked);

        app(TalkPublicationHandler::class)->publish($section->fresh());

        $sermon = Sermon::findOrFail($section->fresh()->published_sermon_id);
        $this->assertSame('first audio', Storage::disk('historic_staging')->get($sermon->audio_file_path));
        Storage::disk('historic_staging')->assertMissing($videoPath);
    }

    #[Test]
    public function a_held_talk_promoted_before_review_can_still_be_published(): void
    {
        [$log, $section] = $this->talk('first video', 'first audio');
        $section->update(['publication_status' => ServiceSectionPublicationStatus::PendingApproval]);
        app(HistoricAssetPromotion::class)->promoteRun($log->fresh());
        $this->assertRecordNames($log, $section, 'historic_quarantine', (string) $section->extracted_video_path);

        $section = $section->fresh();
        $section->update(['publication_status' => ServiceSectionPublicationStatus::Approved]);
        app(TalkPublicationHandler::class)->publish($section->fresh());

        $sermon = Sermon::findOrFail($section->fresh()->published_sermon_id);
        $this->assertSame('first video', Storage::disk('historic_staging')->get($sermon->video_file_path));
        $this->assertRecordNames($log, $section, 'historic_staging', $sermon->video_file_path);
    }

    /**
     * Re-detection can clear a talk's section link while the talk stays published. Promotion must
     * not then take the talk for the run's sermon and test it against the sermon's record.
     */
    #[Test]
    public function a_talk_detached_from_its_section_promotes_against_its_own_record(): void
    {
        [$log, $section] = $this->talk('first video', 'first audio');
        app(TalkPublicationHandler::class)->publish($section);
        $talk = Sermon::findOrFail($section->fresh()->published_sermon_id);
        Storage::disk('historic_staging')->put('sermons/videos/main.mp4', 'main sermon video');
        $outputs = app(RecordedVideoOutput::class);
        $outputs->record($log->fresh(), 'sermon', 'historic_staging', 'sermons/videos/main.mp4', $outputs->provenance($log->fresh()));
        $this->supersede($section->fresh(), $talk);

        app(HistoricAssetPromotion::class)->promoteRun($log->fresh());

        $talk = $talk->fresh();
        $this->assertSame('historic_quarantine', $talk->asset_disk);
        $this->assertSame('first video', Storage::disk('historic_quarantine')->get($talk->video_file_path));
        $this->assertRecordNames($log, $section, 'historic_quarantine', $talk->video_file_path);
        $sermonRecord = $log->fresh()->processing_metadata->raw['media_outputs']['sermon'];
        $this->assertSame('sermons/videos/main.mp4', $sermonRecord['path']);
    }

    /**
     * Canary 991, 2026-12-05: publication moved a talk's video before it updated the record, which
     * still names the candidate path, now gone. The published file is the recorded bytes, so the
     * record follows it; a file with other bytes is still refused.
     */
    #[Test]
    #[TestWith([true])]
    #[TestWith([false])]
    public function a_record_naming_a_vanished_candidate_follows_the_same_bytes(bool $sameBytes): void
    {
        [$log, $section] = $this->talk('first video', 'first audio');
        $candidatePath = (string) $section->extracted_video_path;
        $recorded = $log->fresh()->processing_metadata->raw['media_outputs']['section_'.$section->id];
        app(TalkPublicationHandler::class)->publish($section);
        $sermon = Sermon::findOrFail($section->fresh()->published_sermon_id);
        $metadata = $log->fresh()->processing_metadata->raw;
        $metadata['media_outputs']['section_'.$section->id] = $recorded;
        $log->fresh()->forceFill(['processing_metadata' => $metadata])->save();
        Storage::disk('historic_staging')->assertMissing($candidatePath);
        if (! $sameBytes) {
            Storage::disk('historic_staging')->put($sermon->video_file_path, 'other video');
            $this->expectExceptionMessage('recorded_video_hash_mismatch');
        }

        app(HistoricAssetPromotion::class)->promoteRun($log->fresh());

        $after = $log->fresh()->processing_metadata->raw['media_outputs']['section_'.$section->id];
        $this->assertSame(['historic_quarantine', $sermon->video_file_path], [$after['disk'], $after['path']]);
        $this->assertSame([$recorded['size'], $recorded['sha256'], $recorded['provenance']], [$after['size'], $after['sha256'], $after['provenance']]);
    }

    #[Test]
    public function a_published_songs_record_follows_its_video_to_quarantine(): void
    {
        [$log, $section] = $this->candidateSection('the song', 'unused', null, ServiceSectionType::Song);

        app(SongPublicationHandler::class)->publish(PublicationCandidateFixture::recordDigests($section));
        $path = SongVideo::query()->where('service_section_id', $section->id)->sole()->video_file_path;
        $this->assertRecordNames($log, $section, 'historic_staging', $path);

        app(HistoricAssetPromotion::class)->promoteRun($log->fresh());

        $this->assertRecordNames($log, $section, 'historic_quarantine', $path);
    }

    /**
     * Canary 991 §1169, 2026-12-06: a song published in September, before songs recorded the cut
     * they published, was cut again and the new clip held for review. Promotion did not take it for
     * a replacement, so staging cleanup deleted the only copy. With or without that record, a held
     * replacement goes to quarantine.
     */
    #[Test]
    #[TestWith([true])]
    #[TestWith([false])]
    public function a_held_replacement_for_a_published_song_is_promoted(bool $publishedSongHasARecord): void
    {
        [$log, $section] = $this->candidateSection('the song', 'unused', null, ServiceSectionType::Song);
        app(SongPublicationHandler::class)->publish(PublicationCandidateFixture::recordDigests($section));
        $songVideo = SongVideo::query()->where('service_section_id', $section->id)->sole();
        $section = $section->fresh();
        if (! $publishedSongHasARecord) {
            $metadata = $section->metadata->toArray();
            unset($metadata['song_video_extraction']);
            $section->metadata = ServiceSectionMetadata::fromArray($metadata);
            $section->save();
        }

        $section = $this->recut($log, $section->fresh(), 'the corrected song', 'unused', null);
        $candidatePath = (string) $section->extracted_video_path;
        app(HistoricAssetPromotion::class)->promoteRun($log->fresh());

        $this->assertSame('the corrected song', Storage::disk('historic_quarantine')->get($candidatePath));
        $this->assertSame('historic_quarantine', $section->fresh()->asset_disk);
        $this->assertSame('the song', Storage::disk('historic_quarantine')->get($songVideo->fresh()->video_file_path));
        $this->assertSame(ServiceSectionPublicationStatus::Published, $section->fresh()->publication_status);
    }

    /**
     * Talk 504914, 2026-12-30: a talk no one can hear yet was cut again because the cutting rules
     * changed. Its bounds had not moved, so nothing replaced the earlier cut, and its record kept the
     * old files. The new cut takes over at paths of its own; the talk stays unpublished.
     */
    #[Test]
    #[TestWith(['same_bounds'])]
    #[TestWith(['moved'])]
    #[TestWith(['already_promoted'])]
    public function preparation_gives_an_unpublished_talk_its_new_cut(string $scenario): void
    {
        [$log, $section, $first] = $this->promotedTalk();
        [$firstVideo, $firstAudio] = [$first->video_file_path, $first->audio_file_path];

        foreach (['second', 'third'] as $cut) {
            $section = $this->recut($log, $section->fresh(), $cut.' video', $cut.' audio', null);
            if ($scenario === 'moved') {
                $this->recordAsMoved($log, $section);
            } elseif ($scenario === 'already_promoted') {
                app(HistoricAssetPromotion::class)->promoteRun($log->fresh());
            }
            $this->prepare($log, $section);

            $talk = $first->fresh();
            $this->assertSame($cut.' video', Storage::disk('historic_staging')->get($talk->video_file_path));
            $this->assertSame(SermonPublicationState::Quarantined, $talk->publication_state);
            app(HistoricAssetPromotion::class)->promoteRun($log->fresh());

            $talk = $first->fresh();
            $section = $section->fresh();
            $this->assertSame($cut.' video', Storage::disk('historic_quarantine')->get($talk->video_file_path));
            $this->assertSame($cut.' audio', Storage::disk('historic_quarantine')->get($talk->audio_file_path));
            $this->assertSame([$talk->video_file_path, $talk->audio_file_path], [$section->extracted_video_path, $section->extracted_audio_path]);
            $this->assertSame(SermonPublicationState::Quarantined, $talk->publication_state);
            $this->assertSame($section->classificationSignature(), $section->metadata->publication->approvedSignature);
            $this->assertArrayNotHasKey('moved_from', $section->metadata->raw);
            $this->assertRecordNames($log, $section, 'historic_quarantine', $talk->video_file_path);
        }

        $this->assertSame('first video', Storage::disk('historic_quarantine')->get($firstVideo));
        $this->assertSame('first audio', Storage::disk('historic_quarantine')->get($firstAudio));
        $this->assertSame(1, Sermon::query()->count());
        $this->assertWatcherFindsEveryFile($log);
    }

    #[Test]
    #[TestWith(['held'])]
    #[TestWith(['public'])]
    #[TestWith(['imported'])]
    public function preparation_keeps_the_earlier_cut_when_the_new_one_may_not_replace_it(string $scenario): void
    {
        Storage::fake('public');
        [$log, $section, $first] = $this->promotedTalk();
        $section = $this->recut($log, $section->fresh(), 'second video', 'second audio', null);
        match ($scenario) {
            'held' => $section->update(['needs_manual_review' => true]),
            'public' => $first->update(['publication_state' => SermonPublicationState::Published]),
            'imported' => config()->set('media-processing.storage.sermon_disk', 'public'),
        };

        $this->prepare($log, $section);

        $this->assertSame([$first->video_file_path, $first->audio_file_path], [$first->fresh()->video_file_path, $first->fresh()->audio_file_path]);
        $this->assertSame('first video', Storage::disk('historic_quarantine')->get($first->video_file_path));
        $this->assertSame('second video', Storage::disk('historic_staging')->get($section->fresh()->extracted_video_path));
    }

    /** @return array{0: MediaProcessingLog, 1: ServiceSection, 2: Sermon} */
    private function promotedTalk(): array
    {
        [$log, $section] = $this->talk('first video', 'first audio');
        app(TalkPublicationHandler::class)->publish($section);
        app(HistoricAssetPromotion::class)->promoteRun($log->fresh());

        return [$log, $section->fresh(), Sermon::findOrFail($section->fresh()->published_sermon_id)];
    }

    /** As a redraw leaves it: new bounds, the release recorded, and the new cut's record under its own key. */
    private function recordAsMoved(MediaProcessingLog $log, ServiceSection $section): void
    {
        $metadata = $section->metadata->toArray();
        $metadata['moved_from'] = ['published_sermon_id' => $section->published_sermon_id, 'start_time' => 60.0, 'end_time' => 240.0];
        $section->fill(['end_time' => $section->end_time + 1.0, 'duration' => $section->duration + 1.0]);
        $section->metadata = ServiceSectionMetadata::fromArray($metadata);
        $section->save();
        $talk = Sermon::findOrFail($section->published_sermon_id);
        $log->fresh()->writeProcessingMetadata(static function (array $data) use ($section, $talk): array {
            $key = 'section_'.$section->id;
            $data['media_outputs']['talk_replacement_'.$section->id] = $data['media_outputs'][$key];
            $data['media_outputs'][$key] = [...$data['media_outputs'][$key], 'disk' => 'historic_quarantine', 'path' => $talk->video_file_path];

            return $data;
        });
    }

    /** Prepare the run's clips again, as `sections:recut` does, with the section's candidate already cut. */
    private function prepare(MediaProcessingLog $log, ServiceSection $section): void
    {
        config()->set('media-processing.section_publishing.enabled', true);
        config()->set('media-processing.section_publishing.handlers', ['short_talk' => TalkPublicationHandler::class]);
        $section->refresh();
        $section->confidence = 0.99;
        $metadata = $section->metadata->toArray();
        $metadata['publication_candidate_extraction']['processing_id'] = $log->processing_id;
        $metadata['publication_candidate_extraction']['media_signature'] = $section->mediaSignature();
        $section->metadata = ServiceSectionMetadata::fromArray($metadata);
        $section->save();
        PublicationCandidateFixture::recordDigests($section);
        $extractor = $this->createMock(VideoExtractionService::class);
        $extractor->expects($this->never())->method('extractMedia');

        $this->app->call([new PrepareSectionPublicationCandidates($log->fresh()), 'handle'], ['videoExtractor' => $extractor]);
    }

    private function supersede(ServiceSection $section, Sermon $previous): void
    {
        $section->published_sermon_id = null;
        $section->published_at = null;
        $section->publication_status = ServiceSectionPublicationStatus::Approved;
        $section->metadata = ServiceSectionMetadata::fromArray([
            ...($section->metadata?->toArray() ?? []),
            'superseded' => ['previous_published_sermon_id' => $previous->id],
        ]);
        $section->save();
    }

    private function assertWatcherFindsEveryFile(MediaProcessingLog $log): void
    {
        $directory = 'custody-watch-test-'.bin2hex(random_bytes(6));
        File::ensureDirectoryExists(storage_path('app/private/'.$directory));
        foreach ([...HistoricRerunWatch::PROBED_DISKS, ServiceArtifactDisk::name()] as $disk) {
            if (! in_array($disk, ['local', 'historic_staging', 'historic_quarantine'], true)) {
                Storage::fake($disk);
            }
        }
        $log->update(['status' => ProcessingStatus::Completed]);

        try {
            $this->artisan('historic-import:rerun-snapshot', ['runs' => [$log->id], '--output' => $directory.'/before.json'])->assertSuccessful();
            $this->artisan('historic-import:rerun-watch', ['snapshot' => $directory.'/before.json', '--once' => true, '--min-free-gb' => 0])->run();
            $status = File::json(storage_path('app/private/'.$directory.'/watch-status.json'));
            $missing = collect($status['exceptions'])->where('kind', 'bound_file_missing')->pluck('reason')->values()->all();
            $this->assertSame([], $missing);
            // The watcher treats files missing at its start as baseline and stops reporting them.
            $this->assertSame(0, $status['progress']['published_files_missing_at_start']);
        } finally {
            File::deleteDirectory(storage_path('app/private/'.$directory));
            $log->update(['status' => ProcessingStatus::Processing]);
        }
    }

    private function assertRecordNames(MediaProcessingLog $log, ServiceSection $section, string $disk, string $path): void
    {
        $record = $log->fresh()->processing_metadata->raw['media_outputs']['section_'.$section->id];
        $this->assertSame([$disk, $path], [$record['disk'], $record['path']]);
    }

    /** @return array{0: MediaProcessingLog, 1: ServiceSection} */
    private function talk(string $video, string $audio, ?string $generation = null): array
    {
        return $this->candidateSection($video, $audio, $generation, ServiceSectionType::ShortTalk);
    }

    /** @return array{0: MediaProcessingLog, 1: ServiceSection} */
    private function candidateSection(string $video, string $audio, ?string $generation, ServiceSectionType $type): array
    {
        $operation = $this->createHistoricImportOperation();
        $churchService = ChurchService::factory()->create(['date' => '2021-09-26']);
        $isSong = $type === ServiceSectionType::Song;
        $log = MediaProcessingLog::factory()->create([
            'processing_type' => MediaType::Livestream,
            'status' => ProcessingStatus::Processing,
            'historic_import_operation_id' => $operation->id,
            'church_service_id' => $churchService->id,
            'extracted_date' => '2021-09-26',
            'extracted_service' => SermonService::Morning,
        ]);
        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id,
            'church_service_item_id' => $isSong ? ChurchServiceItem::factory()->create([
                'church_service_id' => $churchService->id,
                'song_id' => Song::factory()->create()->id,
            ])->id : null,
            'section_type' => $type->value,
            'song_match_type' => $isSong ? ServiceSectionSongMatchType::Confirmed->value : null,
            'publication_status' => ($isSong ? ServiceSectionPublicationStatus::NotApplicable : ServiceSectionPublicationStatus::Approved)->value,
            'start_time' => 60.0,
            'end_time' => 240.0,
            'extracted_at' => now(),
            'metadata' => $isSong ? [] : [
                'talk_speaker' => ['reviewed' => ['preacher_name' => 'A. Speaker', 'source' => 'manual']],
                'talk_type' => ['reviewed' => ['value' => 'childrens_talk']],
            ],
        ]);
        if ($generation !== null) {
            $log->markAsReExtraction(corpusRerun: true);
        }

        return [$log, $this->recut($log, $section, $video, $audio, $generation)];
    }

    /** A new candidate for the section, recorded as extraction records it. */
    private function recut(MediaProcessingLog $log, ServiceSection $section, string $video, string $audio, ?string $generation): ServiceSection
    {
        $candidateId = (string) Str::uuid();
        $directory = 'section-publications/'.$section->id.'-hash'.($generation === null ? '' : '/'.$candidateId);
        $videoPath = $directory.'/video.mp4';
        $audioPath = $directory.'/'.$log->processing_id.'_section_'.$section->id.'.mp3';
        $isSong = $section->section_type === ServiceSectionType::Song;
        Storage::disk('historic_staging')->put($videoPath, $video);
        Storage::disk('historic_staging')->put($audioPath, $audio);
        $outputs = app(RecordedVideoOutput::class);
        $outputs->record($log->fresh(), 'section_'.$section->id, 'historic_staging', $videoPath, $outputs->provenance($log->fresh()));

        $metadata = [
            ...($section->metadata?->toArray() ?? []),
            'publication_candidate_extraction' => [
                ...PublicationCandidateFixture::current($isSong ? AudioProfile::Music : AudioProfile::Speech),
                'candidate_id' => $candidateId,
                ...($generation === null ? [] : ['corpus_generation' => $generation]),
            ],
        ];
        $section->fill(['asset_disk' => 'historic_staging', 'extracted_video_path' => $videoPath, 'extracted_audio_path' => $isSong ? null : $audioPath]);
        $section->metadata = ServiceSectionMetadata::fromArray($metadata);
        if (! $isSong) {
            $metadata['publication'] = ['approved_signature' => $section->classificationSignature()];
            $section->metadata = ServiceSectionMetadata::fromArray($metadata);
        }
        $section->save();

        return $section->fresh();
    }
}
