<?php

declare(strict_types=1);

namespace Tests\Integration\Jobs;

use App\Enums\ProcessingStatus;
use App\Enums\SermonPublicationState;
use App\Jobs\StoreSermonVideo;
use App\Jobs\SubmitToProcessing;
use App\Mail\LivestreamProcessingFailed;
use App\Models\HistoricImportNestedJob;
use App\Models\MediaProcessingLog;
use App\Models\Sermon;
use App\Services\Processing\ProcessingPipelineBuilder;
use App\Services\Processing\ProcessingRunFailureHandler;
use App\Services\Processing\SermonMetadataIntegrationService;
use App\Services\Sermon\WeeklyPublicationGate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\CreatesHistoricImportOperations;
use Tests\TestCase;

class StoreSermonVideoTest extends TestCase
{
    use CreatesHistoricImportOperations;
    use RefreshDatabase;

    #[Test]
    public function it_has_correct_retry_configuration(): void
    {
        $log = MediaProcessingLog::factory()->livestream()->pending()->make();
        $job = new StoreSermonVideo($log);

        $this->assertEquals(3, $job->tries);
        $this->assertEquals(1800, $job->timeout);
        $this->assertSame([60, 300], $job->backoff());
    }

    #[Test]
    public function it_calls_store_and_link_video_for_a_valid_log(): void
    {
        $log = MediaProcessingLog::factory()->livestream()->processing()->create([
            'video_file_path' => 'temp/sermon.mp4',
        ]);
        $sermon = Sermon::factory()->create();
        $log->update(['sermon_id' => $sermon->id]);

        $mockMetadataService = $this->createMock(SermonMetadataIntegrationService::class);
        $mockMetadataService->expects($this->once())
            ->method('storeVideoForSermon')
            ->with($log->processing_id, $sermon->id)
            ->willReturn("sermons/{$sermon->id}/video.mp4");
        $mockMetadataService->expects($this->once())
            ->method('linkVideoToSermon')
            ->with($log->processing_id, $sermon->id, "sermons/{$sermon->id}/video.mp4");

        Log::shouldReceive('info')->atLeast()->once();

        $job = new StoreSermonVideo($log);
        $this->handleJob($job, $mockMetadataService);
    }

    #[Test]
    public function historic_storage_is_operation_owned_and_marked_complete_after_linking(): void
    {
        $operation = $this->createHistoricImportOperation();
        $log = MediaProcessingLog::factory()->livestream()->processing()->create([
            'historic_import_operation_id' => $operation->id,
            'video_file_path' => 'temp/sermon.mp4',
        ]);
        $sermon = Sermon::factory()->create();
        $log->update(['sermon_id' => $sermon->id]);
        $nested = HistoricImportNestedJob::query()->create([
            'historic_import_operation_id' => $operation->id,
            'media_processing_log_id' => $log->id,
            'job_key' => StoreSermonVideo::nestedJobKey($log->processing_id),
            'job_type' => StoreSermonVideo::class,
            'state' => 'queued',
            'attempts' => 0,
            'dispatched_at' => now(),
        ]);

        $mockMetadataService = $this->createMock(SermonMetadataIntegrationService::class);
        $mockMetadataService->expects($this->once())
            ->method('storeVideoForSermon')
            ->with($log->processing_id, $sermon->id)
            ->willReturn("sermons/{$sermon->id}/video.mp4");
        $mockMetadataService->expects($this->once())
            ->method('linkVideoToSermon')
            ->with($log->processing_id, $sermon->id, "sermons/{$sermon->id}/video.mp4");

        Log::shouldReceive('info')->atLeast()->once();

        $this->handleJob(new StoreSermonVideo($log), $mockMetadataService);

        $nested->refresh();
        $this->assertSame($operation->id, $nested->historic_import_operation_id);
        $this->assertSame($log->id, $nested->media_processing_log_id);
        $this->assertSame('completed', $nested->state);
        $this->assertSame(1, $nested->attempts);
        $this->assertNotNull($nested->settled_at);
    }

