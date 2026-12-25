<?php

declare(strict_types=1);

namespace Tests\Integration\Services;

use App\Data\ProcessingResult;
use App\Enums\MediaType;
use App\Enums\ProcessingIntent;
use App\Jobs\CleanupTemporaryFiles;
use App\Models\MediaProcessingLog;
use App\Services\Media\Video\VideoSegmentationService;
use App\Services\Media\Video\VideoStorageService;
use App\Services\Processing\ProcessingInitiator;
use App\Services\Processing\ProcessingPipelineBuilder;
use App\Services\Processing\ProcessingRunFailureHandler;
use App\Services\Processing\ProcessingRunOrchestrator;
use App\Services\Sermon\LivestreamSegmentationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Mail;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\CreatesHistoricImportOperations;
use Tests\TestCase;

class LivestreamSegmentationServiceTest extends TestCase
{
    use CreatesHistoricImportOperations;
    use RefreshDatabase;

    private LivestreamSegmentationService $service;

    private VideoStorageService|Mockery\MockInterface $storageService;

    private VideoSegmentationService|Mockery\MockInterface $segmentationService;

    private ProcessingPipelineBuilder|Mockery\MockInterface $pipelineBuilder;

    private ProcessingInitiator|Mockery\MockInterface $processingInitiator;

    protected function setUp(): void
    {
        parent::setUp();

        Bus::fake();
        Mail::fake();

        Config::set('media-processing.queue.name', 'default');
        Config::set('media-processing.email.admin_email', 'admin@test.com');

        $this->storageService = Mockery::mock(VideoStorageService::class);
        $this->segmentationService = Mockery::mock(VideoSegmentationService::class);
        $this->pipelineBuilder = Mockery::mock(ProcessingPipelineBuilder::class);
        // ProcessingPhaseRegistry resolves its livestream retry offsets from
        // the builder, which this suite replaces in the container — answer
        // with the real chain's classes so retry plans stay realistic.
        $this->pipelineBuilder->shouldReceive('livestreamChainJobClasses')
            ->andReturn((new ProcessingPipelineBuilder)->livestreamChainJobClasses())
            ->byDefault();
        $this->processingInitiator = Mockery::mock(ProcessingInitiator::class);
        $this->app->instance(VideoStorageService::class, $this->storageService);
        $this->app->instance(ProcessingPipelineBuilder::class, $this->pipelineBuilder);
        $this->app->forgetInstance(ProcessingRunFailureHandler::class);
        $this->app->forgetInstance(ProcessingRunOrchestrator::class);

        $this->service = new LivestreamSegmentationService(
            $this->storageService,
            $this->segmentationService,
            $this->processingInitiator,
            app(ProcessingRunOrchestrator::class),
        );
    }

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    private function mockUploadResult(string $filename = 'video.mp4'): array
    {
        return [
            'temp_path' => 'livestream/temp/test.mp4',
            'full_path' => '/tmp/test.mp4',
            'original_filename' => $filename,
            'file_size' => 50000000,
            'mime_type' => 'video/mp4',
        ];
    }

    private function mockVideoMetadata(): array
    {
        return [
            'duration' => 3600.0,
            'format_name' => 'mp4',
            'size' => 50000000,
            'bit_rate' => 5000000,
        ];
    }

    private function setupLivestreamMocks(string $filename = 'video.mp4'): void
    {
        $this->storageService->shouldReceive('validateStorageSpace')->andReturn(true);

        $this->storageService->shouldReceive('storeUploadedVideo')
            ->andReturn($this->mockUploadResult($filename));
        $this->segmentationService->shouldReceive('validateVideoFile')->andReturn(true);
        $this->segmentationService->shouldReceive('getVideoMetadata')
            ->andReturn($this->mockVideoMetadata());

        // ProcessingInitiator handles metadata extraction and log creation
        $this->processingInitiator->shouldReceive('initiateProcessing')
            ->andReturnUsing(function () {
                return MediaProcessingLog::factory()->livestream()->pending()->create();
            });

        $dummyLog = MediaProcessingLog::factory()->livestream()->pending()->make();
        $this->pipelineBuilder->shouldReceive('buildLivestreamParallelJobs')
            ->andReturn([new CleanupTemporaryFiles($dummyLog)]);
        $this->pipelineBuilder->shouldReceive('buildLivestreamChainJobs')
            ->andReturn([new CleanupTemporaryFiles($dummyLog)]);
    }

    // ---- Instantiation ----

    #[Test]
    public function it_can_be_instantiated(): void
    {
        $this->assertInstanceOf(LivestreamSegmentationService::class, $this->service);
    }

    // ---- startProcessing (livestream path) ----

    #[Test]
    public function it_starts_livestream_processing_successfully(): void
    {
        $file = UploadedFile::fake()->create('2024-01-14_morning.mp4', 50000, 'video/mp4');
        $this->setupLivestreamMocks('2024-01-14_morning.mp4');

        $result = $this->service->startProcessing($file);

        $this->assertInstanceOf(ProcessingResult::class, $result);
        $this->assertTrue($result->success);
        $this->assertDatabaseHas('media_processing_logs', [
            'processing_type' => 'livestream',
            'status' => 'pending',
        ]);
    }

