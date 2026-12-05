<?php

declare(strict_types=1);

namespace Tests\Feature\Console;

use App\Data\HistoricStagingContext;
use App\Enums\ContentHoldCheck;
use App\Enums\ProcessingStatus;
use App\Enums\ServiceSectionType;
use App\Jobs\PromoteHistoricAssets;
use App\Models\ChurchService;
use App\Models\MediaProcessingLog;
use App\Models\ScripturePassage;
use App\Models\Sermon;
use App\Models\ServiceSection;
use App\Models\Song;
use App\Models\SongVideo;
use App\Services\HistoricMedia\HistoricRerunWatch;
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
    public function a_job_that_fails_after_the_watch_began_stops_the_pass_and_an_earlier_one_does_not(): void
    {
        $run = $this->processingRun();
        $this->snapshot([$run->id]);
        $this->failedJob(now()->subHour());

        $this->watch()->assertSuccessful();

        $this->travel(1)->minutes();
        $this->failedJob(now());

        $this->watch()->expectsOutputToContain('job failed on historic-orchestration')->assertFailed();
    }

    /**
     * Full pass 2026-10-10: the main and Tier B watches both stopped for every failed job,
     * whichever pass its run was in, so each was resumed by moving both start times.
     */
    #[Test]
    public function a_job_failing_for_a_run_outside_the_pass_is_a_warning_and_one_for_a_member_stops_it(): void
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
        $this->watch()->expectsOutputToContain('job failed on historic-orchestration')->assertFailed();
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
     * While a member's chain is still running, supersession is pending; once it settles, it stops.
     */
    #[Test]
    public function a_member_superseded_mid_chain_is_pending_and_stops_only_once_its_chain_settles(): void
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

        $this->watch()->expectsOutputToContain('run was superseded by the re-run')->assertFailed();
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
    public function a_member_superseded_before_its_chain_starts_still_stops(): void
    {
        $member = $this->processingRun();
        $sibling = $this->processingRun();
        $this->snapshot([$member->id]);

        $member->forceFill(['superseded_at' => now(), 'superseded_by_processing_log_id' => $sibling->id])->save();

        $this->watch()->expectsOutputToContain('run was superseded by the re-run')->assertFailed();
    }

    /**
     * Full pass 2026-10-10: a stop that is a lasting state (run 1002 superseded by a failed weekly
     * run) recurs on every look, so resuming after it only pauses the pass again five minutes later.
     * The operator can acknowledge that exact stop; it is then a warning, and any other stop still
     * pauses the pass.
     */
    #[Test]
    public function an_acknowledged_stop_is_a_warning_and_any_other_stop_still_pauses(): void
    {
        $run = $this->processingRun();
        $this->snapshot([$run->id]);
        $this->watch()->assertSuccessful();

        $this->travel(1)->minutes();
        $this->failedJob(now());
        $this->watch()->assertFailed();

        $stop = $this->file('watch-stop.json')['stops'][0];
        $state = $this->file('watch-state.json');
        File::put($this->absolute('watch-state.json'), json_encode([...$state, 'acknowledged' => [$stop]]));
        File::delete($this->absolute('watch-stop.json'));
        foreach (app(HistoricRerunWatch::class)->queues() as $queue) {
            Queue::resume(config('queue.default'), $queue);
        }

        $this->watch()->assertSuccessful();
        self::assertContains('acknowledged stop: '.$stop, $this->file('watch-status.json')['warnings']);
        $this->assertNothingPaused();

        $this->travel(1)->minutes();
        DB::table('failed_jobs')->insert([
            'uuid' => (string) Str::uuid(),
            'connection' => 'redis',
            'queue' => 'historic-ffmpeg',
            'payload' => json_encode(['displayName' => 'App\\Jobs\\ExtractSermon']),
            'exception' => "RuntimeException: another\n#0 trace",
            'failed_at' => now(),
        ]);
        $this->watch()->expectsOutputToContain('job failed on historic-ffmpeg')->assertFailed();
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
    public function a_re_cut_file_still_in_staging_is_pending_while_its_chain_runs_and_stops_once_it_settles(ProcessingStatus $status): void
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
        $this->watch()->assertFailed();
        self::assertStringContainsString('published file missing', $this->file('watch-stop.json')['stops'][0]);
    }

    public static function chainsStillRunning(): array
    {
        return ['processing' => [ProcessingStatus::Processing], 'pending' => [ProcessingStatus::Pending]];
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
    public function lost_draws_stop_the_pass_only_above_the_bar_once_enough_ensembles_have_run(): void
    {
        $run = $this->processingRun();
        $this->snapshot([$run->id]);
        $this->watch()->assertSuccessful();
        $this->travel(1)->minutes();

        $this->ensembles($run, total: 9, losing: 2);
        $this->watch()->assertSuccessful();

        $this->ensembles($run, total: 10, losing: 2);
        $this->watch()->expectsOutputToContain('2 of 10 ensembles lost a draw')->assertFailed();
    }

    #[Test]
    public function speaker_identification_enabled_stops_the_pass(): void
    {
        $run = $this->processingRun();
        $this->snapshot([$run->id]);
        config(['media-processing.speaker_identification.enabled' => true]);

        $this->watch()->expectsOutputToContain('speaker identification is enabled')->assertFailed();
    }

    #[Test]
    public function an_unwritable_historic_disk_stops_the_pass(): void
    {
        $run = $this->processingRun();
        $this->snapshot([$run->id]);
        config(['filesystems.disks.historic_temp' => ['driver' => 'local', 'root' => '/dev/null/unreachable', 'throw' => true]]);
        Storage::forgetDisk('historic_temp');

        $this->watch()->expectsOutputToContain('historic_temp')->assertFailed();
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

    private function failedJob(\DateTimeInterface $at, ?object $job = null): void
    {
        DB::table('failed_jobs')->insert([
            'uuid' => (string) Str::uuid(),
            'connection' => 'redis',
            'queue' => 'historic-orchestration',
            'payload' => json_encode($job === null
                ? ['displayName' => 'App\\Jobs\\AutoPublishServiceSection']
                : ['displayName' => $job::class, 'data' => ['commandName' => $job::class, 'command' => serialize($job)]]),
            'exception' => "RuntimeException: test\n#0 trace",
            'failed_at' => $at,
        ]);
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