    #[Test]
    public function storing_a_video_records_the_spans_it_was_cut_from(): void
    {
        $segments = [
            ['start_time' => 300.0, 'end_time' => 1200.0],
            ['start_time' => 1260.0, 'end_time' => 2100.0],
        ];

        $log = MediaProcessingLog::factory()->livestream()->processing()->create([
            'video_file_path' => 'temp/sermon.mp4',
            'processing_metadata' => [
                'trim' => ['observed_duration' => 1740.0, 'segments' => $segments],
            ],
        ]);
        $sermon = Sermon::factory()->create();
        $log->update(['sermon_id' => $sermon->id]);

        $mockMetadataService = $this->createStub(SermonMetadataIntegrationService::class);
        $mockMetadataService->method('storeVideoForSermon')->willReturn("sermons/{$sermon->id}/video.mp4");

        $this->handleJob(new StoreSermonVideo($log), $mockMetadataService);

        $storedVideo = data_get($log->fresh()->processing_metadata?->toArray(), 'stored_video');

        $this->assertEquals(1740.0, $storedVideo['observed_duration']);
        $this->assertEquals($segments, $storedVideo['segments']);
    }

    #[Test]
    public function retryable_storage_is_recorded_before_the_exception_is_rethrown(): void
    {
        $operation = $this->createHistoricImportOperation();
        $log = MediaProcessingLog::factory()->livestream()->processing()->create([
            'historic_import_operation_id' => $operation->id,
            'video_file_path' => 'temp/sermon.mp4',
        ]);
        $sermon = Sermon::factory()->create();
        $log->update(['sermon_id' => $sermon->id]);
        $nested = HistoricImportNestedJob::query()->create([
            'historic_import_operation_id' => $operation->id,
            'media_processing_log_id' => $log->id,
            'job_key' => StoreSermonVideo::nestedJobKey($log->processing_id),
            'job_type' => StoreSermonVideo::class,
            'state' => 'queued',
            'attempts' => 0,
            'dispatched_at' => now(),
        ]);

        $mockMetadataService = $this->createMock(SermonMetadataIntegrationService::class);
        $mockMetadataService->expects($this->once())
            ->method('storeVideoForSermon')
            ->willThrowException(new \RuntimeException('S3 upload timed out'));

        Log::shouldReceive('info')->atLeast()->once();

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('S3 upload timed out');

        try {
            $this->handleJob(new StoreSermonVideo($log), $mockMetadataService);
        } finally {
            $nested->refresh();
            $this->assertSame('retryable', $nested->state);
            $this->assertSame(1, $nested->attempts);
            $this->assertSame(
                hash('sha256', \RuntimeException::class."\0S3 upload timed out"),
                $nested->error_fingerprint,
            );
        }
    }

    #[Test]
    public function it_skips_all_work_when_processing_is_cancelled(): void
    {
        $log = MediaProcessingLog::factory()->livestream()->cancelled()->create();

        $mockMetadataService = $this->createMock(SermonMetadataIntegrationService::class);
        $mockMetadataService->expects($this->never())->method('storeVideoForSermon');
        $mockMetadataService->expects($this->never())->method('linkVideoToSermon');

        Log::shouldReceive('info')->once()->withArgs(fn (string $message) => str_contains($message, 'cancelled'));

        $job = new StoreSermonVideo($log);
        $this->handleJob($job, $mockMetadataService);
    }

    #[Test]
    public function it_returns_early_when_processing_log_no_longer_exists(): void
    {
        $log = MediaProcessingLog::factory()->livestream()->processing()->make(['id' => 99999]);

        $mockMetadataService = $this->createMock(SermonMetadataIntegrationService::class);
        $mockMetadataService->expects($this->never())->method('storeVideoForSermon');

        Log::shouldReceive('warning')->atLeast()->once();

        $job = new StoreSermonVideo($log);
        $this->handleJob($job, $mockMetadataService);
    }

    #[Test]
    public function failed_method_logs_permanent_failure(): void
    {
        $operation = $this->createHistoricImportOperation();
        $log = MediaProcessingLog::factory()->livestream()->processing()->create([
            'historic_import_operation_id' => $operation->id,
        ]);
        $nested = HistoricImportNestedJob::query()->create([
            'historic_import_operation_id' => $operation->id,
            'media_processing_log_id' => $log->id,
            'job_key' => StoreSermonVideo::nestedJobKey($log->processing_id),
            'job_type' => StoreSermonVideo::class,
            'state' => 'retryable',
            'attempts' => 3,
            'dispatched_at' => now(),
        ]);

        Log::shouldReceive('error')->once()->withArgs(fn (string $message) => str_contains($message, 'StoreSermonVideo'));

        $job = new StoreSermonVideo($log);
        $job->failed(new \Exception('S3 upload timed out'));

        $log->refresh();
        $nested->refresh();

        $this->assertNotSame(ProcessingStatus::Failed, $log->status, 'The failure handler decides that, once no attempt is left.');
        $this->assertSame('sermon_submitted', $log->current_step);
        $this->assertSame('failed', $nested->state);
        $this->assertNotNull($nested->settled_at);
    }

