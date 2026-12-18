<?php

declare(strict_types=1);

namespace Tests\Feature\Console;

use App\Data\HistoricStagingContext;
use App\Enums\ContentHoldCheck;
use App\Enums\ProcessingStatus;
use App\Enums\SermonPublicationState;
use App\Enums\ServiceSectionPublicationStatus;
use App\Enums\ServiceSectionType;
use App\Jobs\PrepareSectionPublicationCandidates;
use App\Jobs\PromoteHistoricAssets;
use App\Models\ChurchService;
use App\Models\MediaProcessingLog;
use App\Models\ScripturePassage;
use App\Models\Sermon;
use App\Models\ServiceSection;
use App\Models\Song;
use App\Models\SongVideo;
use App\Services\HistoricMedia\HistoricRerunSnapshot;
use App\Services\HistoricMedia\HistoricRerunWatch;
use App\Services\HistoricMedia\HistoricRoundDispatch;
use App\Services\HistoricMedia\HistoricRoundStorage;
use App\Services\HistoricMedia\HistoricStagingContextRegistry;
use App\Services\HistoricMedia\QueuedRunJobs;
use App\Services\Media\RecordedVideoOutput;
use App\Support\ServiceArtifactDisk;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\PendingCommand;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class WatchHistoricRerunCommandTest extends TestCase
{
    use RefreshDatabase;

    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->directory = 'rerun-watch-test-'.bin2hex(random_bytes(6));
        File::ensureDirectoryExists(storage_path('app/private/'.$this->directory));

        foreach ([...HistoricRerunWatch::PROBED_DISKS, ServiceArtifactDisk::name()] as $disk) {
            Storage::fake($disk);
        }
    }

    protected function tearDown(): void
    {
        File::deleteDirectory(storage_path('app/private/'.$this->directory));

        parent::tearDown();
    }

    #[Test]
    public function a_quiet_pass_writes_its_progress_and_pauses_nothing(): void
    {
        $run = $this->processingRun();
        $this->section($run, ServiceSectionType::Sermon, 600, 2400);
        $this->snapshot([$run->id]);

        $this->watch()->expectsOutputToContain('no stop')->assertSuccessful();

        $status = $this->file('watch-status.json');
        self::assertSame([], $status['stops']);
        self::assertFalse($status['dispatch']['expanded']);
        self::assertGreaterThan(now()->timestamp, $status['dispatch']['expires_at']);
        self::assertSame(1, $status['progress']['members']);
        self::assertSame(1, $status['progress']['runs']['not_started']);
        self::assertFileDoesNotExist($this->absolute('watch-stop.json'));
        $this->assertNothingPaused();
    }

    #[Test]
    #[DataProvider('detachedClipSections')]
    public function a_preserved_detached_stale_song_clip_does_not_stop_the_watch(bool $removed, bool $staging): void
    {
        [$section, $video] = $this->detachedStaleClip(staging: $staging);

        if ($removed) {
            $section->delete();
        }

        $this->watch()->expectsOutputToContain('no stop')->assertSuccessful();
        self::assertSame([], $this->file('watch-status.json')['stops']);
        $this->assertNothingPaused();

        $path = $staging ? 'historic-batches/'.str_repeat('b', 64).'/'.$video->video_file_path : $video->video_file_path;
        Storage::disk($video->asset_disk)->delete($path);

        $this->watch()->assertFailed();
        self::assertNotEmpty($this->file('watch-stop.json')['stops']);
    }

    public static function detachedClipSections(): array
    {
        return [
            'retained section in quarantine' => [false, false],
            'removed section in quarantine' => [true, false],
            'retained section in staging' => [false, true],
            'removed section in staging' => [true, true],
        ];
    }

    #[Test]
    #[DataProvider('unpreservedDetachedClips')]
    public function an_unpreserved_detached_stale_song_clip_still_stops_the_watch(string $problem): void
    {
        [, $video] = $this->detachedStaleClip();

        match ($problem) {
            'missing file' => Storage::disk('historic_quarantine')->delete($video->video_file_path),
            'empty file' => Storage::disk('historic_quarantine')->put($video->video_file_path, ''),
            'deleted row' => $video->delete(),
            'another service' => $video->update(['church_service_id' => ChurchService::factory()->create()->id]),
            'another song' => $video->update(['song_id' => Song::factory()->create()->id]),
            'public' => $video->update(['publication_state' => 'published']),
            'unconfigured disk' => $video->update(['asset_disk' => 'unconfigured-custody-test']),
            'no disk' => $video->update(['asset_disk' => null]),
        };

        $this->watch()->expectsOutputToContain('lost its extracted media')->assertFailed();
        self::assertNotEmpty($this->file('watch-stop.json')['paused']);
    }

    public static function unpreservedDetachedClips(): array
    {
        $cases = ['missing file', 'empty file', 'deleted row', 'another service', 'another song', 'public', 'unconfigured disk', 'no disk'];

        return array_combine($cases, array_map(static fn (string $case): array => [$case], $cases));
    }

    #[Test]
    public function a_previously_public_stale_song_clip_still_stops_after_it_is_detached(): void
    {
        $this->detachedStaleClip(published: true);

        $this->watch()->expectsOutputToContain('lost its extracted media')->assertFailed();
    }

    #[Test]
    public function a_detached_clip_does_not_excuse_a_run_reassigned_to_another_service(): void
    {
        [$section, $video] = $this->detachedStaleClip();
        $serviceId = ChurchService::factory()->create()->id;
        $section->processingLog->update(['church_service_id' => $serviceId]);
        $video->update(['church_service_id' => $serviceId]);

        $this->watch()->expectsOutputToContain('lost its extracted media')->assertFailed();
    }

    #[Test]
    public function a_detached_clip_without_a_service_binding_still_stops(): void
    {
        [$section, $video] = $this->detachedStaleClip();
        $section->processingLog->update(['church_service_id' => null]);
        $video->update(['church_service_id' => null]);

        $this->watch()->expectsOutputToContain('lost its extracted media')->assertFailed();
    }

    #[Test]
    public function a_removed_stale_song_clip_rebound_and_made_public_still_stops(): void
    {
        [$section, $video] = $this->detachedStaleClip();
        $replacement = $this->section($section->processingLog, ServiceSectionType::Song, 300, 400);
        $video->update(['service_section_id' => $replacement->id, 'publication_state' => 'published']);
        $section->delete();

        $this->watch()->expectsOutputToContain('had extracted media and is gone')->assertFailed();
    }

    /** @return array{ServiceSection, SongVideo} */
    private function detachedStaleClip(bool $staging = false, bool $published = false): array
    {
        $run = $this->processingRun();
        $run->update(['church_service_id' => ChurchService::factory()->create()->id]);
        if ($staging) {
            $run->writeProcessingMetadata(static fn (array $metadata): array => [...$metadata, 'historic_import' => ['staging_context' => (new HistoricStagingContext(
                manifestHash: str_repeat('a', 64),
                planHash: str_repeat('b', 64),
                stagingDisk: 'historic_staging',
                batchRoot: 'historic-batches/'.str_repeat('b', 64),
                storageIdentity: ['driver' => 'local', 'bucket' => null, 'root_fingerprint' => 'r', 'prefix_fingerprint' => 'p'],
            ))->toArray()]]);
        }
        $section = $this->section($run, ServiceSectionType::BibleReading, 100, 200);
        $video = SongVideo::factory()->quarantined()->create([
            'service_section_id' => $section->id,
            'church_service_id' => $run->church_service_id,
            'asset_disk' => $staging ? 'historic_staging' : 'historic_quarantine',
            'publication_state' => $published ? 'published' : 'quarantined',
        ]);
        $path = $staging ? 'historic-batches/'.str_repeat('b', 64).'/'.$video->video_file_path : $video->video_file_path;
        Storage::disk($video->asset_disk)->put($path, 'preserved stale song');
        $section->update(['extracted_video_path' => $video->video_file_path]);
        $this->snapshot([$run->id]);

        // Existing round snapshots predate detached-video custody evidence.
        $before = $this->file('before.json');
        unset($before['runs'][$run->id]['detached_song_videos']);
        file_put_contents($this->absolute('before.json'), json_encode($before, JSON_THROW_ON_ERROR));

        $section->update(['extracted_video_path' => null]);
        $video->update(['service_section_id' => null, 'publication_state' => 'quarantined']);

        return [$section, $video];
    }

    #[Test]
    public function a_song_video_becoming_public_pauses_every_queue(): void
    {
        $run = $this->processingRun();
        $section = $this->section($run, ServiceSectionType::Song, 100, 300);
        $video = SongVideo::factory()->quarantined()->create(['service_section_id' => $section->id, 'asset_disk' => null]);
        $this->snapshot([$run->id]);

        $video->update(['publication_state' => 'published']);

        $this->watch()->expectsOutputToContain('became public')->assertFailed();

        $stop = $this->file('watch-stop.json');
        self::assertNotEmpty($stop['paused']);
        foreach (app(HistoricRerunWatch::class)->queues() as $queue) {
            self::assertTrue(Queue::isPaused(config('queue.default'), $queue), "{$queue} was not paused");
        }
    }

    #[Test]
    public function a_live_hold_that_is_gone_stops_the_pass(): void
    {
        $run = $this->processingRun();
        $section = $this->section($run, ServiceSectionType::Song, 100, 300, holds: [$this->hold('Looped text')]);
        $this->snapshot([$run->id]);

        $section->update(['metadata' => ['review_flags' => ['content_defect_hold']]]);

        $this->watch()->expectsOutputToContain('is gone')->assertFailed();
    }

    #[Test]
    public function a_held_run_is_progress_not_a_stop(): void
    {
        // Canary 15's diff flagged four held runs as "failed": containment working, not a fault.
        $run = $this->processingRun();
        $this->section($run, ServiceSectionType::Sermon, 600, 2400);
        $this->snapshot([$run->id]);

        $run->putCorpusRerunStamp(['grounds' => 'corpus_rerun', 'git_commit' => $this->snapshotCommit(), 'code_revision' => $this->snapshotRevision(), 'dispatched_at' => now()->toIso8601String()]);
        $run->forceFill(['status' => 'failed'])->save();

        $this->watch()->assertSuccessful();

        $status = $this->file('watch-status.json');
        self::assertSame(1, $status['progress']['runs']['held_or_failed']);
        self::assertNotEmpty($status['warnings']);
        $this->assertNothingPaused();
    }

    #[Test]
    public function an_unattributed_failure_is_visible_without_pausing_and_earlier_failures_are_ignored(): void
    {
        $run = $this->processingRun();
        $this->snapshot([$run->id]);
        $this->failedJob(now()->subHour());

        $this->watch()->assertSuccessful();

        $this->travel(1)->minutes();
        $this->failedJob(now());

        $this->watch()->assertSuccessful();
        $status = $this->file('watch-status.json');
        self::assertCount(1, $status['exceptions']);
        self::assertSame([], $status['dispatch']['excluded_runs']);
        $this->assertNothingPaused();
    }

    /**
     * Full pass 2026-10-10: the main and Tier B watches both stopped for every failed job,
     * whichever pass its run was in, so each was resumed by moving both start times.
     */
    #[Test]
    public function a_job_failing_for_a_run_outside_the_pass_is_a_warning_and_one_for_a_member_isolated(): void
    {
        $member = $this->processingRun();
        $outsider = $this->processingRun();
        $this->snapshot([$member->id]);
        $this->watch()->assertSuccessful();

        $this->travel(1)->minutes();
        $this->failedJob(now(), new PromoteHistoricAssets($outsider));
        $this->watch()->assertSuccessful();
        self::assertContains(
            "job failed on historic-orchestration: App\\Jobs\\PromoteHistoricAssets — RuntimeException: test (run {$outsider->id} is not in this pass)",
            $this->file('watch-status.json')['warnings'],
        );
        $this->assertNothingPaused();

        $this->failedJob(now(), new PromoteHistoricAssets($member));
        $this->watch()->assertSuccessful();
        self::assertSame([$member->id], $this->file('watch-status.json')['dispatch']['excluded_runs']);
        $this->assertNothingPaused();
    }

    /** Full pass 2026-10-10: runs whose jobs were pulled for the hold list read as processing for days. */
    #[Test]
    public function a_parked_run_is_counted_apart_from_those_still_processing(): void
    {
        $parked = $this->processingRun();
        $processing = $this->processingRun();
        $this->snapshot([$parked->id, $processing->id]);
        $this->watch()->assertSuccessful();

        foreach ([$parked, $processing] as $run) {
            $run->putCorpusRerunStamp(['grounds' => 'corpus_rerun', 'git_commit' => $this->snapshotCommit(), 'code_revision' => $this->snapshotRevision(), 'dispatched_at' => now()->toIso8601String()]);
            $run->forceFill(['status' => 'processing'])->save();
        }
        File::put($this->absolute('watch-state.json'), json_encode([...$this->file('watch-state.json'), 'parked' => [$parked->id]]));

        $this->watch()->assertSuccessful();

        $runs = $this->file('watch-status.json')['progress']['runs'];
        self::assertSame(1, $runs['parked']);
        self::assertSame(1, $runs['processing']);
    }

    /**
     * Round 2026-10-17 01:10: seven members were superseded at projection, where a re-run holds
     * no confirmed songs yet, by older runs of their services, and won them back once their own
     * song matching ran. The stop paused the queues that would have done it, for 5½ hours.
     * Pending while matching runs. Settled supersession isolates both runs.
     */
    #[Test]
    public function a_member_superseded_mid_chain_is_pending_and_isolates_both_runs_once_settled(): void
    {
        $member = $this->processingRun();
        $sibling = $this->processingRun();
        $this->snapshot([$member->id]);
        $this->watch()->assertSuccessful();

        $member->putCorpusRerunStamp(['grounds' => 'corpus_rerun', 'git_commit' => $this->snapshotCommit(), 'code_revision' => $this->snapshotRevision(), 'dispatched_at' => now()->toIso8601String()]);
        $member->forceFill(['status' => 'processing', 'superseded_at' => now(), 'superseded_by_processing_log_id' => $sibling->id])->save();

        $this->watch()->assertSuccessful();
        self::assertContains(
            "run {$member->id}: run was superseded by the re-run (pending: its chain is still running)",
            $this->file('watch-status.json')['warnings'],
        );
        $this->assertNothingPaused();

        $member->forceFill(['status' => 'completed'])->save();

        $this->watch()->assertSuccessful();
        self::assertSame([$member->id, $sibling->id], $this->file('watch-status.json')['dispatch']['excluded_runs']);
        $this->assertNothingPaused();
    }

    #[Test]
    public function a_member_that_wins_its_service_back_mid_chain_leaves_nothing_behind(): void
    {
        $member = $this->processingRun();
        $sibling = $this->processingRun();
        $this->snapshot([$member->id]);

        $member->putCorpusRerunStamp(['grounds' => 'corpus_rerun', 'git_commit' => $this->snapshotCommit(), 'code_revision' => $this->snapshotRevision(), 'dispatched_at' => now()->toIso8601String()]);
        $member->forceFill(['status' => 'processing', 'superseded_at' => now(), 'superseded_by_processing_log_id' => $sibling->id])->save();
        $this->watch()->assertSuccessful();

        $member->forceFill(['status' => 'completed', 'superseded_at' => null, 'superseded_by_processing_log_id' => null])->save();

        $this->watch()->assertSuccessful();
        self::assertSame([], $this->file('watch-status.json')['stops']);
        $this->assertNothingPaused();
    }

    #[Test]
    public function a_member_superseded_before_its_chain_starts_is_isolated(): void
    {
        $member = $this->processingRun();
        $sibling = $this->processingRun();
        $this->snapshot([$member->id]);

        $member->forceFill(['superseded_at' => now(), 'superseded_by_processing_log_id' => $sibling->id])->save();

        $this->watch()->assertSuccessful();
        self::assertSame([$member->id, $sibling->id], $this->file('watch-status.json')['dispatch']['excluded_runs']);
        $this->assertNothingPaused();
    }

    #[Test]
    public function acknowledging_a_failed_job_does_not_acknowledge_an_identical_new_event(): void
    {
        $run = $this->processingRun();
        $this->snapshot([$run->id]);
        $this->watch()->assertSuccessful();

        $this->travel(1)->minutes();
        $first = $this->failedJob(now(), new PromoteHistoricAssets($run));
        $this->watch()->assertSuccessful();
        File::put($this->absolute('watch-state.json'), json_encode([...$this->file('watch-state.json'), 'acknowledged' => [$first]]));
        $second = $this->failedJob(now(), new PromoteHistoricAssets($run));
        $this->watch()->assertSuccessful();

        $exceptions = $this->file('watch-status.json')['exceptions'];
        self::assertTrue($exceptions['job_failed:'.$first]['evidence']['acknowledged']);
        self::assertFalse($exceptions['job_failed:'.$second]['evidence']['acknowledged']);
        self::assertSame($exceptions['job_failed:'.$first]['message'], $exceptions['job_failed:'.$second]['message']);
        $this->assertNothingPaused();
    }

    #[Test]
    public function a_published_file_that_goes_missing_stops_the_pass_but_one_missing_at_the_start_does_not(): void
    {
        Storage::fake('historic_quarantine');
        $run = $this->processingRun();
        $section = $this->section($run, ServiceSectionType::Song, 100, 300);
        $kept = SongVideo::factory()->quarantined()->create(['service_section_id' => $section->id, 'asset_disk' => 'historic_quarantine', 'video_file_path' => 'sermons/songs/1/kept.mp4']);
        $other = $this->section($run, ServiceSectionType::Song, 400, 600);
        SongVideo::factory()->quarantined()->create(['service_section_id' => $other->id, 'asset_disk' => 'historic_quarantine', 'video_file_path' => 'sermons/songs/1/never-there.mp4']);
        Storage::disk('historic_quarantine')->put($kept->video_file_path, 'video');
        $this->snapshot([$run->id]);

        $this->watch()->assertSuccessful();
        self::assertSame(1, $this->file('watch-status.json')['progress']['published_files_missing_at_start']);

        Storage::disk('historic_quarantine')->delete($kept->video_file_path);

        $this->watch()->expectsOutputToContain('kept.mp4')->assertFailed();
        self::assertStringNotContainsString('never-there', implode("\n", $this->file('watch-stop.json')['stops']));
    }

    #[Test]
    public function a_staging_file_is_looked_for_under_its_runs_batch_root(): void
    {
        // The staging disk resolves a held run's files only under its batch root; read from the
        // disk root, live files look missing (8 song videos of canary runs on 2026-10-10).
        $plan = str_repeat('b', 64);
        $run = $this->processingRun();
        $run->writeProcessingMetadata(static fn (array $metadata): array => [...$metadata, 'historic_import' => ['staging_context' => (new HistoricStagingContext(
            manifestHash: str_repeat('a', 64),
            planHash: $plan,
            stagingDisk: 'historic_staging',
            batchRoot: "historic-batches/{$plan}",
            storageIdentity: ['driver' => 'local', 'bucket' => null, 'root_fingerprint' => 'r', 'prefix_fingerprint' => 'p'],
        ))->toArray()]]);
        $section = $this->section($run, ServiceSectionType::Song, 100, 300);
        $video = SongVideo::factory()->quarantined()->create(['service_section_id' => $section->id, 'asset_disk' => 'historic_staging', 'video_file_path' => 'sermons/songs/1/held.mp4']);
        Storage::disk('historic_staging')->put("historic-batches/{$plan}/".$video->video_file_path, 'video');
        $this->snapshot([$run->id]);

        $this->watch()->assertSuccessful();
        self::assertSame(0, $this->file('watch-status.json')['progress']['published_files_missing_at_start']);

        Storage::disk('historic_staging')->delete("historic-batches/{$plan}/".$video->video_file_path);

        $this->watch()->expectsOutputToContain('held.mp4')->assertFailed();
    }

    #[Test]
    #[DataProvider('chainsStillRunning')]
    public function a_re_cut_file_is_pending_in_staging_until_promoted_and_isolated_if_it_stalls(ProcessingStatus $status): void
    {
        // Round 2026-12-05, run 991: a re-cut writes its MP3 under a new key, and the row names it
        // before promotion moves it out of staging. A stop there paused the promotion itself.
        $run = $this->processingRun();
        $root = $this->stageRun($run);
        $run->forceFill(['status' => $status])->save();
        Sermon::query()->findOrFail($run->sermon_id)->forceFill([
            'livestream_processing_id' => $run->processing_id,
            'asset_disk' => 'historic_quarantine',
            'audio_file_path' => 'sermons/audio/original.mp3',
            'video_file_path' => null,
        ])->save();
        Storage::disk('historic_quarantine')->put('sermons/audio/original.mp3', 'audio');
        $this->snapshot([$run->id]);
        $this->watch()->assertSuccessful();

        Sermon::query()->findOrFail($run->sermon_id)->forceFill(['audio_file_path' => 'sermons/audio/recut.mp3'])->save();
        Storage::disk('historic_staging')->put($root.'/sermons/audio/recut.mp3', 'audio');
        $this->watch()->assertSuccessful();
        self::assertStringContainsString('recut.mp3', implode(' ', $this->file('watch-status.json')['warnings']));
        $this->assertNothingPaused();

        $run->forceFill(['status' => ProcessingStatus::Completed])->save();
        $this->watch()->assertSuccessful();
        self::assertSame([$run->id], $this->file('watch-status.json')['dispatch']['excluded_runs']);

        $this->travel(5)->minutes();
        Storage::disk('historic_quarantine')->put('sermons/audio/recut.mp3', 'audio');
        Storage::disk('historic_staging')->delete($root.'/sermons/audio/recut.mp3');
        $this->watch()->assertSuccessful();

        $status = $this->file('watch-status.json');
        self::assertSame([], $status['dispatch']['excluded_runs']);
        $promotion = collect($status['exceptions'])->firstWhere('kind', 'promotion_pending');
        self::assertNotNull($promotion['cleared_at']);
        $this->assertNothingPaused();
    }

    public static function chainsStillRunning(): array
    {
        return ['processing' => [ProcessingStatus::Processing], 'pending' => [ProcessingStatus::Pending]];
    }

    #[Test]
    public function missing_derived_audio_is_isolated_while_its_source_and_prior_copy_are_readable(): void
    {
        $run = $this->processingRun();
        $this->stageRun($run);
        $run->forceFill(['source_file_path' => 'source.mp4', 'file_size' => 6])->save();
        $this->mock(HistoricStagingContextRegistry::class)
            ->shouldReceive('within')->andReturnUsing(static fn ($context, $check): bool => $check());
        config(['media-processing.storage.temp_disk' => 'historic_temp']);
        Storage::disk('historic_temp')->put('source.mp4', 'source');

        $sermon = Sermon::findOrFail($run->sermon_id);
        $sermon->forceFill([
            'livestream_processing_id' => $run->processing_id,
            'asset_disk' => 'historic_quarantine',
            'publication_state' => SermonPublicationState::Quarantined,
            'audio_file_path' => 'original.mp3',
            'video_file_path' => null,
        ])->save();
        Storage::disk('historic_quarantine')->put('original.mp3', 'original');
        $this->snapshot([$run->id]);
        $this->watch()->assertSuccessful();

        $sermon->forceFill(['audio_file_path' => 'new.mp3'])->save();
        $this->watch()->assertSuccessful();
        $status = $this->file('watch-status.json');
        $loss = collect($status['exceptions'])->firstWhere('kind', 'bound_file_missing');
        self::assertTrue($loss['evidence']['verified_repairable']);
        self::assertSame([$run->id], $status['dispatch']['excluded_runs']);
        $this->assertNothingPaused();

        Storage::disk('historic_quarantine')->delete('original.mp3');
        $this->watch()->expectsOutputToContain('new.mp3')->assertFailed();
    }

    #[Test]
    public function a_file_on_neither_disk_stops_the_pass_even_while_its_chain_runs(): void
    {
        $run = $this->processingRun();
        $this->stageRun($run);
        $run->forceFill(['status' => ProcessingStatus::Processing])->save();
        $this->snapshot([$run->id]);
        $this->watch()->assertSuccessful();

        Sermon::query()->findOrFail($run->sermon_id)->forceFill([
            'livestream_processing_id' => $run->processing_id,
            'asset_disk' => 'historic_quarantine',
            'audio_file_path' => 'sermons/audio/lost.mp3',
            'video_file_path' => null,
        ])->save();

        $this->watch()->assertFailed();
        self::assertStringContainsString('lost.mp3', implode(' ', $this->file('watch-stop.json')['stops']));
    }

    #[Test]
    public function lost_draws_hold_detection_only_above_the_existing_bar(): void
    {
        $run = $this->processingRun();
        $this->snapshot([$run->id]);
        $this->watch()->assertSuccessful();
        $this->travel(1)->minutes();

        $this->ensembles($run, total: 9, losing: 2);
        $this->watch()->assertSuccessful();

        $this->ensembles($run, total: 10, losing: 2);
        $this->watch()->assertSuccessful();
        self::assertSame(['transcription' => false, 'detection' => true, 'cut' => false], $this->file('watch-status.json')['dispatch']['held_stages']);
        $this->assertNothingPaused();
    }

    #[Test]
    public function speaker_identification_runs_with_the_pass(): void
    {
        $run = $this->processingRun();
        $this->snapshot([$run->id]);
        config(['media-processing.speaker_identification.enabled' => true]);

        $this->watch()->expectsOutputToContain('no stop')->assertSuccessful();
    }

    #[Test]
    public function a_probe_failure_holds_dispatch_and_a_repeated_failure_pauses_the_round(): void
    {
        $run = $this->processingRun();
        $this->snapshot([$run->id]);
        $this->watch()->assertSuccessful();
        config(['filesystems.disks.historic_temp' => ['driver' => 'local', 'root' => '/dev/null/unreachable', 'throw' => true]]);
        Storage::forgetDisk('historic_temp');

        $this->watch()->assertSuccessful();
        self::assertSame(['transcription' => true, 'detection' => true, 'cut' => true], $this->file('watch-status.json')['dispatch']['held_stages']);
        $this->assertNothingPaused();

        $this->watch()->expectsOutputToContain('historic_temp')->assertFailed();
        Storage::fake('historic_temp');
        $this->watch()->expectsOutputToContain('stop latched')->assertFailed();
        self::assertNotEmpty($this->file('watch-stop.json')['paused']);
        self::assertNotEmpty($this->file('watch-stop.json')['reserved']);
    }

    #[Test]
    public function an_unavailable_mount_does_not_turn_its_apparent_file_loss_into_a_custody_breach(): void
    {
        $run = $this->processingRun();
        Sermon::findOrFail($run->sermon_id)->forceFill([
            'livestream_processing_id' => $run->processing_id,
            'asset_disk' => 'historic_quarantine',
            'audio_file_path' => 'kept.mp3',
            'video_file_path' => null,
        ])->save();
        Storage::disk('historic_quarantine')->put('kept.mp3', 'original');
        $this->snapshot([$run->id]);
        $this->watch()->assertSuccessful();

        Storage::fake('historic_quarantine');
        $probe = $this->partialMock(HistoricRoundStorage::class);
        $probe->shouldReceive('probe')->with('historic_quarantine')->andReturn('mount unreachable');
        $this->watch()->assertSuccessful();
        $status = $this->file('watch-status.json');
        self::assertArrayHasKey('disk_probe:historic_quarantine', $status['exceptions']);
        self::assertSame([], $status['stops']);
        $this->assertNothingPaused();
    }

    #[Test]
    public function a_listening_verdict_stops_the_pass_through_the_same_door(): void
    {
        // Wrong on listening is a stopping condition only the operator can raise; the /loop
        // session passes it here so it pauses the same queues and leaves the same record.
        $run = $this->processingRun();
        $this->snapshot([$run->id]);

        $this->artisan('historic-import:rerun-watch', ['snapshot' => $this->path('before.json'), '--stop' => 'listening: 936-sermon-start clips_word'])
            ->expectsOutputToContain('936-sermon-start clips_word')
            ->assertFailed();

        self::assertSame(['listening: 936-sermon-start clips_word'], $this->file('watch-stop.json')['stops']);
        foreach (app(HistoricRerunWatch::class)->queues() as $queue) {
            self::assertTrue(Queue::isPaused(config('queue.default'), $queue), "{$queue} was not paused");
        }
    }

    #[Test]
    public function too_little_internal_space_stops_the_pass(): void
    {
        $run = $this->processingRun();
        $this->snapshot([$run->id]);

        $this->artisan('historic-import:rerun-watch', ['snapshot' => $this->path('before.json'), '--once' => true, '--min-free-gb' => 1_000_000_000])
            ->expectsOutputToContain('internal disk has')
            ->assertFailed();
    }

    #[Test]
    public function replay_991_keeps_the_refused_talk_visible_after_staged_audio_clears(): void
    {
        $run = $this->processingRun();
        $root = $this->stageRun($run);
        $sermon = Sermon::findOrFail($run->sermon_id);
        $sermon->forceFill([
            'livestream_processing_id' => $run->processing_id,
            'asset_disk' => 'historic_quarantine',
            'audio_file_path' => 'audio/original.mp3',
            'video_file_path' => null,
        ])->save();
        Storage::disk('historic_quarantine')->put('audio/original.mp3', 'original');
        $talk = $this->section($run, ServiceSectionType::ShortTalk, 568, 820);
        $talk->forceFill(['extracted_audio_path' => 'audio/prior-talk.mp3'])->save();
        $this->snapshot([$run->id]);
        $this->watch()->assertSuccessful();

        $this->travel(1)->minutes();
        $run->forceFill(['status' => ProcessingStatus::Processing])->save();
        $sermon->forceFill(['audio_file_path' => 'audio/recut.mp3'])->save();
        Storage::disk('historic_staging')->put($root.'/audio/recut.mp3', 'recut');
        $this->watch()->assertSuccessful();

        $this->travel(22)->minutes();
        Storage::disk('historic_quarantine')->put('audio/recut.mp3', 'recut');
        Storage::disk('historic_staging')->delete($root.'/audio/recut.mp3');
        $talk->forceFill([
            'start_time' => 570.7,
            'end_time' => 815.5,
            'duration' => 244.8,
            'extracted_audio_path' => null,
            'metadata' => ['publication_candidate_extraction_blocked' => ['reason' => 'span_crosses_held_section']],
        ])->save();
        $run->forceFill(['status' => ProcessingStatus::Completed])->save();

        $this->watch()->assertSuccessful();
        $status = $this->file('watch-status.json');
        $exceptions = collect($status['exceptions']);
        $promotion = $exceptions->firstWhere('kind', 'promotion_pending');
        $refusal = $exceptions->firstWhere('kind', 'cut_refused');
        self::assertFalse($promotion['active']);
        self::assertNotSame($promotion['first_seen'], $promotion['cleared_at']);
        self::assertTrue($refusal['active']);
        self::assertSame('isolate', $refusal['action']);
        self::assertSame('span_crosses_held_section', $refusal['evidence']['reason']);
        self::assertSame([$run->id], $status['dispatch']['excluded_runs']);
        $this->assertNothingPaused();
        $this->artisan('historic-import:rerun-diff', ['snapshot' => $this->path('before.json')])
            ->expectsOutputToContain('withheld from acceptance')
            ->assertFailed();
    }

    /**
     * Run 956, 2026-12-06: a talk published after its run promoted stayed bound to staging, where
     * its file exists, so nothing reported it and the canary's cut was approved. Residue from before
     * the pass is not this pass's to answer for until the pass has cut the member.
     */
    #[Test]
    public function a_member_cut_in_this_pass_with_an_output_left_on_staging_is_isolated(): void
    {
        $run = $this->processingRun();
        $root = $this->stageRun($run);
        Sermon::factory()->create([
            'livestream_processing_id' => $run->processing_id,
            'publication_state' => SermonPublicationState::Quarantined,
            'asset_disk' => 'historic_staging',
            'video_file_path' => 'sermons/sections/9/talk.mp4',
            'audio_file_path' => null,
        ]);
        Storage::disk('historic_staging')->put($root.'/sermons/sections/9/talk.mp4', 'talk');
        $this->snapshot([$run->id]);

        $this->watch()->assertSuccessful();
        self::assertSame([], $this->file('watch-status.json')['dispatch']['excluded_runs']);

        $run->putCorpusRerunStamp(['grounds' => 'corpus_rerun', 'git_commit' => $this->snapshotCommit(), 'code_revision' => $this->snapshotRevision(), 'dispatched_at' => now()->toIso8601String(), 'media' => 'extracted']);
        $this->watch()->assertSuccessful();

        $status = $this->file('watch-status.json');
        self::assertSame([$run->id], $status['dispatch']['excluded_runs']);
        $left = collect($status['exceptions'])->firstWhere('kind', 'output_left_on_staging');
        self::assertTrue($left['active']);
        self::assertSame('isolate', $left['action']);
        $this->assertNothingPaused();
    }

    /** A promoted output whose record still names its old place has lost the record of its bytes. */
    #[Test]
    public function a_member_cut_in_this_pass_whose_output_record_disagrees_with_its_binding_is_isolated(): void
    {
        $run = $this->processingRun();
        $root = $this->stageRun($run);
        $section = $this->section($run, ServiceSectionType::ShortTalk, 568, 820);
        Storage::disk('historic_staging')->put('section-publications/9/video.mp4', 'talk');
        Storage::disk('historic_staging')->put($root.'/section-publications/9/video.mp4', 'talk');
        $outputs = app(RecordedVideoOutput::class);
        $outputs->record($run->fresh(), 'section_'.$section->id, 'historic_staging', 'section-publications/9/video.mp4', $outputs->provenance($run->fresh()));
        Storage::disk('historic_staging')->deleteDirectory('section-publications');
        Storage::disk('historic_staging')->deleteDirectory($root.'/section-publications');
        $section->forceFill(['asset_disk' => 'historic_quarantine', 'extracted_video_path' => 'section-publications/9/video.mp4'])->save();
        Storage::disk('historic_quarantine')->put('section-publications/9/video.mp4', 'talk');
        $this->snapshot([$run->id]);

        $this->watch()->assertSuccessful();
        self::assertSame([], $this->file('watch-status.json')['dispatch']['excluded_runs']);

        $run->putCorpusRerunStamp(['grounds' => 'corpus_rerun', 'git_commit' => $this->snapshotCommit(), 'code_revision' => $this->snapshotRevision(), 'dispatched_at' => now()->toIso8601String(), 'media' => 'extracted']);
        $this->watch()->assertSuccessful();

        $status = $this->file('watch-status.json');
        self::assertSame([$run->id], $status['dispatch']['excluded_runs']);
        self::assertSame('isolate', collect($status['exceptions'])->firstWhere('kind', 'output_record_disagrees')['action']);
    }

    /**
     * A re-cut song held for review keeps its earlier clip public; the section's record then names the
     * held replacement, not the published song video, and both are in quarantine (961 §825, 976 §958,
     * 2026-12-06).
     */
    #[Test]
    public function a_published_song_whose_replacement_is_held_for_review_is_not_isolated(): void
    {
        $run = $this->processingRun();
        $this->stageRun($run);
        $section = $this->section($run, ServiceSectionType::Song, 300, 420);
        $held = 'section-publications/'.$section->id.'-abc/held/video.mp4';
        Storage::disk('historic_quarantine')->put($held, 'held cut');
        $outputs = app(RecordedVideoOutput::class);
        $outputs->record($run->fresh(), 'section_'.$section->id, 'historic_quarantine', $held, $outputs->provenance($run->fresh()));
        $section->forceFill([
            'asset_disk' => 'historic_quarantine',
            'extracted_video_path' => $held,
            'publication_status' => ServiceSectionPublicationStatus::Published,
            'published_at' => now(),
            'extracted_at' => now(),
            'metadata' => [
                'publication_candidate_extraction' => ['candidate_id' => 'held-cut'],
                'song_video_extraction' => ['candidate_id' => 'published-cut'],
                'song_publication_review' => ['reasons' => [['kind' => 'song_loudness_missed', 'detail' => 'off target']]],
            ],
        ])->save();
        SongVideo::factory()->quarantined()->create(['service_section_id' => $section->id, 'asset_disk' => 'historic_quarantine', 'video_file_path' => 'sermons/songs/1/published.mp4']);
        Storage::disk('historic_quarantine')->put('sermons/songs/1/published.mp4', 'published cut');
        $this->snapshot([$run->id]);
        $this->watch()->assertSuccessful();

        $run->putCorpusRerunStamp(['grounds' => 'corpus_rerun', 'git_commit' => $this->snapshotCommit(), 'code_revision' => $this->snapshotRevision(), 'dispatched_at' => now()->toIso8601String(), 'media' => 'extracted']);
        $this->watch()->assertSuccessful();

        $status = $this->file('watch-status.json');
        self::assertSame([], $status['dispatch']['excluded_runs']);
        self::assertNull(collect($status['exceptions'])->firstWhere('kind', 'output_record_disagrees'));
    }

    #[Test]
    public function a_refusal_standing_at_the_snapshot_does_not_isolate_a_member_until_this_pass_has_cut_it(): void
    {
        $run = $this->processingRun();
        $this->section($run, ServiceSectionType::ShortTalk, 568, 820)
            ->forceFill(['metadata' => ['publication_candidate_extraction_blocked' => ['reason' => 'cut_plan_invalid']]])->save();
        $this->snapshot([$run->id]);

        $this->watch()->assertSuccessful();

        self::assertSame([], $this->file('watch-status.json')['dispatch']['excluded_runs']);

        $run->putCorpusRerunStamp(['grounds' => 'corpus_rerun', 'git_commit' => $this->snapshotCommit(), 'code_revision' => $this->snapshotRevision(), 'dispatched_at' => now()->toIso8601String(), 'media' => 'extracted']);

        $this->watch()->assertSuccessful();

        self::assertSame([$run->id], $this->file('watch-status.json')['dispatch']['excluded_runs']);
    }

    #[Test]
    public function replay_of_archived_timing_failures_isolates_one_and_holds_cutting_after_independent_recurrence(): void
    {
        $first = $this->processingRun();
        $second = $this->processingRun();
        $unrelated = $this->processingRun();
        $this->snapshot([$first->id, $second->id, $unrelated->id]);
        $this->watch()->assertSuccessful();

        // Archived Nov 3 events ended early by different amounts in the same timing check.
        $firstFailure = 'App\Exceptions\VideoProcessingException: Timing check: video start or duration differs (ends at 12.833333s, expected 115.304000s) in /var/www/html/app/Services/Media/Video/SourceAwareMediaTimingChecker.php:114';
        $secondFailure = 'App\Exceptions\VideoProcessingException: Timing check: video start or duration differs (ends at 65.933333s, expected 118.010000s) in /var/www/html/app/Services/Media/Video/SourceAwareMediaTimingChecker.php:114';
        $this->failedJob(now(), new PrepareSectionPublicationCandidates($first), 'historic-ffmpeg', $firstFailure);
        $this->failedJob(now(), new PrepareSectionPublicationCandidates($first), 'historic-ffmpeg', $firstFailure);
        $this->watch()->assertSuccessful();
        $decision = $this->file('watch-status.json')['dispatch'];
        self::assertFalse($decision['held_stages']['cut']);
        self::assertSame([$first->id], $decision['excluded_runs']);

        $this->failedJob(now(), new PrepareSectionPublicationCandidates($second), 'historic-ffmpeg', $secondFailure);
        $this->watch()->assertSuccessful();
        $decision = $this->file('watch-status.json')['dispatch'];
        self::assertTrue($decision['held_stages']['cut']);
        self::assertFalse($decision['held_stages']['detection']);
        self::assertSame([$first->id, $second->id], $decision['excluded_runs']);
        $this->assertNothingPaused();
    }

    #[Test]
    public function replay_of_the_9_point_6_gb_disk_event_still_pauses_the_shared_writers(): void
    {
        $run = $this->processingRun();
        $this->snapshot([$run->id]);
        $this->partialMock(HistoricRoundStorage::class)->shouldReceive('freeGigabytes')->withNoArgs()->andReturn(9.6, 26.1);

        $arguments = ['snapshot' => $this->path('before.json'), '--once' => true];
        $this->artisan('historic-import:rerun-watch', $arguments)->expectsOutputToContain('internal disk has 9.6 GB free (stop below 10.0)')->assertFailed();
        $stop = $this->file('watch-stop.json');
        self::assertCount(count(app(HistoricRerunWatch::class)->queues()), $stop['paused']);
        self::assertSame([], $stop['errors']);

        $this->artisan('historic-import:rerun-watch', $arguments)->expectsOutputToContain('stop latched')->assertFailed();
        $status = $this->file('watch-status.json');
        self::assertSame(26.1, $status['progress']['internal_free_gb']);
        self::assertFalse($status['exceptions']['low_capacity:']['active']);
        self::assertNotEmpty($status['pause']['reserved']);
    }

    #[Test]
    public function expansion_requires_a_completed_canary_and_a_fresh_decision_bound_to_the_exact_snapshot(): void
    {
        $canary = $this->processingRun();
        $next = $this->processingRun();
        $this->snapshot([$canary->id, $next->id]);
        $this->watch()->assertSuccessful();
        $snapshot = HistoricRerunSnapshot::fromFile($this->absolute('before.json'));
        $dispatch = app(HistoricRoundDispatch::class);
        $presence = $dispatch->claimWatcher($this->absolute(''), $snapshot);
        $send = static fn (): array => ['outcome' => 'dispatched', 'reason' => 'queued'];
        $attempt = fn (int $id, bool $isCanary = false): array => $dispatch->attempt($this->absolute(''), $snapshot, 'cut', $id, $isCanary, $send);

        self::assertSame('refused', $attempt($next->id)['outcome']);
        self::assertSame('dispatched', $attempt($canary->id, true)['outcome']);
        self::assertSame('refused', $attempt($next->id, true)['outcome']);

        $approve = fn (): PendingCommand => $this->artisan('historic-import:rerun-watch', [
            'snapshot' => $this->path('before.json'), '--min-free-gb' => 0, '--approve-canary' => (string) $canary->id,
        ]);
        $approve()->assertFailed();

        $this->mock(QueuedRunJobs::class)->shouldReceive('naming')->with($canary->id)->andReturn([]);
        $canary->putCorpusRerunStamp([
            'git_commit' => $snapshot->gitCommit,
            'code_revision' => $snapshot->codeRevision,
            'worker_commit' => $snapshot->gitCommit,
            'worker_code_revision' => $snapshot->codeRevision,
            'extraction_snapshot_file_sha256' => $snapshot->fileSha256,
            'extraction_dispatched_at' => now()->toIso8601String(),
            'media' => 'extracted',
        ]);
        $approve()->assertSuccessful();
        self::assertSame('dispatched', $attempt($next->id)['outcome']);

        fclose($presence);
        self::assertSame('the watcher is not running for this snapshot', $attempt($next->id)['reason']);
        $approve()->assertFailed();
        $presence = $dispatch->claimWatcher($this->absolute(''), $snapshot);

        $before = File::get($this->absolute('before.json'));
        File::append($this->absolute('before.json'), "\n");
        $changed = HistoricRerunSnapshot::fromFile($this->absolute('before.json'));
        self::assertSame('no watcher decision for this snapshot', $dispatch->attempt($this->absolute(''), $changed, 'cut', $next->id, false, $send)['reason']);
        File::put($this->absolute('before.json'), $before);

        $this->travel(11)->minutes();
        self::assertSame('the watcher decision has expired', $attempt($next->id)['reason']);
        $this->watch()->assertSuccessful();
        self::assertSame('dispatched', $attempt($next->id)['outcome']);

        $this->failedJob(now(), new PrepareSectionPublicationCandidates($canary), 'historic-ffmpeg');
        $this->watch()->assertSuccessful();
        self::assertSame('this stage is awaiting canary approval', $attempt($next->id)['reason']);
        $approve()->assertFailed();
        fclose($presence);
        $this->assertNothingPaused();
    }

    /**
     * The approval is a machine check: the canary's dispatched stage settled on this snapshot's code
     * with nothing open against it. With --auto-approve the watcher records it itself.
     */
    #[Test]
    public function the_watcher_approves_a_settled_canary_stage_itself_when_asked_to(): void
    {
        $canary = $this->processingRun();
        $next = $this->processingRun();
        $this->snapshot([$canary->id, $next->id]);
        $this->watch()->assertSuccessful();
        $snapshot = HistoricRerunSnapshot::fromFile($this->absolute('before.json'));
        $dispatch = app(HistoricRoundDispatch::class);
        $presence = $dispatch->claimWatcher($this->absolute(''), $snapshot);
        $send = static fn (): array => ['outcome' => 'dispatched', 'reason' => 'queued'];
        $attempt = fn (int $id, bool $isCanary = false): array => $dispatch->attempt($this->absolute(''), $snapshot, 'cut', $id, $isCanary, $send);
        $autoWatch = fn (): PendingCommand => $this->artisan('historic-import:rerun-watch', [
            'snapshot' => $this->path('before.json'), '--once' => true, '--min-free-gb' => 0, '--auto-approve' => true,
        ]);

        self::assertSame('dispatched', $attempt($canary->id, true)['outcome']);
        $autoWatch()->assertSuccessful();
        self::assertSame('this stage is awaiting canary approval', $attempt($next->id)['reason'], 'An unsettled canary is not approved.');

        $this->mock(QueuedRunJobs::class)->shouldReceive('naming')->with($canary->id)->andReturn([]);
        $canary->putCorpusRerunStamp([
            'git_commit' => $snapshot->gitCommit,
            'code_revision' => $snapshot->codeRevision,
            'worker_commit' => $snapshot->gitCommit,
            'worker_code_revision' => $snapshot->codeRevision,
            'extraction_snapshot_file_sha256' => $snapshot->fileSha256,
            'extraction_dispatched_at' => now()->toIso8601String(),
            'media' => 'extracted',
        ]);
        $this->watch()->assertSuccessful();
        self::assertSame('this stage is awaiting canary approval', $attempt($next->id)['reason'], 'Without the option the watcher only observes.');

        $autoWatch()->assertSuccessful();
        self::assertSame(['cut'], $this->file('watch-canary.json')['approved_stages']);
        self::assertSame('dispatched', $attempt($next->id)['outcome']);
        fclose($presence);
    }

    /**
     * Parking a canary excludes it but keeps its completed stage; the approval its exclusion clears
     * must not be recorded again on the same check (Codex review, 2026-12-06).
     */
    #[Test]
    public function an_excluded_canary_is_not_approved_even_when_its_stage_has_settled(): void
    {
        $canary = $this->processingRun();
        $next = $this->processingRun();
        $this->snapshot([$canary->id, $next->id]);
        $this->watch()->assertSuccessful();
        $snapshot = HistoricRerunSnapshot::fromFile($this->absolute('before.json'));
        $dispatch = app(HistoricRoundDispatch::class);
        $presence = $dispatch->claimWatcher($this->absolute(''), $snapshot);
        $send = static fn (): array => ['outcome' => 'dispatched', 'reason' => 'queued'];
        self::assertSame('dispatched', $dispatch->attempt($this->absolute(''), $snapshot, 'cut', $canary->id, true, $send)['outcome']);
        $this->mock(QueuedRunJobs::class)->shouldReceive('naming')->with($canary->id)->andReturn([]);
        $canary->putCorpusRerunStamp([
            'git_commit' => $snapshot->gitCommit,
            'code_revision' => $snapshot->codeRevision,
            'worker_commit' => $snapshot->gitCommit,
            'worker_code_revision' => $snapshot->codeRevision,
            'extraction_snapshot_file_sha256' => $snapshot->fileSha256,
            'extraction_dispatched_at' => now()->toIso8601String(),
            'media' => 'extracted',
        ]);
        File::put($this->absolute('watch-state.json'), json_encode([...$this->file('watch-state.json'), 'parked' => [$canary->id]]));

        $this->artisan('historic-import:rerun-watch', [
            'snapshot' => $this->path('before.json'), '--once' => true, '--min-free-gb' => 0, '--auto-approve' => true,
        ])->assertSuccessful();

        self::assertContains($canary->id, $this->file('watch-status.json')['dispatch']['excluded_runs']);
        self::assertSame([], $this->file('watch-canary.json')['approved_stages'] ?? []);
        self::assertSame('this stage is awaiting canary approval', $dispatch->attempt($this->absolute(''), $snapshot, 'cut', $next->id, false, $send)['reason']);
        fclose($presence);
    }

    /**
     * A canary whose chain is still running has nothing wrong with it yet. "Pending" withholds a new
     * approval, but it cleared those already given: approving the cut on 2026-12-06 removed the
     * approved detection, so the next group could not be re-detected.
     */
    #[Test]
    public function a_pending_finding_on_the_canary_keeps_the_stages_already_approved(): void
    {
        $canary = $this->processingRun();
        $sibling = $this->processingRun();
        $next = $this->processingRun();
        $this->snapshot([$canary->id, $next->id]);
        $this->watch()->assertSuccessful();
        $snapshot = HistoricRerunSnapshot::fromFile($this->absolute('before.json'));
        $dispatch = app(HistoricRoundDispatch::class);
        $presence = $dispatch->claimWatcher($this->absolute(''), $snapshot);
        $dispatch->write($this->absolute('watch-canary.json'), [
            'snapshot_sha256' => $snapshot->fileSha256, 'run_id' => $canary->id, 'dispatched_stage' => 'cut', 'approved_stages' => ['detection'],
        ]);

        $canary->putCorpusRerunStamp(['grounds' => 'corpus_rerun', 'git_commit' => $this->snapshotCommit(), 'code_revision' => $this->snapshotRevision(), 'dispatched_at' => now()->toIso8601String()]);
        $canary->forceFill(['status' => 'processing', 'superseded_at' => now(), 'superseded_by_processing_log_id' => $sibling->id])->save();
        $this->watch()->assertSuccessful();

        self::assertSame('pending', collect($this->file('watch-status.json')['exceptions'])->firstWhere('kind', 'superseded')['action']);
        self::assertSame(['detection'], $this->file('watch-canary.json')['approved_stages']);
        $send = static fn (): array => ['outcome' => 'dispatched', 'reason' => 'queued'];
        self::assertSame('dispatched', $dispatch->attempt($this->absolute(''), $snapshot, 'detection', $next->id, false, $send)['outcome']);

        $canary->forceFill(['status' => 'completed'])->save();
        $this->watch()->assertSuccessful();
        self::assertSame([], $this->file('watch-canary.json')['approved_stages'], 'A settled supersession isolates the canary and clears its approvals.');
        fclose($presence);
    }

    private function watch(): PendingCommand
    {
        return $this->artisan('historic-import:rerun-watch', ['snapshot' => $this->path('before.json'), '--once' => true, '--min-free-gb' => 0]);
    }

    private function assertNothingPaused(): void
    {
        foreach (app(HistoricRerunWatch::class)->queues() as $queue) {
            self::assertFalse(Queue::isPaused(config('queue.default'), $queue), "{$queue} was paused");
        }
    }

    private function failedJob(\DateTimeInterface $at, ?object $job = null, string $queue = 'historic-orchestration', string $exception = 'RuntimeException: test'): string
    {
        $id = (string) Str::uuid();
        DB::table('failed_jobs')->insert([
            'uuid' => $id,
            'connection' => 'redis',
            'queue' => $queue,
            'payload' => json_encode($job === null
                ? ['displayName' => 'App\\Jobs\\AutoPublishServiceSection']
                : ['displayName' => $job::class, 'data' => ['commandName' => $job::class, 'command' => serialize($job)]]),
            'exception' => $exception."\n#0 trace",
            'failed_at' => $at,
        ]);

        return $id;
    }

    private function ensembles(MediaProcessingLog $run, int $total, int $losing): void
    {
        $evidence = [];
        for ($index = 0; $index < $total; $index++) {
            $evidence[] = [
                'attempt_id' => "attempt-{$index}",
                'started_at' => now()->toIso8601String(),
                'outcomes' => [
                    ['slot' => 0, 'status' => $index < $losing ? 'unavailable' : 'valid'],
                    ['slot' => 1, 'status' => 'valid'],
                    ['slot' => 2, 'status' => 'invalid'],
                    ['slot' => 3, 'status' => 'valid'],
                ],
            ];
        }

        $run->writeProcessingMetadata(static fn (array $metadata): array => [...$metadata, 'service_structure_ensemble' => $evidence]);
    }

    private function snapshotCommit(): ?string
    {
        return $this->file('before.json')['git_commit'] ?? null;
    }

    private function snapshotRevision(): ?string
    {
        return $this->file('before.json')['code_revision'] ?? null;
    }

    private function processingRun(): MediaProcessingLog
    {
        return MediaProcessingLog::factory()->livestream()->completed()->create([
            // A passage of its own: the factory's few random references collide when a test makes two runs.
            'sermon_id' => Sermon::factory()->create([
                'reference' => 'John 3:16',
                'scripture_passage_id' => ScripturePassage::factory()->create(['normalized_reference' => 'John 3:'.(ScripturePassage::query()->count() + 1)]),
            ])->id,
            'sermon_start_time' => 600.0,
            'sermon_end_time' => 2400.0,
        ]);
    }

    /**
     * @param  list<array<string, mixed>>  $holds
     */
    private function section(MediaProcessingLog $run, ServiceSectionType $type, float $start, float $end, array $holds = []): ServiceSection
    {
        return ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id,
            'church_service_item_id' => null,
            'section_type' => $type,
            'section_order' => (int) $start,
            'title' => ucfirst($type->value),
            'start_time' => $start,
            'end_time' => $end,
            'duration' => $end - $start,
            'metadata' => $holds === [] ? [] : ['content_holds' => $holds, 'review_flags' => ['content_defect_hold']],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function hold(string $reason): array
    {
        return [
            'reason' => $reason,
            'evidence' => 'test',
            'found_by' => ContentHoldCheck::LoopScreen->value,
            'start_time' => 100,
            'end_time' => 300,
            'held_at' => '2026-09-24T00:00:00+00:00',
        ];
    }

    /**
     * @param  list<int>  $runIds
     */
    private function snapshot(array $runIds): void
    {
        $this->artisan('historic-import:rerun-snapshot', ['runs' => $runIds, '--output' => $this->path('before.json')])
            ->assertSuccessful();
    }

    private function stageRun(MediaProcessingLog $run): string
    {
        $plan = str_repeat('b', 64);
        $run->writeProcessingMetadata(static fn (array $metadata): array => [...$metadata, 'historic_import' => ['staging_context' => (new HistoricStagingContext(
            manifestHash: str_repeat('a', 64),
            planHash: $plan,
            stagingDisk: 'historic_staging',
            batchRoot: "historic-batches/{$plan}",
            storageIdentity: ['driver' => 'local', 'bucket' => null, 'root_fingerprint' => 'r', 'prefix_fingerprint' => 'p'],
        ))->toArray()]]);

        return "historic-batches/{$plan}";
    }

    private function path(string $name): string
    {
        return $this->directory.'/'.$name;
    }

    private function absolute(string $name): string
    {
        return storage_path('app/private/'.$this->path($name));
    }

    /**
     * @return array<string, mixed>
     */
    private function file(string $name): array
    {
        return json_decode((string) file_get_contents($this->absolute($name)), true);
    }
}
