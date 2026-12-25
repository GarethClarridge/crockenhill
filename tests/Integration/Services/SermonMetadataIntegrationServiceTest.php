<?php

declare(strict_types=1);

namespace Tests\Integration\Services;

use App\Enums\SermonSourceType;
use App\Models\MediaProcessingLog;
use App\Models\Sermon;
use App\Services\Processing\SermonMetadataIntegrationService;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class SermonMetadataIntegrationServiceTest extends TestCase
{
    use RefreshDatabase;

    private SermonMetadataIntegrationService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = app(SermonMetadataIntegrationService::class);
    }

    // --- linkVideoToSermon() ---

    #[Test]
    public function it_links_video_to_sermon_record(): void
    {
        $sermon = Sermon::factory()->create();
        $log = MediaProcessingLog::factory()->livestream()->processing()->create([
            'sermon_start_time' => 120.5,
            'sermon_end_time' => 3600.0,
        ]);

        $this->service->linkVideoToSermon($log->processing_id, $sermon->id, 'sermons/1/video.mp4');

        $sermon->refresh();
        $this->assertEquals($log->processing_id, $sermon->livestream_processing_id);
        $this->assertEquals('sermons/1/video.mp4', $sermon->video_file_path);
        $this->assertEquals(SermonSourceType::Livestream, $sermon->source_type);
    }

    #[Test]
    public function it_updates_processing_log_with_sermon_link(): void
    {
        $sermon = Sermon::factory()->create();
        $log = MediaProcessingLog::factory()->livestream()->processing()->create();

        $this->service->linkVideoToSermon($log->processing_id, $sermon->id, 'sermons/1/video.mp4');

        $log->refresh();
        $this->assertEquals($sermon->id, $log->sermon_id);
        $this->assertEquals('sermons/1/video.mp4', $log->video_file_path);
    }

    #[Test]
    public function it_persists_the_sermon_video_to_permanent_storage(): void
    {
        Storage::fake('local');
        Storage::fake('public');

        config([
            'media-processing.storage.temp_disk' => 'local',
            'media-processing.storage.sermon_disk' => 'public',
        ]);

        $sermon = Sermon::factory()->create();
        $log = MediaProcessingLog::factory()->livestream()->processing()->create([
            'video_file_path' => 'temp/sermon-video.mp4',
        ]);

        Storage::disk('local')->put('temp/sermon-video.mp4', str_repeat('video-bytes', 128));

        $service = $this->partialMock(SermonMetadataIntegrationService::class, function ($mock): void {
            $mock->shouldReceive('validateVideoFile')->once()->andReturnTrue();
        });

        $finalPath = $service->storeVideoForSermon($log->processing_id, $sermon->id);

        $this->assertSame("sermons/{$sermon->id}/video.mp4", $finalPath);
        Storage::disk('public')->assertExists($finalPath);
    }

    #[Test]
    public function it_rejects_a_new_sermon_destination_with_a_size_mismatch(): void
    {
        Storage::fake('local');

        config([
            'media-processing.storage.temp_disk' => 'local',
            'media-processing.storage.sermon_disk' => 'public',
        ]);

        $sermon = Sermon::factory()->create();
        $log = MediaProcessingLog::factory()->livestream()->processing()->create([
            'video_file_path' => 'temp/sermon-video.mp4',
        ]);
        $sourceDisk = Storage::disk('local');
        $sourceDisk->put('temp/sermon-video.mp4', str_repeat('video-bytes', 128));
        $sourceSize = $sourceDisk->size('temp/sermon-video.mp4');
        $finalPath = "sermons/{$sermon->id}/video.mp4";

        $destinationDisk = Mockery::mock(Filesystem::class);
        $destinationDisk->shouldReceive('exists')->once()->with($finalPath)->andReturnFalse();
        $destinationDisk->shouldReceive('makeDirectory')->once()->with("sermons/{$sermon->id}")->andReturnTrue();
        $destinationDisk->shouldReceive('put')->once()
            ->with($finalPath, Mockery::on(static fn (mixed $stream): bool => is_resource($stream)))
            ->andReturnTrue();
        $destinationDisk->shouldReceive('size')->once()->with($finalPath)->andReturn($sourceSize - 1);

        Storage::shouldReceive('disk')->with('local')->twice()->andReturn($sourceDisk);
        Storage::shouldReceive('disk')->with('public')->once()->andReturn($destinationDisk);

        $service = $this->partialMock(SermonMetadataIntegrationService::class, function ($mock): void {
            $mock->shouldReceive('validateVideoFile')->once()->andReturnTrue();
        });

        Log::shouldReceive('info')->atLeast()->once();
        Log::shouldReceive('debug')->zeroOrMoreTimes();

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('size mismatch');

        $service->storeVideoForSermon($log->processing_id, $sermon->id);
    }

    /**
     * The guard exists so an accidental rewrite cannot clobber published audio.
     * Re-cutting a sermon is not accidental, but it must still be the only way past
     * the guard.
     */
    #[Test]
    public function it_refuses_to_replace_a_published_video_for_an_ordinary_run(): void
    {
        [$service, $log, $sermon] = $this->runReplacingAPublishedVideo(reExtraction: false);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Refusing to overwrite existing sermon video');

        $service->storeVideoForSermon($log->processing_id, $sermon->id);
    }

    #[Test]
    public function it_replaces_a_published_video_for_a_re_extraction_and_clears_the_flag(): void
    {
        [$service, $log, $sermon] = $this->runReplacingAPublishedVideo(reExtraction: true);

        $finalPath = $service->storeVideoForSermon($log->processing_id, $sermon->id);

        $this->assertSame("sermons/{$sermon->id}/video.mp4", $finalPath);
        $this->assertSame('the-new-cut', Storage::disk('public')->get($finalPath));
        $this->assertFalse($log->fresh()?->isReExtraction());
    }

    /**
     * A historic re-cut passes two overwrite guards, and this one is only the
     * first. Spending the request outright stranded the correct new video in
     * staging while promotion refused to replace the published asset, failing
     * the run permanently — so the request must narrow into promotion's
     * authority here rather than disappear.
     */
    #[Test]
    public function it_hands_a_re_extraction_replacement_authority_forward_to_promotion(): void
    {
        [$service, $log, $sermon] = $this->runReplacingAPublishedVideo(reExtraction: true);

        $service->storeVideoForSermon($log->processing_id, $sermon->id);

        $this->assertTrue($log->fresh()?->permitsPromotionVideoReplacement());
    }

    #[Test]
    public function a_corpus_recut_keeps_the_previous_video_and_carries_its_generation_into_promotion(): void
    {
        [$service, $log, $sermon] = $this->runReplacingAPublishedVideo(reExtraction: false);
        $log->markAsReExtraction(corpusRerun: true);
        $generation = $log->fresh()?->corpusRerunOutputGeneration();

        $finalPath = $service->storeVideoForSermon($log->processing_id, $sermon->id);

        $this->assertNotNull($generation);
        $this->assertSame("sermons/{$sermon->id}/{$generation}/video.mp4", $finalPath);
        $this->assertSame('the-new-cut', Storage::disk('public')->get($finalPath));
        $this->assertNotSame('the-new-cut', Storage::disk('public')->get("sermons/{$sermon->id}/video.mp4"));
        $this->assertSame($generation, $log->fresh()?->corpusRerunOutputGeneration());
    }

    #[Test]
    public function it_grants_no_promotion_replacement_authority_to_an_ordinary_run(): void
    {
        [$service, $log, $sermon] = $this->runReplacingAPublishedVideo(reExtraction: false);

        Storage::disk('public')->delete("sermons/{$sermon->id}/video.mp4");

        $service->storeVideoForSermon($log->processing_id, $sermon->id);

        $this->assertFalse($log->fresh()?->permitsPromotionVideoReplacement());
    }

    /**
     * @return array{0: SermonMetadataIntegrationService, 1: MediaProcessingLog, 2: Sermon}
     */
    private function runReplacingAPublishedVideo(bool $reExtraction): array
    {
        Storage::fake('local');
        Storage::fake('public');

        config([
            'media-processing.storage.temp_disk' => 'local',
            'media-processing.storage.sermon_disk' => 'public',
        ]);

        $sermon = Sermon::factory()->create();
        $log = MediaProcessingLog::factory()->livestream()->processing()->create([
            'video_file_path' => 'temp/sermon-video.mp4',
        ]);

        Storage::disk('local')->put('temp/sermon-video.mp4', 'the-new-cut');
        Storage::disk('public')->put("sermons/{$sermon->id}/video.mp4", 'the-already-published-cut');

        if ($reExtraction) {
            $log->markAsReExtraction();
        }

        $service = $this->partialMock(SermonMetadataIntegrationService::class, function ($mock): void {
            $mock->shouldReceive('validateVideoFile')->andReturnTrue();
        });

        return [$service, $log, $sermon];
    }

    #[Test]
    public function it_stores_historic_import_videos_in_the_ordinary_sermon_layout(): void
    {
        Storage::fake('local');
        Storage::fake('public');

        config([
            'media-processing.storage.temp_disk' => 'local',
            'media-processing.storage.sermon_disk' => 'public',
        ]);

        $sermon = Sermon::factory()->create();
        $log = MediaProcessingLog::factory()->livestream()->processing()->create([
            'video_file_path' => 'temp/sermon-video.mp4',
            'processing_metadata' => [
                'historic_import' => ['label' => 'archive recording'],
            ],
        ]);

        Storage::disk('local')->put('temp/sermon-video.mp4', str_repeat('historic-video', 128));

        $service = $this->partialMock(SermonMetadataIntegrationService::class, function ($mock): void {
            $mock->shouldReceive('validateVideoFile')->once()->andReturnTrue();
        });

        $finalPath = $service->storeVideoForSermon($log->processing_id, $sermon->id);

        $this->assertSame("sermons/{$sermon->id}/video.mp4", $finalPath);
        $this->assertStringNotContainsString('historic-imports', $finalPath);
        Storage::disk('public')->assertExists($finalPath);
    }

    #[Test]
    public function it_refuses_to_replace_an_existing_sermon_video_with_different_content(): void
    {
        Storage::fake('local');
        Storage::fake('public');

        config([
            'media-processing.storage.temp_disk' => 'local',
            'media-processing.storage.sermon_disk' => 'public',
        ]);

        $sermon = Sermon::factory()->create();
        $log = MediaProcessingLog::factory()->livestream()->processing()->create([
            'video_file_path' => 'temp/sermon-video.mp4',
        ]);

        Storage::disk('local')->put('temp/sermon-video.mp4', str_repeat('new-video', 128));
        Storage::disk('public')->put("sermons/{$sermon->id}/video.mp4", str_repeat('different-video', 128));

        $service = $this->partialMock(SermonMetadataIntegrationService::class, function ($mock): void {
            $mock->shouldReceive('validateVideoFile')->once()->andReturnTrue();
        });

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('different content');

        $service->storeVideoForSermon($log->processing_id, $sermon->id);
    }

    #[Test]
    public function it_accepts_a_byte_identical_re_upload_without_rewriting_it(): void
    {
        Storage::fake('local');
        Storage::fake('public');

        config([
            'media-processing.storage.temp_disk' => 'local',
            'media-processing.storage.sermon_disk' => 'public',
        ]);

        $sermon = Sermon::factory()->create();
        $log = MediaProcessingLog::factory()->livestream()->processing()->create([
            'video_file_path' => 'temp/sermon-video.mp4',
        ]);

        $contents = str_repeat('identical-video', 512);
        Storage::disk('local')->put('temp/sermon-video.mp4', $contents);
        Storage::disk('public')->put("sermons/{$sermon->id}/video.mp4", $contents);

        $service = $this->partialMock(SermonMetadataIntegrationService::class, function ($mock): void {
            $mock->shouldReceive('validateVideoFile')->once()->andReturnTrue();
        });

        $finalPath = $service->storeVideoForSermon($log->processing_id, $sermon->id);

        $this->assertSame("sermons/{$sermon->id}/video.mp4", $finalPath);
        $this->assertSame($contents, Storage::disk('public')->get($finalPath));
    }

    #[Test]
    public function it_throws_exception_for_nonexistent_processing_id(): void
    {
        $sermon = Sermon::factory()->create();

        $this->expectException(ModelNotFoundException::class);

        $this->service->linkVideoToSermon('nonexistent-id', $sermon->id, 'sermons/1/video.mp4');
    }

    #[Test]
    public function it_throws_exception_for_nonexistent_sermon_id(): void
    {
        $log = MediaProcessingLog::factory()->livestream()->processing()->create();

        $this->expectException(ModelNotFoundException::class);

        $this->service->linkVideoToSermon($log->processing_id, 99999, 'sermons/1/video.mp4');
    }

    // --- validateVideoFile() (local files) ---

    #[Test]
    public function it_returns_false_for_nonexistent_local_video(): void
    {
        $result = $this->service->validateVideoFile('/nonexistent/path/video.mp4');

        $this->assertFalse($result);
    }

    #[Test]
    public function it_returns_false_for_zero_size_local_file(): void
    {
        $tempFile = tempnam(sys_get_temp_dir(), 'test_video_');

        $result = $this->service->validateVideoFile($tempFile);

        @unlink($tempFile);
        $this->assertFalse($result);
    }
}