    #[Test]
    public function failed_method_does_not_overwrite_a_cancelled_run(): void
    {
        $log = MediaProcessingLog::factory()->livestream()->cancelled()->create();

        Log::shouldReceive('error')->once()->withArgs(fn (string $message) => str_contains($message, 'StoreSermonVideo'));

        $job = new StoreSermonVideo($log);
        $job->failed(new \Exception('S3 upload timed out'));

        $log->refresh();

        $this->assertSame('cancelled', $log->status->value);
    }

    #[Test]
    public function storing_the_video_lets_a_later_retry_start_at_the_transcript(): void
    {
        $log = MediaProcessingLog::factory()->livestream()->processing()->create([
            'sermon_id' => Sermon::factory()->create()->id,
            'current_step' => 'sermon_submitted',
        ]);

        $this->handleJob(new StoreSermonVideo($log), $this->createStub(SermonMetadataIntegrationService::class));

        $this->assertSame('transcription', $log->refresh()->current_step);
    }

    /** #1504: the video was stored beside the chain, which carried on and published without it. */
    #[Test]
    public function a_weekly_sermon_whose_video_cannot_be_stored_is_not_published_and_the_operator_is_told_once(): void
    {
        Mail::fake();
        Storage::fake('local');
        Storage::fake('public');
        config(['media-processing.storage.sermon_disk' => 'public', 'media-processing.storage.temp_disk' => 'local']);
        Storage::disk('local')->put('livestream/temp/service.mp4', 'recording');
        Storage::disk('local')->put('temp/sermon.mp4', 'cut');
        Storage::disk('public')->put('sermons/audio/weekly.mp3', 'audio');

        $log = MediaProcessingLog::factory()->livestream()->create([
            'status' => ProcessingStatus::Processing,
            'current_step' => 'sermon_submitted',
            'source_file_path' => 'livestream/temp/service.mp4',
            'video_file_path' => 'temp/sermon.mp4',
            'audio_file_path' => 'sermons/audio/weekly.mp3',
        ]);
        $sermon = Sermon::factory()->create([
            'livestream_processing_id' => $log->processing_id,
            ...app(WeeklyPublicationGate::class)->withholdingAttributes($log),
        ]);
        $log->update(['sermon_id' => $sermon->id]);

        $storage = $this->createStub(SermonMetadataIntegrationService::class);
        $storage->method('storeVideoForSermon')->willThrowException(new \RuntimeException('Spaces refused the upload'));
        $this->instance(SermonMetadataIntegrationService::class, $storage);

        // The rest of the run's chain, as a worker reaches it once the sermon record is made.
        $jobs = app(ProcessingPipelineBuilder::class)->buildLivestreamChainJobs($log);
        $submitted = array_search(SubmitToProcessing::class, array_map(static fn (object $job): string => $job::class, $jobs), true);
        $processingId = $log->processing_id;

        try {
            Bus::chain(array_slice($jobs, (int) $submitted + 1))
                ->catch(static fn (\Throwable $exception) => app(ProcessingRunFailureHandler::class)
                    ->handle($processingId, $exception, ProcessingRunFailureHandler::PROFILE_LIVESTREAM))
                ->dispatch();
        } catch (\RuntimeException) {
            // The sync queue rethrows once the chain's catch callback has run.
        }

        $log->refresh();
        $this->assertSame(ProcessingStatus::Failed, $log->status);
        $this->assertSame('sermon_submitted', $log->current_step);
        $this->assertStringContainsString('Cause:', (string) $log->operatorFailureMessage());
        $this->assertSame(SermonPublicationState::Quarantined, $sermon->refresh()->publication_state);
        Storage::disk('local')->assertExists(['livestream/temp/service.mp4', 'temp/sermon.mp4']);
        Mail::assertQueuedCount(1);
        Mail::assertQueued(LivestreamProcessingFailed::class);
    }
}
