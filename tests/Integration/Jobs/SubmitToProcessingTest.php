<?php

declare(strict_types=1);

namespace Tests\Integration\Jobs;

use App\Data\SermonCreationOptions;
use App\Enums\ProcessingIntent;
use App\Enums\ProcessingStatus;
use App\Enums\SermonPublicationState;
use App\Enums\SermonSourceType;
use App\Enums\TalkType;
use App\Jobs\CleanupTemporaryFiles;
use App\Jobs\IdentifySpeaker;
use App\Jobs\PrepareSectionPublicationCandidates;
use App\Jobs\PromoteHistoricAssets;
use App\Jobs\SendCompletionNotification;
use App\Jobs\StoreSermonVideo;
use App\Jobs\SubmitToProcessing;
use App\Models\ChurchService;
use App\Models\HistoricImportNestedJob;
use App\Models\MediaProcessingLog;
use App\Models\Sermon;
use App\Services\Processing\MediaProcessingRunTransitionService;
use App\Services\Sermon\SermonCreationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\CreatesHistoricImportOperations;
use Tests\TestCase;

class SubmitToProcessingTest extends TestCase
{
    use CreatesHistoricImportOperations;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
    }

    #[Test]
    public function it_has_correct_retry_configuration(): void
    {
        $log = MediaProcessingLog::factory()->livestream()->pending()->make();
        $job = new SubmitToProcessing($log);

        $this->assertEquals(3, $job->tries);
        $this->assertEquals(1800, $job->timeout);
    }

    #[Test]
    public function it_throws_when_audio_file_path_is_missing(): void
    {
        $log = MediaProcessingLog::factory()->livestream()->processing()->create([
            'audio_file_path' => null,
        ]);

        $mockCreationService = $this->createStub(SermonCreationService::class);

        Log::shouldReceive('info')->atLeast()->once();
        Log::shouldReceive('error')->atLeast()->once();

        $job = new SubmitToProcessing($log);

        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('Sermon audio path not found in processing log');

        $this->handleJob($job, $mockCreationService);
    }

    #[Test]
    public function it_throws_when_audio_file_not_found_on_disk(): void
    {
        Storage::fake('public');

        $log = MediaProcessingLog::factory()->livestream()->processing()->create([
            'audio_file_path' => 'sermons/audio/missing-file.mp3',
        ]);

        $mockCreationService = $this->createStub(SermonCreationService::class);

        Log::shouldReceive('info')->atLeast()->once();
        Log::shouldReceive('error')->atLeast()->once();
        Log::shouldReceive('warning')->zeroOrMoreTimes();

        config(['media-processing.storage.sermon_disk' => 'public']);

        $job = new SubmitToProcessing($log);

        $this->expectException(\Exception::class);
        $this->expectExceptionMessageMatches('/Sermon audio file not found/');

        $this->handleJob($job, $mockCreationService);
    }

    #[Test]
    public function it_creates_sermon_with_observed_duration_for_a_concat_extraction(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('sermons/audio/test-audio.mp3', 'fake-audio-content');

        config(['media-processing.storage.sermon_disk' => 'public']);

        $log = MediaProcessingLog::factory()->livestream()->processing()->create([
            'audio_file_path' => 'sermons/audio/test-audio.mp3',
            'original_filename' => '2026-01-15-livestream.mp4',
            'video_file_path' => 'temp/video.mp4',
            'sermon_start_time' => 120.0,
            'sermon_end_time' => 2100.0,
            'processing_metadata' => [
                'sermon_extraction_plan' => [
                    'mode' => 'concat_spans',
                    'segments' => [
                        ['start_time' => 120.0, 'end_time' => 300.0],
                        ['start_time' => 900.0, 'end_time' => 2100.0],
                    ],
                ],
                'trim' => [
                    'final_duration' => 1380.0,
                    'observed_duration' => 1325.25,
                ],
            ],
        ]);

        $createdSermon = Sermon::factory()->create();

        $mockCreationService = $this->createMock(SermonCreationService::class);
        $mockCreationService->expects($this->once())
            ->method('createSermon')
            ->with(
                $this->isInstanceOf(MediaProcessingLog::class),
                $this->callback(function (SermonCreationOptions $options): bool {
                    return $options->duration === 1325.25
                        && $options->resolvedDuration() === 1325.25;
                }),
            )
            ->willReturn($createdSermon);

        Log::shouldReceive('info')->atLeast()->once();
        Log::shouldReceive('warning')->zeroOrMoreTimes();

        $job = new SubmitToProcessing($log);
        $this->handleJob($job, $mockCreationService);

        $log->refresh();
        $this->assertEquals($createdSermon->id, $log->sermon_id);
        $this->assertEquals('sermon_submitted', $log->current_step);
        $this->assertStoresTheVideoNext($job);
    }

    /**
     * 894 resumed at sermon creation after its cut, and failed on 1126's sermon custody. It
     * adopts that better recording's sermon instead: no sermon row, no video, nothing written.
     */
    #[Test]
    public function it_adopts_the_sermon_a_better_recording_holds_instead_of_failing_on_its_custody(): void
    {
        Bus::fake();

        $service = ChurchService::factory()->create();
        $capture = MediaProcessingLog::factory()->create([
            'church_service_id' => $service->id,
            'processing_metadata' => ['format_details' => ['height' => 1080, 'bit_rate' => 2_663_497]],
        ]);
        $held = Sermon::factory()->create(['livestream_processing_id' => $capture->processing_id, 'content_type' => TalkType::Sermon, 'duration' => 2007.8]);
        $log = MediaProcessingLog::factory()->livestream()->processing()->create([
            'church_service_id' => $service->id,
            'audio_file_path' => 'sermons/audio/test-audio.mp3',
            'sermon_start_time' => 300.0,
            'sermon_end_time' => 2037.0,
            'processing_metadata' => ['format_details' => ['height' => 720, 'bit_rate' => 490_906]],
        ]);

        $mockCreationService = $this->createMock(SermonCreationService::class);
        $mockCreationService->expects($this->never())->method('createSermon');

        $this->handleJob(new SubmitToProcessing($log), $mockCreationService);

        $log->refresh();
        $this->assertNull($log->sermon_id);
        $this->assertFalse($log->isFailed());
        $this->assertSame($held->id, $log->processing_metadata?->toArray()['sermon_adopted']['sermon_id'] ?? null);
        Queue::assertNotPushed(StoreSermonVideo::class);
        Bus::assertChained([PrepareSectionPublicationCandidates::class, SendCompletionNotification::class, PromoteHistoricAssets::class, CleanupTemporaryFiles::class]);
    }

    #[Test]
    public function it_reuses_an_existing_sermon_record_when_refreshing_livestream_outputs(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('sermons/audio/refreshed-audio.mp3', 'fake-audio-content');

        config(['media-processing.storage.sermon_disk' => 'public']);

        $sermon = Sermon::factory()->create([
            'audio_file_path' => 'sermons/audio/original-audio.mp3',
            'livestream_processing_id' => null,
        ]);

        $log = MediaProcessingLog::factory()->livestream()->processing()->create([
            'sermon_id' => $sermon->id,
            'audio_file_path' => 'sermons/audio/refreshed-audio.mp3',
            'original_filename' => '2026-01-15-livestream.mp4',
            'video_file_path' => 'temp/video.mp4',
            'sermon_start_time' => 300.0,
            'sermon_end_time' => 2100.0,
        ]);

        $mockCreationService = $this->createMock(SermonCreationService::class);
        $mockCreationService->expects($this->never())->method('createSermon');

        Log::shouldReceive('info')->atLeast()->once();
        Log::shouldReceive('warning')->zeroOrMoreTimes();

        $job = new SubmitToProcessing($log);
        $this->handleJob($job, $mockCreationService);

        $log->refresh();
        $sermon->refresh();

        $this->assertSame($sermon->id, $log->sermon_id);
        $this->assertSame('sermons/audio/refreshed-audio.mp3', $sermon->audio_file_path);
        $this->assertSame($log->processing_id, $sermon->livestream_processing_id);
        $this->assertSame('sermon_submitted', $log->current_step);
        $this->assertSame(1, Sermon::query()->where('livestream_processing_id', $log->processing_id)->count());

        $this->assertStoresTheVideoNext($job);
    }

    /**
     * 32823 (2026-12-27): the run stopped for review before its sermon was cut, but its talks were
     * published. The sermon, cut later, was written over the last talk's record.
     */
    #[Test]
    public function a_sermon_is_not_written_over_a_talk_the_run_published_first(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('sermons/audio/sermon.mp3', 'fake-audio-content');
        config(['media-processing.storage.sermon_disk' => 'public']);

        $log = MediaProcessingLog::factory()->livestream()->processing()->create([
            'sermon_id' => null,
            'audio_file_path' => 'sermons/audio/sermon.mp3',
            'original_filename' => '2024-10-13-livestream.mp4',
            'sermon_start_time' => 1229.33,
            'sermon_end_time' => 2971.41,
        ]);
        $talk = Sermon::factory()->create([
            'content_type' => TalkType::PartnerUpdate,
            'title' => 'Zimbabwe Partnership Trust update',
            'audio_file_path' => 'sermons/audio/talk.mp3',
            'livestream_processing_id' => $log->processing_id,
        ]);
        $sermon = Sermon::factory()->create(['livestream_processing_id' => null]);

        $creation = $this->createMock(SermonCreationService::class);
        $creation->expects($this->once())->method('createSermon')->willReturn($sermon);

        $this->handleJob(new SubmitToProcessing($log), $creation);

        $this->assertSame($sermon->id, $log->fresh()?->sermon_id);
        $this->assertSame('sermons/audio/talk.mp3', $talk->fresh()?->audio_file_path);
    }

    #[Test]
    public function a_sermon_cut_as_audio_stores_no_video_and_records_its_service_audio_source(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('sermons/audio/service-recut.mp3', 'fake-audio-content');
        config(['media-processing.storage.sermon_disk' => 'public']);

        $sermon = Sermon::factory()->create(['audio_file_path' => 'sermons/audio/old.mp3', 'livestream_processing_id' => null]);
        $log = MediaProcessingLog::factory()->audio()->processing()->create([
            'processing_intent' => ProcessingIntent::WholeService,
            'sermon_id' => $sermon->id,
            'audio_file_path' => 'sermons/audio/service-recut.mp3',
            'video_file_path' => null,
            'sermon_start_time' => 300.0,
            'sermon_end_time' => 2100.0,
        ]);

        $mockCreationService = $this->createMock(SermonCreationService::class);
        $mockCreationService->expects($this->never())->method('createSermon');

        $job = new SubmitToProcessing($log);
        $this->handleJob($job, $mockCreationService);

        $sermon->refresh();
        $this->assertSame('sermons/audio/service-recut.mp3', $sermon->audio_file_path);
        $this->assertSame(SermonSourceType::AudioService, $sermon->source_type);
        $this->assertSame([], $job->chained);
        $this->assertSame('transcription', $log->refresh()->current_step);
        $this->assertSame(0, HistoricImportNestedJob::query()->count());
    }

    #[Test]
    public function it_refreshes_existing_sermon_duration_from_observed_concat_media(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('sermons/audio/refreshed-duration.mp3', 'fake-audio-content');

        config(['media-processing.storage.sermon_disk' => 'public']);

        $sermon = Sermon::factory()->fromLivestream()->create([
            'audio_file_path' => 'sermons/audio/original-duration.mp3',
            'duration' => 3600.0,
            'title' => 'Curated sermon title',
            'reference' => '2 John 1:10-11',
            'reference_provenance' => 'curated',
            'partial_recording' => true,
            'series' => 'Curated series',
            'preacher' => 'Curated preacher',
            'livestream_processing_id' => null,
        ]);

        $log = MediaProcessingLog::factory()->livestream()->processing()->create([
            'sermon_id' => $sermon->id,
            'audio_file_path' => 'sermons/audio/refreshed-duration.mp3',
            'original_filename' => '2026-01-15-livestream.mp4',
            'video_file_path' => 'temp/video.mp4',
            'sermon_start_time' => 300.0,
            'sermon_end_time' => 2100.0,
            'processing_metadata' => [
                'sermon_extraction_plan' => [
                    'segments' => [
                        ['start_time' => 300.0, 'end_time' => 1200.0],
                        ['start_time' => 1500.0, 'end_time' => 2100.0],
                    ],
                ],
                'trim' => [
                    'final_duration' => 1500.0,
                    'observed_duration' => 1425.5,
                    'audio_duration' => 1401.25,
                ],
            ],
        ]);

        $mockCreationService = $this->createMock(SermonCreationService::class);
        $mockCreationService->expects($this->never())->method('createSermon');

        Log::shouldReceive('info')->atLeast()->once();
        Log::shouldReceive('warning')->zeroOrMoreTimes();

        $job = new SubmitToProcessing($log);
        $this->handleJob($job, $mockCreationService);

        $sermon->refresh();

        $this->assertEquals(1425.5, $sermon->duration);
        $this->assertEquals(1401.25, $sermon->audio_duration, 'the MP3 keeps its own measured length (review finding 5)');
        $this->assertSame('Curated sermon title', $sermon->title);
        $this->assertSame('2 John 1:10-11', $sermon->reference);
        $this->assertSame('curated', $sermon->reference_provenance?->value);
        $this->assertTrue($sermon->partial_recording);
        $this->assertSame('Curated series', $sermon->series);
        $this->assertSame('Curated preacher', $sermon->preacher);
    }

    #[Test]
    public function failed_method_leaves_the_run_to_the_failure_handler(): void
    {
        $log = MediaProcessingLog::factory()->livestream()->processing()->create();

        Log::shouldReceive('error')->atLeast()->once();

        $job = new SubmitToProcessing($log);
        $job->failed(new \Exception('Permanent creation failure'));

        $log->refresh();
        $this->assertNotSame(ProcessingStatus::Failed, $log->status, 'The failure handler decides that, once no attempt is left.');
    }

    #[Test]
    public function it_skips_all_work_when_processing_is_cancelled(): void
    {
        $log = MediaProcessingLog::factory()->livestream()->cancelled()->create();

        $mockCreationService = $this->createMock(SermonCreationService::class);
        $mockCreationService->expects($this->never())->method('createSermon');

        Log::shouldReceive('info')->once()->withArgs(fn ($msg) => str_contains($msg, 'skipped') && str_contains($msg, 'cancelled'));

        $job = new SubmitToProcessing($log);
        $this->handleJob($job, $mockCreationService);

        Queue::assertNotPushed(StoreSermonVideo::class);
    }

    #[Test]
    public function mark_as_failed_does_not_overwrite_a_cancelled_run(): void
    {
        $log = MediaProcessingLog::factory()->livestream()->cancelled()->create();

        $result = app(MediaProcessingRunTransitionService::class)
            ->markAsFailed($log, 'Sermon creation from livestream failed: something went wrong');

        $this->assertFalse($result);
        $log->refresh();
        $this->assertEquals('cancelled', $log->status->value, 'markAsFailed must not overwrite a cancelled run');
    }

    #[Test]
    public function cancelled_run_is_not_overwritten_to_failed_by_failed_method(): void
    {
        $log = MediaProcessingLog::factory()->livestream()->cancelled()->create();

        Log::shouldReceive('error')->atLeast()->once();

        $job = new SubmitToProcessing($log);
        $job->failed(new \Exception('Queue exhausted retries'));

        $log->refresh();
        $this->assertEquals('cancelled', $log->status->value, 'Cancelled run must not be overwritten to failed by failed()');
    }

    #[Test]
    public function it_reuses_the_existing_run_owned_sermon_when_the_log_is_in_a_mixed_state(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('sermons/audio/mixed-state.mp3', 'fake-audio-content');

        config(['media-processing.storage.sermon_disk' => 'public']);

        $log = MediaProcessingLog::factory()->livestream()->failed()->create([
            'processing_id' => 'mixed-state-processing',
            'sermon_id' => null,
            'audio_file_path' => 'sermons/audio/mixed-state.mp3',
            'video_file_path' => 'temp/video.mp4',
            'sermon_start_time' => 300.0,
            'sermon_end_time' => 2100.0,
            'current_step' => 'sermon_creation',
        ]);

        $sermon = Sermon::factory()->fromLivestream()->create([
            'audio_file_path' => 'sermons/audio/original.mp3',
            'livestream_processing_id' => $log->processing_id,
        ]);

        $mockCreationService = $this->createMock(SermonCreationService::class);
        $mockCreationService->expects($this->never())->method('createSermon');

        Log::shouldReceive('info')->atLeast()->once();
        Log::shouldReceive('warning')->zeroOrMoreTimes();

        $job = new SubmitToProcessing($log);
        $this->handleJob($job, $mockCreationService);

        $log->refresh();
        $sermon->refresh();

        $this->assertSame($sermon->id, $log->sermon_id);
        $this->assertSame('sermons/audio/mixed-state.mp3', $sermon->audio_file_path);
        $this->assertSame($log->processing_id, $sermon->livestream_processing_id);
        $this->assertSame(1, Sermon::query()->where('livestream_processing_id', $log->processing_id)->count());

        $this->assertStoresTheVideoNext($job);
    }

    #[Test]
    public function it_registers_historic_video_storage_as_operation_owned_nested_work(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('sermons/audio/historic-audio.mp3', 'fake-audio-content');

        config(['media-processing.storage.sermon_disk' => 'public']);

        $operation = $this->createHistoricImportOperation();
        $log = MediaProcessingLog::factory()->livestream()->processing()->create([
            'historic_import_operation_id' => $operation->id,
            'audio_file_path' => 'sermons/audio/historic-audio.mp3',
            'video_file_path' => 'temp/historic-video.mp4',
        ]);
        $sermon = Sermon::factory()->create();

        $mockCreationService = $this->createMock(SermonCreationService::class);
        $mockCreationService->expects($this->once())
            ->method('createSermon')
            ->willReturn($sermon);

        Log::shouldReceive('info')->atLeast()->once();
        Log::shouldReceive('warning')->zeroOrMoreTimes();

        $job = new SubmitToProcessing($log);
        $this->handleJob($job, $mockCreationService);

        $nested = HistoricImportNestedJob::query()->sole();
        $this->assertSame($operation->id, $nested->historic_import_operation_id);
        $this->assertSame($log->id, $nested->media_processing_log_id);
        $this->assertSame(StoreSermonVideo::class, $nested->job_type);
        $this->assertSame(StoreSermonVideo::nestedJobKey($log->processing_id), $nested->job_key);
        $this->assertSame('queued', $nested->state);
        $this->assertSame(0, $nested->attempts);
        $this->assertNotNull($nested->dispatched_at);
        $this->assertStoresTheVideoNext($job);
    }

    #[Test]
    public function it_creates_historic_sermons_quarantined_and_bound_to_staging_before_promotion(): void
    {
        Storage::fake('historic_staging');
        Storage::disk('historic_staging')->put('sermons/audio/historic-audio.mp3', 'fake-audio-content');

        config(['media-processing.storage.sermon_disk' => 'historic_staging']);

        $operation = $this->createHistoricImportOperation();
        $log = MediaProcessingLog::factory()->livestream()->processing()->create([
            'historic_import_operation_id' => $operation->id,
            'audio_file_path' => 'sermons/audio/historic-audio.mp3',
            'original_filename' => '2099-01-15-morning.mkv',
            'extracted_date' => '2099-01-15',
            'extracted_service' => 'morning',
            'video_file_path' => 'sermons/video/historic-video.mp4',
            'sermon_start_time' => 120.0,
            'sermon_end_time' => 1800.0,
        ]);

        $this->handleJob(new SubmitToProcessing($log), app(SermonCreationService::class));

        $sermon = Sermon::query()
            ->where('livestream_processing_id', $log->processing_id)
            ->sole();

        $this->assertSame(SermonPublicationState::Quarantined, $sermon->publication_state);
        $this->assertSame('historic_staging', $sermon->asset_disk);
        $this->assertSame($operation->id, $sermon->historic_import_operation_id);
    }

    /** #1504: a chain queued by this release already stores the video next, so nothing is added. */
    #[Test]
    public function it_adds_no_second_storage_step_to_a_chain_that_has_one(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('sermons/audio/chained.mp3', 'fake-audio-content');
        config(['media-processing.storage.sermon_disk' => 'public']);
        $log = MediaProcessingLog::factory()->livestream()->processing()->create([
            'sermon_id' => Sermon::factory()->create()->id,
            'audio_file_path' => 'sermons/audio/chained.mp3',
        ]);
        $job = (new SubmitToProcessing($log))->chain([new StoreSermonVideo($log), new IdentifySpeaker($log)]);

        $this->handleJob($job, $this->createStub(SermonCreationService::class));

        $this->assertCount(2, $job->chained);
        Queue::assertNotPushed(StoreSermonVideo::class);
    }

    private function assertStoresTheVideoNext(SubmitToProcessing $job): void
    {
        $this->assertInstanceOf(StoreSermonVideo::class, unserialize($job->chained[0] ?? serialize(null)));
        Queue::assertNotPushed(StoreSermonVideo::class);
    }
}