    #[Test]
    public function historic_operation_metadata_binds_the_processing_log_before_dispatch(): void
    {
        $operation = $this->createHistoricImportOperation();
        $file = UploadedFile::fake()->create('2024-01-14_morning.mp4', 50000, 'video/mp4');
        $this->setupLivestreamMocks('2024-01-14_morning.mp4');

        $result = $this->service->startProcessing($file, processingMetadata: [
            'historic_import' => [
                'operation_id' => $operation->operation_id,
                'job_key' => 'historic-video-job',
            ],
        ]);

        $processingLog = MediaProcessingLog::query()
            ->where('processing_id', $result->processingId)
            ->sole();

        $this->assertSame($operation->id, $processingLog->historic_import_operation_id);
    }

    #[Test]
    public function it_throws_when_insufficient_storage_space(): void
    {
        $file = UploadedFile::fake()->create('video.mp4', 50000, 'video/mp4');

        $this->storageService->shouldReceive('validateStorageSpace')->andReturn(false);

        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('Insufficient storage space');

        $this->service->startProcessing($file);
    }

    #[Test]
    public function it_throws_when_video_file_is_invalid(): void
    {
        $file = UploadedFile::fake()->create('video.mp4', 50000, 'video/mp4');

        $this->storageService->shouldReceive('validateStorageSpace')->andReturn(true);
        $this->storageService->shouldReceive('storeUploadedVideo')
            ->andReturn($this->mockUploadResult());
        $this->segmentationService->shouldReceive('validateVideoFile')->andReturn(false);

        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('Invalid video file format');

        $this->service->startProcessing($file);
    }

    #[Test]
    public function it_delegates_metadata_extraction_to_processing_initiator(): void
    {
        $file = UploadedFile::fake()->create('2024-01-14_morning.mp4', 50000, 'video/mp4');

        // Set up storage/segmentation mocks
        $this->storageService->shouldReceive('validateStorageSpace')->andReturn(true);
        $this->storageService->shouldReceive('storeUploadedVideo')
            ->andReturn($this->mockUploadResult('2024-01-14_morning.mp4'));
        $this->segmentationService->shouldReceive('validateVideoFile')->andReturn(true);
        $this->segmentationService->shouldReceive('getVideoMetadata')
            ->andReturn($this->mockVideoMetadata());

        // Expect ProcessingInitiator to be called with livestream type and additional data
        $this->processingInitiator->shouldReceive('initiateProcessing')
            ->once()
            ->withArgs(function (...$args): bool {
                [$file, $type, $clientFileDate, $data] = $args;

                return $file instanceof UploadedFile
                    && $type === MediaType::Livestream
                    && $clientFileDate === null
                    && is_array($data)
                    && isset($data['source_file_path'])
                    && isset($data['file_size'])
                    && isset($data['duration'])
                    && isset($data['processing_metadata']);
            })
            ->andReturnUsing(function () {
                return MediaProcessingLog::factory()->livestream()->pending()->create();
            });

        $dummyLog = MediaProcessingLog::factory()->livestream()->pending()->make();
        $this->pipelineBuilder->shouldReceive('buildLivestreamParallelJobs')
            ->andReturn([new CleanupTemporaryFiles($dummyLog)]);
        $this->pipelineBuilder->shouldReceive('buildLivestreamChainJobs')
            ->andReturn([new CleanupTemporaryFiles($dummyLog)]);

        $result = $this->service->startProcessing($file);

        $this->assertTrue($result->success);
    }

    // ---- retry and cancel, through the orchestrator ----

    #[Test]
    public function it_retries_a_failed_service_recorded_as_sound(): void
    {
        MediaProcessingLog::factory()->audio()->failed()->create([
            'processing_id' => 'retry-audio-service',
            'processing_intent' => ProcessingIntent::WholeService,
            'current_step' => 'transcribing_audio_failed',
        ]);

        $this->pipelineBuilder->shouldReceive('serviceAudioChainJobClasses')
            ->andReturn((new ProcessingPipelineBuilder)->serviceAudioChainJobClasses());
        $dummyLog = MediaProcessingLog::factory()->audio()->pending()->make();
        $this->pipelineBuilder->shouldReceive('buildLivestreamParallelJobs')->andReturn([new CleanupTemporaryFiles($dummyLog)]);
        // The whole chain: a retry resumes partway along it, so a shorter one leaves nothing to dispatch.
        $this->pipelineBuilder->shouldReceive('buildLivestreamChainJobs')
            ->andReturnUsing(fn (MediaProcessingLog $log, bool $resuming = false): array => (new ProcessingPipelineBuilder)->buildLivestreamChainJobs($log, $resuming));

        $log = MediaProcessingLog::query()->where('processing_id', 'retry-audio-service')->sole();

        app(ProcessingRunOrchestrator::class)->retry($log);

        $this->assertSame('pending', $log->fresh()->status->value);
    }

    #[Test]
    public function it_cleans_up_temp_files_from_metadata_on_cancel(): void
    {
        MediaProcessingLog::factory()->livestream()->processing()->create([
            'processing_id' => 'cancel-cleanup-123',
            'source_file_path' => 'livestream/temp/video.mp4',
            'processing_metadata' => [
                'extracted_segment_path' => 'temp/segment.mp4',
                'extracted_audio_path' => 'temp/audio.mp3',
                'temp_video_path' => 'temp/video.mp4',
            ],
        ]);

        $this->storageService->shouldReceive('cleanupTemporaryFiles')
            ->once()
            ->with(Mockery::on(function (array $files) {
                return count($files) === 4; // source + 3 metadata paths
            }));

        $log = MediaProcessingLog::query()->where('processing_id', 'cancel-cleanup-123')->sole();

        $this->assertTrue(app(ProcessingRunOrchestrator::class)->cancel($log));
    }
}
