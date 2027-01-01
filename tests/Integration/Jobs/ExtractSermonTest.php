<?php

declare(strict_types=1);

namespace Tests\Integration\Jobs;

use App\Actions\FlagSermonAudioLengthMismatch;
use App\Actions\FlagSermonAudioLoudnessMissed;
use App\Actions\FlagSermonAudioPartUntreated;
use App\Actions\FlagSermonAudioSpeechNearNoise;
use App\Actions\FlagSermonRecutShortening;
use App\Actions\HoldSectionForContentReview;
use App\Enums\AudioProfile;
use App\Enums\ProcessingIntent;
use App\Enums\ProcessingStatus;
use App\Enums\ServiceSectionType;
use App\Enums\TalkType;
use App\Jobs\CleanupTemporaryFiles;
use App\Jobs\ExtractSermon;
use App\Jobs\PrepareSectionPublicationCandidates;
use App\Jobs\PromoteHistoricAssets;
use App\Jobs\SendCompletionNotification;
use App\Jobs\SubmitToProcessing;
use App\Mail\ManualReviewRequired;
use App\Models\ChurchService;
use App\Models\LivestreamSegment;
use App\Models\MediaProcessingLog;
use App\Models\Sermon;
use App\Models\ServiceSection;
use App\Services\ChurchService\Structure\ServiceStructureValidator;
use App\Services\ChurchService\Structure\UntranscribedSpeechBeforeSection;
use App\Services\Media\Audio\PartLoudness;
use App\Services\Media\Audio\ServiceArtifactStorage;
use App\Services\Media\Audio\UntranscribedSpeechRecovery;
use App\Services\Media\ExtractedMediaDurationProbe;
use App\Services\Media\Video\ExtractedMedia;
use App\Services\Media\Video\VideoExtractionService;
use App\Services\Media\Video\VideoStorageService;
use App\Services\Processing\StorageAdapterHelper;
use App\Services\Sermon\SermonExtractionPlanResolver;
use App\Support\ChurchServiceProcessingTimeline;
use App\Support\MediaProcessingVersion;
use FFMpeg\FFProbe;
use FFMpeg\FFProbe\DataMapping\Format;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Concerns\CreatesHistoricImportOperations;
use Tests\TestCase;

class ExtractSermonTest extends TestCase
{
    use CreatesHistoricImportOperations;
    use RefreshDatabase;

    #[Test]
    public function it_has_correct_job_configuration(): void
    {
        $log = MediaProcessingLog::factory()->livestream()->create();

        $job = new ExtractSermon($log);

        $this->assertEquals(3, $job->tries);
        $this->assertEquals(3600, $job->timeout);
    }

    #[Test]
    public function it_skips_when_processing_is_cancelled(): void
    {
        $log = MediaProcessingLog::factory()->livestream()->create(['status' => 'cancelled']);

        $mockExtractor = $this->createMock(VideoExtractionService::class);
        $mockExtractor->expects($this->never())->method('extractMedia');

        $mockStorage = $this->createStub(VideoStorageService::class);

        Log::shouldReceive('info')->once()->withArgs(fn ($msg) => str_contains($msg, 'job skipped: processing cancelled'));

        $job = new ExtractSermon($log);
        $this->runJob($job, $mockExtractor, $mockStorage);
    }

    #[Test]
    public function it_parks_when_no_sermon_section_is_identified(): void
    {
        $log = MediaProcessingLog::factory()->livestream()->pending()->create([
            'sermon_start_time' => null,
            'sermon_end_time' => null,
            'source_file_path' => 'livestreams/test.mp4',
        ]);

        $mockExtractor = $this->createMock(VideoExtractionService::class);
        $mockStorage = $this->createStub(VideoStorageService::class);

        Mail::fake();
        $mockExtractor->expects($this->never())->method('extractMedia');

        $job = new ExtractSermon($log);

        $this->runJob($job, $mockExtractor, $mockStorage);
        $this->assertSame('manual_review_required', $log->fresh()->current_step);
    }

    #[Test]
    public function a_video_runs_mp3_is_made_in_a_second_audio_only_call_where_its_spans_differ(): void
    {
        config(['media-processing.storage.temp_disk' => 'local']);
        $tempDir = storage_path('app/livestreams');
        if (! is_dir($tempDir)) {
            mkdir($tempDir, 0755, true);
        }
        file_put_contents($tempDir.'/test-video.mp4', str_repeat("\x00", 1024));
        $extractedDir = storage_path('app/extracted');
        if (! is_dir($extractedDir)) {
            mkdir($extractedDir, 0755, true);
        }
        $audioFile = $extractedDir.'/sermon-audio.mp3';
        file_put_contents($audioFile, str_repeat("\xFF\xFB", 512));

        $log = MediaProcessingLog::factory()->livestream()->pending()->create([
            'sermon_start_time' => 300.0,
            'sermon_end_time' => 2100.0,
            'source_file_path' => 'livestreams/test-video.mp4',
        ]);
        ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id,
            'section_type' => ServiceSectionType::Sermon,
            'start_time' => 300.0,
            'end_time' => 2100.0,
            'duration' => 1800.0,
            'needs_manual_review' => false,
        ]);
        $video = [['start_time' => 300.0, 'end_time' => 1000.0], ['start_time' => 1000.0, 'end_time' => 2100.0]];
        $mp3 = [['start_time' => 300.0, 'end_time' => 990.0], ['start_time' => 1020.0, 'end_time' => 2100.0]];
        $resolver = $this->createStub(SermonExtractionPlanResolver::class);
        $resolver->method('resolve')->willReturn([
            'mode' => 'concat_spans', 'source' => 'service_sections', 'segments' => $video, 'audio_segments' => $mp3,
            'metadata' => ['requires_review' => false, 'reason' => null, 'strategy' => 'identified_sections'],
        ]);

        $calls = [];
        $extractor = $this->createMock(VideoExtractionService::class);
        $extractor->expects($this->exactly(2))->method('extractMedia')->willReturnCallback(
            function (string $path, array $segments, $profile, $name, $fade = null, array $overrides = [], bool $withPublicAudio = false, $voice = null, bool $withVideo = true) use (&$calls): ExtractedMedia {
                $calls[] = ['segments' => $segments, 'audio' => $withPublicAudio, 'video' => $withVideo];

                return $this->extracted('extracted/sermon-video.mp4');
            },
        );
        $extractor->method('storePublicAudio')->willReturn([
            'audio_path' => 'extracted/sermon-audio.mp3', 'full_path' => $audioFile, 'original_size' => 1, 'final_size' => 1, 'size' => 1048576,
            'compression_applied' => false, 'compression_ratio' => 1.0, 'valid_for_transcription' => true,
        ]);
        Log::shouldReceive('info')->zeroOrMoreTimes();
        Log::shouldReceive('warning')->zeroOrMoreTimes();

        $this->handleJob(
            new ExtractSermon($log),
            $extractor,
            $this->createStub(VideoStorageService::class),
            app(StorageAdapterHelper::class),
            $resolver,
            new ExtractedMediaDurationProbe(app(StorageAdapterHelper::class), $this->probeWithDuration(1790.0)),
        );

        $this->assertSame([$video, $mp3], [$calls[0]['segments'], $calls[1]['segments']]);
        $this->assertSame([false, true], [$calls[0]['audio'], $calls[1]['audio']], 'the video is cut without its MP3');
        $this->assertSame([true, false], [$calls[0]['video'], $calls[1]['video']]);
        $this->assertEquals($mp3, data_get($log->fresh()->processing_metadata?->toArray(), 'trim.audio_segments'));
        $this->assertEquals($mp3, data_get($log->fresh()->processing_metadata?->toArray(), 'sermon_extraction_plan.audio_segments'));

        @unlink($tempDir.'/test-video.mp4');
        @unlink($audioFile);
    }

    /**
     * Review finding 5 (2026-11-23): the late quiet trim moved the start of a video part that met the one before,
     * opening a gap in the picture, and only the MP3's two outer edges followed it, so the pair was refused. The seam
     * now stays whole on video, and every MP3 edge that was the video's follows the video's late edits; the split stays.
     */
    /** Review finding 16: permission to replace the video is decided on the video's spans alone. */
    #[Test]
    public function an_mp3_only_change_does_not_authorise_replacing_the_stored_video(): void
    {
        config(['media-processing.storage.temp_disk' => 'local']);
        $tempDir = storage_path('app/livestreams');
        if (! is_dir($tempDir)) {
            mkdir($tempDir, 0755, true);
        }
        file_put_contents($tempDir.'/test-video.mp4', str_repeat("\x00", 1024));
        $extractedDir = storage_path('app/extracted');
        if (! is_dir($extractedDir)) {
            mkdir($extractedDir, 0755, true);
        }
        $audioFile = $extractedDir.'/sermon-audio.mp3';
        file_put_contents($audioFile, str_repeat("\xFF\xFB", 512));

        $log = MediaProcessingLog::factory()->livestream()->pending()->create([
            'sermon_start_time' => 300.0,
            'sermon_end_time' => 2100.0,
            'source_file_path' => 'livestreams/test-video.mp4',
            'processing_metadata' => ['stored_video' => [
                'segments' => [['start_time' => 300.0, 'end_time' => 1000.0], ['start_time' => 1000.0, 'end_time' => 2100.0]],
                'observed_duration' => 1790.0,
                'media_processing' => MediaProcessingVersion::signature(),
                'audio_overrides' => [],
            ]],
        ]);
        ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id,
            'section_type' => ServiceSectionType::Sermon,
            'start_time' => 300.0,
            'end_time' => 2100.0,
            'duration' => 1800.0,
            'needs_manual_review' => false,
        ]);
        $video = [['start_time' => 300.0, 'end_time' => 1000.0], ['start_time' => 1000.0, 'end_time' => 2100.0]];
        $mp3 = [['start_time' => 300.0, 'end_time' => 990.0], ['start_time' => 1020.0, 'end_time' => 2100.0]];
        $resolver = $this->createStub(SermonExtractionPlanResolver::class);
        $resolver->method('resolve')->willReturn([
            'mode' => 'concat_spans', 'source' => 'service_sections', 'segments' => $video, 'audio_segments' => $mp3,
            'metadata' => ['requires_review' => false, 'reason' => null, 'strategy' => 'identified_sections'],
        ]);

        $calls = [];
        $extractor = $this->createMock(VideoExtractionService::class);
        $extractor->expects($this->exactly(2))->method('extractMedia')->willReturnCallback(
            function (string $path, array $segments, $profile, $name, $fade = null, array $overrides = [], bool $withPublicAudio = false, $voice = null, bool $withVideo = true) use (&$calls): ExtractedMedia {
                $calls[] = ['segments' => $segments, 'audio' => $withPublicAudio, 'video' => $withVideo];

                return $this->extracted('extracted/sermon-video.mp4');
            },
        );
        $extractor->method('storePublicAudio')->willReturn([
            'audio_path' => 'extracted/sermon-audio.mp3', 'full_path' => $audioFile, 'original_size' => 1, 'final_size' => 1, 'size' => 1048576,
            'compression_applied' => false, 'compression_ratio' => 1.0, 'valid_for_transcription' => true,
        ]);
        Log::shouldReceive('info')->zeroOrMoreTimes();
        Log::shouldReceive('warning')->zeroOrMoreTimes();

        $this->handleJob(
            new ExtractSermon($log),
            $extractor,
            $this->createStub(VideoStorageService::class),
            app(StorageAdapterHelper::class),
            $resolver,
            new ExtractedMediaDurationProbe(app(StorageAdapterHelper::class), $this->probeWithDuration(1790.0)),
        );

        $this->assertSame([$video, $mp3], [$calls[0]['segments'], $calls[1]['segments']]);
        // Review finding 16 (2026-11-23): the video's own spans, length and treatment are unchanged, so the MP3's
        // new spans give no permission to replace the stored video.
        $this->assertFalse($log->fresh()->isReExtraction());

        @unlink($tempDir.'/test-video.mp4');
        @unlink($audioFile);
    }

    /**
     * Review finding 5 (2026-11-23): the late quiet trim moved the start of a video part that met the one before,
     * opening a gap in the picture, and only the MP3's two outer edges followed it, so the pair was refused. The seam
     * now stays whole on video, and every MP3 edge that was the video's follows the video's late edits; the split stays.
     */
    #[Test]
    public function a_late_quiet_trim_keeps_a_video_seam_whole_and_the_mp3_follows_the_video(): void
    {
        config(['media-processing.storage.temp_disk' => 'local', 'filesystems.disks.local.driver' => 'local']);
        $tempDir = storage_path('app/livestreams');
        if (! is_dir($tempDir)) {
            mkdir($tempDir, 0755, true);
        }
        file_put_contents($tempDir.'/seam-video.mp4', str_repeat("\x00", 1024));
        $extractedDir = storage_path('app/extracted');
        if (! is_dir($extractedDir)) {
            mkdir($extractedDir, 0755, true);
        }
        $audioFile = $extractedDir.'/seam-audio.mp3';
        file_put_contents($audioFile, str_repeat("\xFF\xFB", 512));
        $lines = [];
        for ($frame = 0; $frame * 0.5 < 2200.0; $frame++) {
            $time = $frame * 0.5;
            $quiet = ($time >= 300.0 && $time < 310.0) || ($time >= 1000.0 && $time < 1020.0);
            $lines[] = "frame:{$frame} pts:{$frame} pts_time:{$time}";
            $lines[] = 'lavfi.astats.Overall.RMS_level='.($quiet ? '-50.0' : '-24.0');
        }
        Storage::disk('local')->put('temp/rms_seam.log', implode("\n", $lines));

        $log = MediaProcessingLog::factory()->livestream()->pending()->create([
            'sermon_start_time' => 300.0, 'sermon_end_time' => 2100.0,
            'source_file_path' => 'livestreams/seam-video.mp4', 'rms_log_path' => 'temp/rms_seam.log',
        ]);
        ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id, 'section_type' => ServiceSectionType::Sermon,
            'start_time' => 300.0, 'end_time' => 2100.0, 'duration' => 1800.0, 'needs_manual_review' => false,
        ]);
        $resolver = $this->createStub(SermonExtractionPlanResolver::class);
        $resolver->method('resolve')->willReturn([
            'mode' => 'concat_spans', 'source' => 'service_sections',
            'segments' => [['start_time' => 300.0, 'end_time' => 1000.0], ['start_time' => 1000.0, 'end_time' => 2100.0]],
            'audio_segments' => [['start_time' => 300.0, 'end_time' => 990.0], ['start_time' => 1020.0, 'end_time' => 2100.0]],
            'metadata' => ['requires_review' => false, 'reason' => null, 'strategy' => 'identified_sections'],
        ]);
        $calls = [];
        $extractor = $this->createMock(VideoExtractionService::class);
        $extractor->expects($this->exactly(2))->method('extractMedia')->willReturnCallback(
            function (string $path, array $segments) use (&$calls): ExtractedMedia {
                $calls[] = $segments;

                return $this->extracted('extracted/sermon-video.mp4');
            },
        );
        $extractor->method('storePublicAudio')->willReturn([
            'audio_path' => 'extracted/seam-audio.mp3', 'full_path' => $audioFile, 'original_size' => 1, 'final_size' => 1, 'size' => 1048576,
            'compression_applied' => false, 'compression_ratio' => 1.0, 'valid_for_transcription' => true,
        ]);
        Log::shouldReceive('info')->zeroOrMoreTimes();
        Log::shouldReceive('warning')->zeroOrMoreTimes();

        $this->handleJob(
            new ExtractSermon($log),
            $extractor,
            $this->createStub(VideoStorageService::class),
            app(StorageAdapterHelper::class),
            $resolver,
            new ExtractedMediaDurationProbe(app(StorageAdapterHelper::class), $this->probeWithDuration(1790.0)),
        );

        [$video, $mp3] = $calls;
        $this->assertEqualsWithDelta(309.0, $video[0]['start_time'], 1.0, 'the opening quiet is still trimmed');
        $this->assertEquals(1000.0, $video[0]['end_time']);
        $this->assertEquals(1000.0, $video[1]['start_time'], 'the seam stays whole on video');
        $this->assertEquals($video[0]['start_time'], $mp3[0]['start_time'], 'the MP3 follows the video\'s trimmed start');
        $this->assertEquals([990.0, 1020.0, 2100.0], [$mp3[0]['end_time'], $mp3[1]['start_time'], $mp3[1]['end_time']]);
        $this->assertSame('kept_touching_seam', $log->fresh()->processing_metadata->toArray()['leading_quiet_spans'][1]['decision']);

        @unlink($tempDir.'/seam-video.mp4');
        @unlink($audioFile);
        Storage::disk('local')->delete('temp/rms_seam.log');
    }

    #[Test]
    public function extraction_keeps_the_speech_checks_banked_while_it_ran(): void
    {
        config(['media-processing.storage.temp_disk' => 'local', 'filesystems.disks.local.driver' => 'local']);
        $tempDir = storage_path('app/livestreams');
        if (! is_dir($tempDir)) {
            mkdir($tempDir, 0755, true);
        }
        file_put_contents($tempDir.'/banked-video.mp4', str_repeat("\x00", 1024));
        $extractedDir = storage_path('app/extracted');
        if (! is_dir($extractedDir)) {
            mkdir($extractedDir, 0755, true);
        }
        $audioFile = $extractedDir.'/banked-audio.mp3';
        file_put_contents($audioFile, str_repeat("\xFF\xFB", 512));

        $log = MediaProcessingLog::factory()->livestream()->pending()->create([
            'sermon_start_time' => 300.0, 'sermon_end_time' => 2100.0, 'source_file_path' => 'livestreams/banked-video.mp4',
        ]);
        ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id, 'section_type' => ServiceSectionType::Sermon,
            'start_time' => 300.0, 'end_time' => 2100.0, 'duration' => 1800.0, 'needs_manual_review' => false,
        ]);
        $resolver = $this->createStub(SermonExtractionPlanResolver::class);
        $resolver->method('resolve')->willReturn([
            'mode' => 'concat_spans', 'source' => 'service_sections',
            'segments' => [['start_time' => 300.0, 'end_time' => 2100.0]],
            'audio_segments' => null,
            'metadata' => ['requires_review' => false, 'reason' => null, 'strategy' => 'identified_sections'],
        ]);
        $extractor = $this->createStub(VideoExtractionService::class);
        // The chooser banks a window's transcript while the cut is made, through a model of its own.
        $extractor->method('extractMedia')->willReturnCallback(function () use ($log): ExtractedMedia {
            app(ServiceArtifactStorage::class)->putJson($log->processing_id, 'speech-check-banked-during-the-cut', ['text' => 'grace and peace']);

            return $this->extracted('extracted/sermon-video.mp4');
        });
        $extractor->method('storePublicAudio')->willReturn([
            'audio_path' => 'extracted/banked-audio.mp3', 'full_path' => $audioFile, 'original_size' => 1, 'final_size' => 1, 'size' => 1048576,
            'compression_applied' => false, 'compression_ratio' => 1.0, 'valid_for_transcription' => true,
        ]);
        Log::shouldReceive('info')->zeroOrMoreTimes();
        Log::shouldReceive('warning')->zeroOrMoreTimes();

        $this->handleJob(
            new ExtractSermon($log),
            $extractor,
            $this->createStub(VideoStorageService::class),
            app(StorageAdapterHelper::class),
            $resolver,
            new ExtractedMediaDurationProbe(app(StorageAdapterHelper::class), $this->probeWithDuration(1800.0)),
        );

        $kinds = array_column(ServiceArtifactStorage::recordedFor($log->fresh()), 'kind');
        $this->assertContains('speech-check-banked-during-the-cut', $kinds);
        $this->assertSame('extraction_complete', $log->fresh()->current_step);

        @unlink($tempDir.'/banked-video.mp4');
        @unlink($audioFile);
    }

    #[Test]
    public function the_extraction_refuses_an_mp3_list_whose_outer_edge_differs_from_the_video(): void
    {
        $log = MediaProcessingLog::factory()->livestream()->pending()->create(['source_file_path' => 'livestreams/test-video.mp4']);
        ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id, 'section_type' => ServiceSectionType::Sermon,
            'start_time' => 300.0, 'end_time' => 2100.0, 'duration' => 1800.0, 'needs_manual_review' => false,
        ]);
        $resolver = $this->createStub(SermonExtractionPlanResolver::class);
        $resolver->method('resolve')->willReturn([
            'mode' => 'concat_spans', 'source' => 'service_sections',
            'segments' => [['start_time' => 300.0, 'end_time' => 1000.0], ['start_time' => 1000.0, 'end_time' => 2100.0]],
            'audio_segments' => [['start_time' => 300.0, 'end_time' => 990.0], ['start_time' => 1020.0, 'end_time' => 2100.0], ['start_time' => 2100.0, 'end_time' => 2200.0]],
            'metadata' => ['requires_review' => false, 'reason' => null, 'strategy' => 'identified_sections'],
        ]);
        $extractor = $this->createMock(VideoExtractionService::class);
        $extractor->expects($this->never())->method('extractMedia');
        Log::shouldReceive('info')->zeroOrMoreTimes();
        Log::shouldReceive('warning')->zeroOrMoreTimes();
        Log::shouldReceive('error')->zeroOrMoreTimes();

        try {
            $this->handleJob(
                new ExtractSermon($log),
                $extractor,
                $this->createStub(VideoStorageService::class),
                app(StorageAdapterHelper::class),
                $resolver,
                new ExtractedMediaDurationProbe(app(StorageAdapterHelper::class), $this->probeWithDuration(1790.0)),
            );
            $this->fail('A pair of lists that breaks the rule must be refused.');
        } catch (\InvalidArgumentException $exception) {
            $this->assertStringContainsString('MP3', $exception->getMessage());
        }
    }

    #[Test]
    public function it_updates_processing_log_with_extraction_data(): void
    {
        config(['media-processing.storage.temp_disk' => 'local']);
        config(['filesystems.disks.local.driver' => 'local']);

        // Create a temporary video file
        $tempDir = storage_path('app/livestreams');
        if (! is_dir($tempDir)) {
            mkdir($tempDir, 0755, true);
        }
        $videoFile = $tempDir.'/test-video.mp4';
        file_put_contents($videoFile, str_repeat("\x00", 1024));

        // Create a temporary extracted audio file for verification
        $extractedDir = storage_path('app/extracted');
        if (! is_dir($extractedDir)) {
            mkdir($extractedDir, 0755, true);
        }
        $extractedAudioFile = $extractedDir.'/sermon-audio.mp3';
        file_put_contents($extractedAudioFile, str_repeat("\xFF\xFB", 512));

        $log = MediaProcessingLog::factory()->livestream()->pending()->create([
            'sermon_start_time' => 300.0,
            'sermon_end_time' => 2100.0,
            'source_file_path' => 'livestreams/test-video.mp4',
        ]);

        ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id,
            'section_type' => ServiceSectionType::Sermon,
            'start_time' => $log->sermon_start_time,
            'end_time' => $log->sermon_end_time,
            'duration' => $log->sermon_end_time - $log->sermon_start_time,
            'needs_manual_review' => false,
        ]);

        $mockExtractor = $this->createMock(VideoExtractionService::class);
        $mockExtractor->expects($this->once())
            ->method('extractMedia')
            ->willReturn($this->extracted('extracted/sermon-video.mp4'));

        $mockExtractor->expects($this->once())
            ->method('storePublicAudio')
            ->willReturn([
                'audio_path' => 'extracted/sermon-audio.mp3',
                'full_path' => $extractedAudioFile,
                'original_size' => 10485760,
                'final_size' => 5242880, 'size' => 5242880,
                'compression_applied' => true,
                'compression_ratio' => 0.5,
                'valid_for_transcription' => true,
            ]);

        $mockStorage = $this->createStub(VideoStorageService::class);

        Log::shouldReceive('info')->atLeast()->once();
        Log::shouldReceive('warning')->zeroOrMoreTimes();

        $job = new ExtractSermon($log);
        $this->runJob(
            $job,
            $mockExtractor,
            $mockStorage,
            $this->probeWithDuration(1792.25, Storage::disk('local')->path('extracted/sermon-video.mp4')),
        );

        $log->refresh();
        $this->assertEquals('extraction_complete', $log->current_step);
        $this->assertEquals('extracted/sermon-video.mp4', $log->video_file_path);
        $this->assertEquals('extracted/sermon-audio.mp3', $log->audio_file_path);
        $this->assertNotNull($log->processing_metadata);
        $this->assertArrayHasKey('public_audio', $log->processing_metadata);
        $this->assertEquals(5.0, $log->processing_metadata['public_audio']['size_mb']);
        $this->assertEqualsWithDelta(
            1800.0,
            (float) data_get($log->processing_metadata?->toArray(), 'trim.final_duration'),
            0.01
        );
        $this->assertEqualsWithDelta(
            1792.25,
            (float) data_get($log->processing_metadata?->toArray(), 'trim.observed_duration'),
            0.01
        );
        $this->assertEqualsWithDelta(1792.25, (float) $log->observedSermonMediaDuration(), 0.01);
        $this->assertEqualsWithDelta(1800.0, (float) $log->extractedSermonMediaDuration(), 0.01);

        // The resolved plan is recorded so the cut's provenance survives log rotation.
        $plan = $log->processing_metadata['sermon_extraction_plan'] ?? null;
        $this->assertIsArray($plan);
        $this->assertSame('service_sections', $plan['source']);
        $this->assertSame('single_span', $plan['mode']);
        $this->assertEqualsWithDelta(300.0, $plan['segments'][0]['start_time'], 0.01);
        $this->assertEqualsWithDelta(2100.0, $plan['segments'][0]['end_time'], 0.01);
        $this->assertDatabaseHas('sermon_processing_steps', [
            'processing_id' => $log->processing_id,
            'step' => ChurchServiceProcessingTimeline::EXTRACT_SERMON,
            'status' => 'completed',
        ]);

        @unlink($videoFile);
        @unlink($extractedAudioFile);
    }

    #[Test]
    public function it_prefers_high_confidence_classified_sermon_section_when_config_enabled(): void
    {
        config(['media-processing.storage.temp_disk' => 'local']);
        config(['filesystems.disks.local.driver' => 'local']);
        config(['media-processing.section_classification.prefer_high_confidence_sermon_section' => true]);

        $tempDir = storage_path('app/livestreams');
        if (! is_dir($tempDir)) {
            mkdir($tempDir, 0755, true);
        }
        $videoFile = $tempDir.'/classified-preferred.mp4';
        file_put_contents($videoFile, str_repeat("\x00", 1024));

        $extractedDir = storage_path('app/extracted');
        if (! is_dir($extractedDir)) {
            mkdir($extractedDir, 0755, true);
        }
        $extractedAudioFile = $extractedDir.'/classified-preferred.mp3';
        file_put_contents($extractedAudioFile, str_repeat("\xFF\xFB", 512));

        $log = MediaProcessingLog::factory()->livestream()->pending()->create([
            // No baseline sermon times; should use section bounds
            'sermon_start_time' => null,
            'sermon_end_time' => null,
            'source_file_path' => 'livestreams/classified-preferred.mp4',
        ]);

        ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id,
            'section_type' => 'sermon',
            'start_time' => 420.0,
            'end_time' => 1980.0,
            'duration' => 1560.0,
            'needs_manual_review' => false,
            'metadata' => [
                'confidence_level' => 'high',
                'classification_mode' => 'openlp_aligned',
            ],
        ]);

        $mockExtractor = $this->createMock(VideoExtractionService::class);
        $mockExtractor->expects($this->once())
            ->method('extractMedia')
            ->with(
                $this->anything(),
                $this->callback(fn (array $segments): bool => $segments === [['start_time' => 420.0, 'end_time' => 1980.0]]),
                AudioProfile::Speech
            )
            ->willReturn($this->extracted('extracted/classified-preferred-video.mp4'));

        // A single span is cut once, as video; the MP3 is that video's whole audio
        // track, never a second independent cut from the source.
        $mockExtractor->expects($this->once())
            ->method('storePublicAudio')
            ->with(
                // The MP3 is split from the same treated sound in the same encode, never cut again.
                'temp/sermon.mp3',
                $this->anything(),
            )
            ->willReturn([
                'audio_path' => 'extracted/classified-preferred.mp3',
                'full_path' => $extractedAudioFile,
                'original_size' => 10485760,
                'final_size' => 5242880, 'size' => 5242880,
                'compression_applied' => true,
                'compression_ratio' => 0.5,
                'valid_for_transcription' => true,
            ]);

        $mockStorage = $this->createStub(VideoStorageService::class);

        Log::shouldReceive('info')->atLeast()->once();
        Log::shouldReceive('warning')->zeroOrMoreTimes();

        $job = new ExtractSermon($log);
        $this->runJob($job, $mockExtractor, $mockStorage);

        $log->refresh();
        $this->assertSame('extraction_complete', $log->current_step);
        $this->assertSame('extracted/classified-preferred-video.mp4', $log->video_file_path);

        @unlink($videoFile);
        @unlink($extractedAudioFile);
    }

    #[Test]
    public function an_unreviewed_section_parks_without_falling_back_to_processing_log_times(): void
    {
        config(['media-processing.storage.temp_disk' => 'local']);
        config(['filesystems.disks.local.driver' => 'local']);
        config(['media-processing.section_classification.prefer_high_confidence_sermon_section' => true]);

        $tempDir = storage_path('app/livestreams');
        if (! is_dir($tempDir)) {
            mkdir($tempDir, 0755, true);
        }
        $videoFile = $tempDir.'/classified-fallback.mp4';
        file_put_contents($videoFile, str_repeat("\x00", 1024));

        $extractedDir = storage_path('app/extracted');
        if (! is_dir($extractedDir)) {
            mkdir($extractedDir, 0755, true);
        }
        $extractedAudioFile = $extractedDir.'/classified-fallback.mp3';
        file_put_contents($extractedAudioFile, str_repeat("\xFF\xFB", 512));

        $log = MediaProcessingLog::factory()->livestream()->pending()->create([
            'sermon_start_time' => 300.0,
            'sermon_end_time' => 2100.0,
            'source_file_path' => 'livestreams/classified-fallback.mp4',
        ]);

        ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id,
            'section_type' => 'sermon',
            'start_time' => 900.0,
            'end_time' => 1800.0,
            'duration' => 900.0,
            'needs_manual_review' => true,
            'metadata' => [
                'confidence_level' => 'low',
                'classification_mode' => 'openlp_aligned',
                'review_reason' => 'expected_type_mismatch',
            ],
        ]);

        $extractor = $this->createMock(VideoExtractionService::class);
        $extractor->expects($this->never())->method('extractMedia');
        $extractor->expects($this->never())->method('extractMedia');
        $extractor->expects($this->never())->method('storePublicAudio');
        Mail::fake();
        $this->runJob(new ExtractSermon($log), $extractor, $this->createStub(VideoStorageService::class));
        $log->refresh();
        $this->assertSame('manual_review_required', $log->current_step);
        $this->assertSame('sermon_composition_review', $log->manualReviewMetadata()['reason_code']);
        $this->assertNull($log->video_file_path);
        @unlink($videoFile);
        @unlink($extractedAudioFile);
    }

    /**
     * A settled composition held by a selected section's own flag says which section and flag,
     * rather than asking the operator to "resolve the identified sermon sections" (slice 2).
     */
    #[Test]
    public function a_park_names_the_selected_section_whose_review_state_stopped_the_cut(): void
    {
        $log = MediaProcessingLog::factory()->livestream()->pending()->create([
            'sermon_start_time' => 300.0,
            'sermon_end_time' => 2100.0,
            'source_file_path' => 'livestreams/flagged-sermon.mp4',
        ]);
        $sermon = ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id,
            'section_type' => 'sermon',
            'start_time' => 900.0,
            'end_time' => 1800.0,
            'duration' => 900.0,
            'needs_manual_review' => true,
            'metadata' => ['review_flags' => [ServiceStructureValidator::FLAG_ENSEMBLE_DISAGREES]],
        ]);

        $extractor = $this->createMock(VideoExtractionService::class);
        $extractor->expects($this->never())->method('extractMedia');
        Mail::fake();
        $this->runJob(new ExtractSermon($log), $extractor, $this->createStub(VideoStorageService::class));

        $review = $log->refresh()->manualReviewMetadata();
        $this->assertSame('sermon_composition_review', $review['reason_code']);
        $this->assertEquals([['check' => 'section_review_state', 'section_id' => $sermon->id, 'flags' => [ServiceStructureValidator::FLAG_ENSEMBLE_DISAGREES]]], $review['blockers']);
        $this->assertStringContainsString("Section {$sermon->id} (sermon) is flagged for review (structure ensemble disagrees)", $review['reason_message']);
        $this->assertSame($review['reason_message'], $log->error_message);
    }

    #[Test]
    public function a_service_with_no_moving_picture_is_cut_as_its_mp3_alone(): void
    {
        config(['media-processing.storage.temp_disk' => 'local']);
        config(['filesystems.disks.local.driver' => 'local']);

        $tempDir = storage_path('app/livestreams');
        if (! is_dir($tempDir)) {
            mkdir($tempDir, 0755, true);
        }
        $sourceFile = $tempDir.'/audio-service.mp3';
        file_put_contents($sourceFile, str_repeat("\xFF\xFB", 512));
        $extractedDir = storage_path('app/extracted');
        if (! is_dir($extractedDir)) {
            mkdir($extractedDir, 0755, true);
        }
        $extractedAudioFile = $extractedDir.'/audio-service.mp3';
        file_put_contents($extractedAudioFile, str_repeat("\xFF\xFB", 512));

        $log = MediaProcessingLog::factory()->audio()->pending()->create([
            'processing_intent' => ProcessingIntent::WholeService,
            'sermon_start_time' => 600.0,
            'sermon_end_time' => 1800.0,
            'source_file_path' => 'livestreams/audio-service.mp3',
        ]);
        ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id, 'section_type' => 'sermon',
            'start_time' => 600.0, 'end_time' => 1800.0, 'duration' => 1200.0, 'needs_manual_review' => false,
            'metadata' => ['confidence_level' => 'high', 'classification_mode' => 'openlp_aligned'],
        ]);

        $mockExtractor = $this->createMock(VideoExtractionService::class);
        $mockExtractor->expects($this->once())
            ->method('extractMedia')
            ->with(
                $this->anything(), $this->anything(), AudioProfile::Speech, $this->anything(),
                $this->anything(), $this->anything(), true, $this->anything(), false, $this->anything(),
            )
            ->willReturn(new ExtractedMedia(null, 'temp/audio-service.mp3', null, [
                'passed' => true, 'expected_samples' => 57_600_000, 'observed_samples' => 57_600_000, 'sample_rate' => 48000, 'tolerance_samples' => 2305,
            ]));
        $mockExtractor->expects($this->once())
            ->method('storePublicAudio')
            ->willReturn(['audio_path' => 'extracted/audio-service.mp3', 'full_path' => $extractedAudioFile, 'size' => 1024]);

        Log::shouldReceive('info')->atLeast()->once();
        Log::shouldReceive('warning')->zeroOrMoreTimes();

        $this->runJob(new ExtractSermon($log), $mockExtractor, $this->createStub(VideoStorageService::class));

        $log->refresh();
        $this->assertSame('extraction_complete', $log->current_step);
        $this->assertNull($log->video_file_path);
        $this->assertSame('extracted/audio-service.mp3', $log->audio_file_path);
        $this->assertEqualsWithDelta(1200.0, (float) $log->processing_metadata->toArray()['trim']['observed_duration'], 0.001);

        @unlink($sourceFile);
        @unlink($extractedAudioFile);
    }

    /**
     * R1: a sermon that runs on into minutes of digital zero is cut at its last sound, and an
     * ending with no words to judge it by is held for the operator rather than marked partial.
     */
    #[Test]
    public function a_sermon_running_into_digital_padding_is_cut_at_its_last_sound_and_held(): void
    {
        config(['media-processing.storage.temp_disk' => 'local']);
        config(['filesystems.disks.local.driver' => 'local']);

        $tempDir = storage_path('app/livestreams');
        if (! is_dir($tempDir)) {
            mkdir($tempDir, 0755, true);
        }
        $sourceFile = $tempDir.'/padded-service.mp3';
        file_put_contents($sourceFile, str_repeat("\xFF\xFB", 512));
        $extractedDir = storage_path('app/extracted');
        if (! is_dir($extractedDir)) {
            mkdir($extractedDir, 0755, true);
        }
        $extractedAudioFile = $extractedDir.'/padded-service.mp3';
        file_put_contents($extractedAudioFile, str_repeat("\xFF\xFB", 512));

        $lines = [];
        for ($frame = 0; $frame * 0.5 < 2000.0; $frame++) {
            $time = $frame * 0.5;
            $lines[] = "frame:{$frame} pts:{$frame} pts_time:{$time}";
            $lines[] = 'lavfi.astats.Overall.RMS_level='.($time < 1500.0 ? '-24.0' : '-inf');
        }
        Storage::disk('local')->put('temp/rms_padded.log', implode("\n", $lines));

        $log = MediaProcessingLog::factory()->audio()->pending()->create([
            'processing_intent' => ProcessingIntent::WholeService,
            'sermon_start_time' => 600.0,
            'sermon_end_time' => 1800.0,
            'source_file_path' => 'livestreams/padded-service.mp3',
            'rms_log_path' => 'temp/rms_padded.log',
        ]);
        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id, 'section_type' => 'sermon',
            'start_time' => 600.0, 'end_time' => 1800.0, 'duration' => 1200.0, 'needs_manual_review' => false,
            'metadata' => ['confidence_level' => 'high', 'classification_mode' => 'openlp_aligned'],
        ]);

        $mockExtractor = $this->createMock(VideoExtractionService::class);
        $mockExtractor->expects($this->once())
            ->method('extractMedia')
            ->with(
                $this->anything(),
                $this->callback(fn (array $spans): bool => abs((float) end($spans)['end_time'] - 1500.0) < 1.0),
                AudioProfile::Speech, $this->anything(), $this->anything(), $this->anything(), true, $this->anything(), false, $this->anything(),
            )
            ->willReturn(new ExtractedMedia(null, 'temp/padded-service.mp3', null, [
                'passed' => true, 'expected_samples' => 43_224_000, 'observed_samples' => 43_224_000, 'sample_rate' => 48000, 'tolerance_samples' => 2305,
            ]));
        $mockExtractor->expects($this->once())
            ->method('storePublicAudio')
            ->willReturn(['audio_path' => 'extracted/padded-service.mp3', 'full_path' => $extractedAudioFile, 'size' => 1024]);

        Log::shouldReceive('info')->zeroOrMoreTimes();
        Log::shouldReceive('warning')->zeroOrMoreTimes();

        $this->runJob(new ExtractSermon($log), $mockExtractor, $this->createStub(VideoStorageService::class));

        $tail = $log->fresh()->processing_metadata->toArray()['recording_tail'];
        $this->assertSame('ambiguous_ending', $tail['decision']);
        // The extraction plan already stops at the last sound; the trim is the backstop for one that does not.
        $this->assertEqualsWithDelta(1500.0, $tail['sermon_end_seconds'], 1.0);
        $this->assertEqualsWithDelta(500.0, $tail['tail']['padded_seconds'], 1.0);
        $this->assertContains('sermon_runs_into_recording_end', $section->fresh()->metadata->toArray()['review_flags']);

        @unlink($sourceFile);
        @unlink($extractedAudioFile);
        Storage::disk('local')->delete('temp/rms_padded.log');
    }

    /**
     * A sermon whose cut opens on a hundred near-silent seconds is cut from a second before its voice, unless speech
     * nobody could transcribe is in them (#1564 part 3).
     *
     * @param  array{0: float, 1: float}|null  $untranscribed
     */
    #[Test]
    #[TestWith([null, 699.0, 'trimmed'])]
    #[TestWith([[650.0, 680.0], 600.0, 'untranscribed_speech_in_quiet'])]
    public function a_sermon_cut_that_opens_on_a_long_quiet_stretch_starts_just_before_the_voice(?array $untranscribed, float $expected, string $decision): void
    {
        config(['media-processing.storage.temp_disk' => 'local']);
        config(['filesystems.disks.local.driver' => 'local']);

        $tempDir = storage_path('app/livestreams');
        if (! is_dir($tempDir)) {
            mkdir($tempDir, 0755, true);
        }
        $sourceFile = $tempDir.'/quiet-open-service.mp3';
        file_put_contents($sourceFile, str_repeat("\xFF\xFB", 512));
        $extractedDir = storage_path('app/extracted');
        if (! is_dir($extractedDir)) {
            mkdir($extractedDir, 0755, true);
        }
        $extractedAudioFile = $extractedDir.'/quiet-open-service.mp3';
        file_put_contents($extractedAudioFile, str_repeat("\xFF\xFB", 512));

        $lines = [];
        for ($frame = 0; $frame * 0.5 < 2000.0; $frame++) {
            $time = $frame * 0.5;
            $lines[] = "frame:{$frame} pts:{$frame} pts_time:{$time}";
            $lines[] = 'lavfi.astats.Overall.RMS_level='.($time < 700.0 ? '-50.0' : '-24.0');
        }
        Storage::disk('local')->put('temp/rms_quiet_open.log', implode("\n", $lines));

        $log = MediaProcessingLog::factory()->audio()->pending()->create([
            'processing_intent' => ProcessingIntent::WholeService,
            'sermon_start_time' => 600.0,
            'sermon_end_time' => 1800.0,
            'source_file_path' => 'livestreams/quiet-open-service.mp3',
            'rms_log_path' => 'temp/rms_quiet_open.log',
        ]);
        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id, 'section_type' => 'sermon',
            'start_time' => 600.0, 'end_time' => 1800.0, 'duration' => 1200.0, 'needs_manual_review' => false,
            'metadata' => ['confidence_level' => 'high', 'classification_mode' => 'openlp_aligned',
                ...($untranscribed === null ? [] : ['review_flags' => [ServiceStructureValidator::FLAG_UNTRANSCRIBED_SPEECH_BEFORE_SECTION],
                    'ai_notes' => [UntranscribedSpeechBeforeSection::note(...$untranscribed)]])],
        ]);
        if ($untranscribed !== null) {
            $log->writeProcessingMetadata(static function (array $metadata) use ($untranscribed): array {
                $metadata[UntranscribedSpeechRecovery::METADATA_KEY] = [['start' => $untranscribed[0], 'end' => $untranscribed[1], 'words' => 0, 'cues' => 0]];

                return $metadata;
            });
        }

        $mockExtractor = $this->createMock(VideoExtractionService::class);
        $mockExtractor->expects($this->once())
            ->method('extractMedia')
            ->with(
                $this->anything(),
                $this->callback(fn (array $spans): bool => abs((float) $spans[0]['start_time'] - $expected) < 1.0),
                AudioProfile::Speech, $this->anything(), $this->anything(), $this->anything(), true, $this->anything(), false, $this->anything(),
            )
            ->willReturn(new ExtractedMedia(null, 'temp/quiet-open-service.mp3', null, [
                'passed' => true, 'expected_samples' => 1, 'observed_samples' => 1, 'sample_rate' => 48000, 'tolerance_samples' => 2305,
            ]));
        $mockExtractor->expects($this->once())
            ->method('storePublicAudio')
            ->willReturn(['audio_path' => 'extracted/quiet-open-service.mp3', 'full_path' => $extractedAudioFile, 'size' => 1024]);

        Log::shouldReceive('info')->zeroOrMoreTimes();
        Log::shouldReceive('warning')->zeroOrMoreTimes();

        $this->runJob(new ExtractSermon($log), $mockExtractor, $this->createStub(VideoStorageService::class));

        $quiet = $log->fresh()->processing_metadata->toArray()['leading_quiet'];
        $this->assertSame($decision, $quiet['decision']);
        $this->assertEqualsWithDelta(600.0, $quiet['original_start'], 0.001);
        $this->assertEqualsWithDelta($expected, $quiet['new_start'] ?? $quiet['original_start'], 1.0);
        $this->assertNotNull($section->fresh());

        @unlink($sourceFile);
        @unlink($extractedAudioFile);
        Storage::disk('local')->delete('temp/rms_quiet_open.log');
    }

    #[Test]
    public function it_uses_named_section_bounds_even_when_the_legacy_preference_is_disabled(): void
    {
        config(['media-processing.storage.temp_disk' => 'local']);
        config(['filesystems.disks.local.driver' => 'local']);
        config(['media-processing.section_classification.prefer_high_confidence_sermon_section' => false]);

        $tempDir = storage_path('app/livestreams');
        if (! is_dir($tempDir)) {
            mkdir($tempDir, 0755, true);
        }
        $videoFile = $tempDir.'/classified-disabled.mp4';
        file_put_contents($videoFile, str_repeat("\x00", 1024));

        $extractedDir = storage_path('app/extracted');
        if (! is_dir($extractedDir)) {
            mkdir($extractedDir, 0755, true);
        }
        $extractedAudioFile = $extractedDir.'/classified-disabled.mp3';
        file_put_contents($extractedAudioFile, str_repeat("\xFF\xFB", 512));

        $log = MediaProcessingLog::factory()->livestream()->pending()->create([
            'sermon_start_time' => 200.0,
            'sermon_end_time' => 2200.0,
            'source_file_path' => 'livestreams/classified-disabled.mp4',
        ]);

        ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id,
            'section_type' => 'sermon',
            'start_time' => 600.0,
            'end_time' => 1800.0,
            'duration' => 1200.0,
            'needs_manual_review' => false,
            'metadata' => [
                'confidence_level' => 'high',
                'classification_mode' => 'openlp_aligned',
            ],
        ]);

        $mockExtractor = $this->createMock(VideoExtractionService::class);
        $mockExtractor->expects($this->once())
            ->method('extractMedia')
            ->with(
                $this->anything(),
                $this->callback(fn (array $segments): bool => $segments === [['start_time' => 600.0, 'end_time' => 1800.0]]),
                AudioProfile::Speech
            )
            ->willReturn($this->extracted('extracted/classified-disabled-video.mp4'));

        $mockExtractor->expects($this->once())
            ->method('storePublicAudio')
            ->willReturn([
                'audio_path' => 'extracted/classified-disabled.mp3',
                'full_path' => $extractedAudioFile,
                'original_size' => 10485760,
                'final_size' => 5242880, 'size' => 5242880,
                'compression_applied' => true,
                'compression_ratio' => 0.5,
                'valid_for_transcription' => true,
            ]);

        $mockStorage = $this->createStub(VideoStorageService::class);

        Log::shouldReceive('info')->atLeast()->once();
        Log::shouldReceive('warning')->zeroOrMoreTimes();

        $job = new ExtractSermon($log);
        $this->runJob($job, $mockExtractor, $mockStorage);

        $log->refresh();
        $this->assertSame('extraction_complete', $log->current_step);
        $this->assertSame('extracted/classified-disabled-video.mp4', $log->video_file_path);

        @unlink($videoFile);
        @unlink($extractedAudioFile);
    }

    #[Test]
    public function it_uses_concat_extraction_plan_for_non_adjacent_bible_and_sermon_sections(): void
    {
        config(['media-processing.storage.temp_disk' => 'local']);
        config(['filesystems.disks.local.driver' => 'local']);
        config(['media-processing.section_classification.prefer_high_confidence_sermon_section' => true]);
        config(['media-processing.section_extraction.enhanced_sermon.allow_non_adjacent_concat' => true]);
        config(['media-processing.section_extraction.enhanced_sermon.adjacent_gap_seconds' => 60]);

        $tempDir = storage_path('app/livestreams');
        if (! is_dir($tempDir)) {
            mkdir($tempDir, 0755, true);
        }
        $videoFile = $tempDir.'/classified-concat.mp4';
        file_put_contents($videoFile, str_repeat("\x00", 1024));

        $extractedDir = storage_path('app/extracted');
        if (! is_dir($extractedDir)) {
            mkdir($extractedDir, 0755, true);
        }
        $extractedAudioFile = $extractedDir.'/classified-concat.mp3';
        file_put_contents($extractedAudioFile, str_repeat("\xFF\xFB", 512));

        $concatVideo = storage_path('app/temp/concat-sermon.mp4');
        if (! is_dir(dirname($concatVideo))) {
            mkdir(dirname($concatVideo), 0755, true);
        }
        file_put_contents($concatVideo, str_repeat("\x00", 1024));

        $log = MediaProcessingLog::factory()->livestream()->pending()->create([
            'sermon_start_time' => null,
            'sermon_end_time' => null,
            'source_file_path' => 'livestreams/classified-concat.mp4',
        ]);

        ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id,
            'section_type' => 'bible_reading',
            'section_order' => 1,
            'start_time' => 120.0,
            'end_time' => 300.0,
            'duration' => 180.0,
            'needs_manual_review' => false,
            'metadata' => [
                'confidence_level' => 'high',
                'classification_mode' => 'openlp_aligned',
                'reading_reference' => 'John 3:1-16',
                'sermon_reference' => 'John 3:1-16',
            ],
        ]);

        ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id,
            'section_type' => 'sermon',
            'section_order' => 2,
            'start_time' => 900.0,
            'end_time' => 2100.0,
            'duration' => 1200.0,
            'needs_manual_review' => false,
            'metadata' => [
                'confidence_level' => 'high',
                'classification_mode' => 'openlp_aligned',
                'reading_reference' => 'John 3:1-16',
                'sermon_reference' => 'John 3:1-16',
            ],
        ]);

        $mockExtractor = $this->createMock(VideoExtractionService::class);
        // Both parts go to one encode, each normalised as speech on its own.
        $mockExtractor->expects($this->once())
            ->method('extractMedia')
            ->with(
                $this->anything(),
                $this->callback(fn (array $segments): bool => count($segments) === 2
                    && $segments[0]['start_time'] === 120.0 && $segments[1]['start_time'] === 900.0),
                AudioProfile::Speech,
            )
            ->willReturn($this->extracted('temp/concat-sermon.mp4'));

        $mockExtractor->expects($this->once())
            ->method('storePublicAudio')
            ->with(
                // The MP3 is split from the same treated sound in the same encode, never cut again.
                'temp/sermon.mp3',
                $this->anything(),
            )
            ->willReturn([
                'audio_path' => 'extracted/classified-concat.mp3',
                'full_path' => $extractedAudioFile,
                'original_size' => 10485760,
                'final_size' => 5242880, 'size' => 5242880,
                'compression_applied' => true,
                'compression_ratio' => 0.5,
                'valid_for_transcription' => true,
            ]);

        $mockStorage = $this->createStub(VideoStorageService::class);

        Log::shouldReceive('info')->atLeast()->once();
        Log::shouldReceive('warning')->zeroOrMoreTimes();

        $job = new ExtractSermon($log);
        $this->runJob(
            $job,
            $mockExtractor,
            $mockStorage,
            $this->probeWithDuration(1325.25, $concatVideo),
        );

        $log->refresh();
        $this->assertSame('extraction_complete', $log->current_step);
        $this->assertSame('temp/concat-sermon.mp4', $log->video_file_path);

        // The concat cut joins a 180s reading and a 1200s sermon across a gap.
        // The run bounds keep the true source window (reading start 120 →
        // sermon end 2100) so segment_end_time stays a real livestream
        // timestamp; the planned 1380s duration is derived from the recorded
        // segment list, excluding the gap, while the emitted media is probed
        // separately.
        $this->assertEqualsWithDelta(120.0, (float) $log->sermon_start_time, 0.01);
        $this->assertEqualsWithDelta(2100.0, (float) $log->sermon_end_time, 0.01);
        $this->assertEqualsWithDelta(1380.0, (float) $log->extractedSermonMediaDuration(), 0.01);
        $this->assertEqualsWithDelta(1380.0, (float) data_get($log->processing_metadata?->toArray(), 'trim.final_duration'), 0.01);
        $this->assertEqualsWithDelta(1325.25, (float) $log->observedSermonMediaDuration(), 0.01);

        @unlink($videoFile);
        @unlink($extractedAudioFile);
        @unlink($concatVideo);
    }

    #[Test]
    public function it_does_not_replace_missing_sections_with_the_dominant_speech_segment(): void
    {
        config(['media-processing.storage.temp_disk' => 'local']);
        config(['filesystems.disks.local.driver' => 'local']);

        $tempDir = storage_path('app/livestreams');
        if (! is_dir($tempDir)) {
            mkdir($tempDir, 0755, true);
        }
        $videoFile = $tempDir.'/dominant-speech.mp4';
        file_put_contents($videoFile, str_repeat("\x00", 1024));

        $extractedDir = storage_path('app/extracted');
        if (! is_dir($extractedDir)) {
            mkdir($extractedDir, 0755, true);
        }
        $extractedAudioFile = $extractedDir.'/dominant-speech.mp3';
        file_put_contents($extractedAudioFile, str_repeat("\xFF\xFB", 512));

        $log = MediaProcessingLog::factory()->livestream()->pending()->create([
            'sermon_start_time' => 100.0,
            'sermon_end_time' => 999.0,
            'source_file_path' => 'livestreams/dominant-speech.mp4',
        ]);

        LivestreamSegment::factory()->speech()->create([
            'media_processing_log_id' => $log->id,
            'segment_index' => 1,
            'segment_order' => 1,
            'start_time' => 300.0,
            'end_time' => 1800.0,
            'duration' => 1500.0,
        ]);

        LivestreamSegment::factory()->speech()->create([
            'media_processing_log_id' => $log->id,
            'segment_index' => 2,
            'segment_order' => 2,
            'start_time' => 1850.0,
            'end_time' => 2600.0,
            'duration' => 750.0,
        ]);

        $extractor = $this->createMock(VideoExtractionService::class);
        $extractor->expects($this->never())->method('extractMedia');
        $extractor->expects($this->never())->method('extractMedia');
        $extractor->expects($this->never())->method('storePublicAudio');
        Mail::fake();
        $this->runJob(new ExtractSermon($log), $extractor, $this->createStub(VideoStorageService::class));
        $log->refresh();
        $this->assertSame('manual_review_required', $log->current_step);
        $this->assertSame('sermon_composition_review', $log->manualReviewMetadata()['reason_code']);
        $this->assertNull($log->video_file_path);
        @unlink($videoFile);
        @unlink($extractedAudioFile);
    }

    #[Test]
    public function it_stores_structured_manual_review_metadata_when_flagging_ambiguous_run(): void
    {
        $log = MediaProcessingLog::factory()->livestream()->pending()->create([
            'sermon_start_time' => 300.0,
            'sermon_end_time' => 2100.0,
            'source_file_path' => 'livestreams/review-structured.mp4',
        ]);

        // Two similarly-sized speech blocks — ratio will fail
        LivestreamSegment::factory()->speech()->create([
            'media_processing_log_id' => $log->id,
            'segment_index' => 1,
            'segment_order' => 1,
            'start_time' => 0.0,
            'end_time' => 1320.0,
            'duration' => 1320.0,
        ]);

        LivestreamSegment::factory()->speech()->create([
            'media_processing_log_id' => $log->id,
            'segment_index' => 2,
            'segment_order' => 2,
            'start_time' => 1400.0,
            'end_time' => 2300.0,
            'duration' => 900.0,
        ]);

        $mockExtractor = $this->createMock(VideoExtractionService::class);
        $mockExtractor->expects($this->never())->method('extractMedia');
        $mockStorage = $this->createStub(VideoStorageService::class);

        Mail::fake();
        Log::shouldReceive('warning')->zeroOrMoreTimes();
        Log::shouldReceive('info')->zeroOrMoreTimes();

        $job = new ExtractSermon($log);
        $this->runJob($job, $mockExtractor, $mockStorage);

        $log->refresh();
        $review = $log->manualReviewMetadata();
        $this->assertSame('required', $review['status']);
        $this->assertSame('sermon_composition_review', $review['reason_code']);
        $this->assertNotEmpty($review['reason_message']);
        $this->assertNotNull($review['flagged_at']);
        $this->assertSame([], $review['speech_segments'] ?? []);
    }

    #[Test]
    public function an_ambiguous_concluding_prayer_parks_without_extending_the_sermon(): void
    {
        config(['media-processing.storage.temp_disk' => 'local']);
        config(['filesystems.disks.local.driver' => 'local']);

        $tempDir = storage_path('app/livestreams');
        if (! is_dir($tempDir)) {
            mkdir($tempDir, 0755, true);
        }
        $videoFile = $tempDir.'/sermon-boundary-review.mp4';
        file_put_contents($videoFile, str_repeat("\x00", 1024));

        $extractedDir = storage_path('app/extracted');
        if (! is_dir($extractedDir)) {
            mkdir($extractedDir, 0755, true);
        }
        $extractedAudioFile = $extractedDir.'/boundary-review-audio.mp3';
        file_put_contents($extractedAudioFile, str_repeat("\xFF\xFB", 512));

        $log = MediaProcessingLog::factory()->livestream()->pending()->create([
            'sermon_start_time' => 600.0,
            'sermon_end_time' => 2100.0,
            'source_file_path' => 'livestreams/sermon-boundary-review.mp4',
        ]);

        $sermon = ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id,
            'section_type' => ServiceSectionType::Sermon->value,
            'section_order' => 1,
            'start_time' => 600.0,
            'end_time' => 2100.0,
            'duration' => 1500.0,
            'confidence' => 0.98,
            'needs_manual_review' => false,
            'metadata' => ['confidence_level' => 'high'],
        ]);

        ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id,
            'section_type' => ServiceSectionType::Prayer->value,
            'section_order' => 2,
            'start_time' => 2110.0,
            'end_time' => 2160.0,
            'duration' => 50.0,
        ]);
        ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id,
            'section_type' => ServiceSectionType::Prayer->value,
            'section_order' => 3,
            'start_time' => 2170.0,
            'end_time' => 2220.0,
            'duration' => 50.0,
        ]);
        ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id,
            'section_type' => ServiceSectionType::Song->value,
            'section_order' => 4,
            'start_time' => 2230.0,
            'end_time' => 2400.0,
            'duration' => 170.0,
        ]);

        $extractor = $this->createMock(VideoExtractionService::class);
        $extractor->expects($this->never())->method('extractMedia');
        $extractor->expects($this->never())->method('extractMedia');
        $extractor->expects($this->never())->method('storePublicAudio');
        Mail::fake();
        $this->runJob(new ExtractSermon($log), $extractor, $this->createStub(VideoStorageService::class));
        $log->refresh();
        $this->assertSame('manual_review_required', $log->current_step);
        $this->assertSame('sermon_composition_review', $log->manualReviewMetadata()['reason_code']);
        $this->assertNull($log->video_file_path);
        @unlink($videoFile);
        @unlink($extractedAudioFile);
    }

    #[Test]
    public function a_reviewed_sermon_boundary_flag_does_not_block_a_replay_of_the_same_span(): void
    {
        $log = MediaProcessingLog::factory()->livestream()->pending()->create([
            'sermon_start_time' => 600.0,
            'sermon_end_time' => 2100.0,
            'source_file_path' => 'livestreams/sermon-boundary-replay.mp4',
        ]);

        // The state a flagged run is left in by the pass above.
        ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id,
            'section_type' => ServiceSectionType::Sermon->value,
            'section_order' => 1,
            'start_time' => 600.0,
            'end_time' => 2100.0,
            'duration' => 1500.0,
            'confidence' => 0.98,
            'needs_manual_review' => true,
            'metadata' => [
                'confidence_level' => 'high',
                'review_flags' => [ServiceStructureValidator::FLAG_SERMON_BOUNDARY_MATERIAL_RISK],
            ],
        ]);

        $plan = app(SermonExtractionPlanResolver::class)->resolve($log);

        // The flagged section is still selected. Refusing it would fall back to
        // the log's own times at best, and leave a flagged run with nothing to
        // re-cut and nothing for the reviewer to act on at worst.
        $this->assertSame('service_sections', $plan['source']);
        $this->assertEqualsWithDelta(600.0, $plan['segments'][0]['start_time'], 0.01);
        $this->assertEqualsWithDelta(2100.0, $plan['segments'][0]['end_time'], 0.01);
    }

    #[Test]
    public function a_confirmed_rms_segment_does_not_replace_the_missing_identified_sermon(): void
    {
        config(['media-processing.storage.temp_disk' => 'local']);
        config(['filesystems.disks.local.driver' => 'local']);

        $tempDir = storage_path('app/livestreams');
        if (! is_dir($tempDir)) {
            mkdir($tempDir, 0755, true);
        }
        $videoFile = $tempDir.'/confirmed-segment.mp4';
        file_put_contents($videoFile, str_repeat("\x00", 1024));

        $extractedDir = storage_path('app/extracted');
        if (! is_dir($extractedDir)) {
            mkdir($extractedDir, 0755, true);
        }
        $extractedAudioFile = $extractedDir.'/confirmed-segment.mp3';
        file_put_contents($extractedAudioFile, str_repeat("\xFF\xFB", 512));

        $log = MediaProcessingLog::factory()->livestream()->pending()->create([
            'sermon_start_time' => 100.0,
            'sermon_end_time' => 999.0,
            'source_file_path' => 'livestreams/confirmed-segment.mp4',
        ]);

        // Two similar-sized blocks that would normally fail the confidence check
        LivestreamSegment::factory()->speech()->create([
            'media_processing_log_id' => $log->id,
            'segment_index' => 1,
            'segment_order' => 1,
            'start_time' => 600.0,
            'end_time' => 1800.0,
            'duration' => 1200.0,
        ]);

        $confirmedSegment = LivestreamSegment::factory()->speech()->create([
            'media_processing_log_id' => $log->id,
            'segment_index' => 2,
            'segment_order' => 2,
            'start_time' => 2000.0,
            'end_time' => 3100.0,
            'duration' => 1100.0,
        ]);

        // Simulate the admin having already confirmed the second segment
        $log->update([
            'processing_metadata' => [
                'manual_review' => [
                    'status' => 'confirmed',
                    'reason_code' => 'ratio_below_threshold',
                    'reason_message' => 'The longest speech block was Resolve the identified sermon sections and uncovered speech.',
                    'flagged_at' => now()->subMinutes(10)->toIso8601String(),
                    'speech_segments' => [],
                    'confirmed_segment_id' => $confirmedSegment->id,
                    'confirmed_by_user_id' => 1,
                    'confirmed_at' => now()->toIso8601String(),
                ],
            ],
        ]);

        $extractor = $this->createMock(VideoExtractionService::class);
        $extractor->expects($this->never())->method('extractMedia');
        $extractor->expects($this->never())->method('extractMedia');
        $extractor->expects($this->never())->method('storePublicAudio');
        Mail::fake();
        $this->runJob(new ExtractSermon($log), $extractor, $this->createStub(VideoStorageService::class));
        $log->refresh();
        $this->assertSame('manual_review_required', $log->current_step);
        $this->assertSame('sermon_composition_review', $log->manualReviewMetadata()['reason_code']);
        $this->assertNull($log->video_file_path);
        @unlink($videoFile);
        @unlink($extractedAudioFile);
    }

    #[Test]
    public function it_marks_for_manual_review_and_stops_when_multiple_long_speech_blocks_are_similar(): void
    {
        $operation = $this->createHistoricImportOperation();
        $log = MediaProcessingLog::factory()->livestream()->pending()->create([
            'historic_import_operation_id' => $operation->id,
            'processing_metadata' => ['historic_import' => ['operation_id' => $operation->operation_id, 'job_key' => 'extract-review']],
            'sermon_start_time' => 300.0,
            'sermon_end_time' => 2100.0,
            'source_file_path' => 'livestreams/review-multiple.mp4',
        ]);

        LivestreamSegment::factory()->speech()->create([
            'media_processing_log_id' => $log->id,
            'segment_index' => 1,
            'segment_order' => 1,
            'start_time' => 0.0,
            'end_time' => 1500.0,
            'duration' => 1500.0,
        ]);

        LivestreamSegment::factory()->speech()->create([
            'media_processing_log_id' => $log->id,
            'segment_index' => 2,
            'segment_order' => 2,
            'start_time' => 1600.0,
            'end_time' => 2900.0,
            'duration' => 1300.0,
        ]);

        $mockExtractor = $this->createMock(VideoExtractionService::class);
        $mockExtractor->expects($this->never())->method('extractMedia');
        $mockExtractor->expects($this->never())->method('storePublicAudio');

        $mockStorage = $this->createStub(VideoStorageService::class);

        Mail::fake();
        Log::shouldReceive('warning')->zeroOrMoreTimes();
        Log::shouldReceive('info')->zeroOrMoreTimes();

        $job = new ExtractSermon($log);
        $this->runJob($job, $mockExtractor, $mockStorage);

        $log->refresh();
        $this->assertSame('failed', $log->status->value);
        $this->assertSame('manual_review_required', $log->current_step);
        $this->assertStringContainsString('Identify one sermon section before extraction.', $log->error_message ?? '');
        Mail::assertNothingQueued();
        $this->assertDatabaseHas('historic_import_alerts', [
            'historic_import_operation_id' => $operation->id,
            'kind' => 'manual_review_extraction',
        ]);
    }

    /**
     * Run 1314, 2026-09-17. A full re-run reached extraction with its sermon under a
     * content hold, fell back to the recorded bounds, found one dominant speech
     * block and cut it: 1016-3436 s, a testimony, a prayer and a reading included,
     * with no error. An operator's hold is the one case where a clear RMS block is
     * no evidence at all, because the operator has already said the automated
     * account of this sermon cannot be trusted.
     */
    #[Test]
    public function it_parks_a_run_whose_sermon_is_content_held_even_when_one_speech_block_dominates(): void
    {
        $log = MediaProcessingLog::factory()->livestream()->pending()->create([
            'sermon_start_time' => 1016.5,
            'sermon_end_time' => 3436.0,
            'source_file_path' => 'livestreams/held-sermon.mp4',
        ]);

        $sermon = ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id,
            'section_type' => ServiceSectionType::Sermon->value,
            'section_order' => 1,
            'start_time' => 1712.0,
            'end_time' => 3417.0,
            'duration' => 1705.0,
            'needs_manual_review' => true,
            'metadata' => [
                'confidence_level' => 'high',
                'review_flags' => [HoldSectionForContentReview::FLAG],
                HoldSectionForContentReview::METADATA_KEY => [[
                    'reason' => 'Transcript split into one-word sentences',
                    'evidence' => 'blind comparison register',
                    'held_at' => '2026-09-17T16:37:02+00:00',
                ]],
            ],
        ]);

        // One 40-minute block and nothing near it: the RMS guard alone would cut it.
        LivestreamSegment::factory()->speech()->create([
            'media_processing_log_id' => $log->id,
            'segment_index' => 1,
            'segment_order' => 1,
            'start_time' => 1016.5,
            'end_time' => 3436.0,
            'duration' => 2419.5,
        ]);

        $mockExtractor = $this->createMock(VideoExtractionService::class);
        $mockExtractor->expects($this->never())->method('extractMedia');
        $mockExtractor->expects($this->never())->method('extractMedia');
        $mockExtractor->expects($this->never())->method('storePublicAudio');

        Mail::fake();
        Log::shouldReceive('warning')->zeroOrMoreTimes();
        Log::shouldReceive('info')->zeroOrMoreTimes();

        $job = new ExtractSermon($log);
        $job->chain([new SubmitToProcessing($log), new PrepareSectionPublicationCandidates($log)]);
        $candidateJob = $job->chained[1];
        $this->runJob($job, $mockExtractor, $this->createStub(VideoStorageService::class));
        $this->assertSame([$candidateJob], $job->chained, 'Only unrelated section preparation continues; no sermon jobs or cleanup.');

        $log->refresh();
        $this->assertSame('failed', $log->status->value);
        $this->assertSame('manual_review_required', $log->current_step);
        $this->assertStringContainsString("--held-section={$sermon->id}", $log->error_message ?? '');
        $this->assertTrue(HoldSectionForContentReview::isHeld($sermon->fresh()->metadata->reviewFlags ?? []));
    }

    #[Test]
    public function an_unresolved_ensemble_dispute_blocks_even_the_baseline_sermon_cut(): void
    {
        $log = MediaProcessingLog::factory()->livestream()->pending()->create([
            'sermon_start_time' => 100.0,
            'sermon_end_time' => 500.0,
            'source_file_path' => 'livestreams/ensemble-dispute.mp4',
            'processing_metadata' => [
                'service_structure_ensemble' => [[
                    'attempt_id' => 'fixture',
                    'composition' => [
                        'validation_passed' => true,
                        'degraded' => false,
                        'disputes' => [['type' => 'song', 'start_time' => 490.0]],
                    ],
                ]],
            ],
        ]);

        $extractor = $this->createMock(VideoExtractionService::class);
        $extractor->expects($this->never())->method('extractMedia');
        $extractor->expects($this->never())->method('extractMedia');
        Mail::fake();

        $this->runJob(new ExtractSermon($log), $extractor, $this->createStub(VideoStorageService::class));

        $log->refresh();
        $this->assertSame('manual_review_required', $log->current_step);
        $this->assertStringContainsString('ensemble evidence needs review', (string) $log->error_message);
    }

    #[Test]
    public function it_marks_for_manual_review_when_no_speech_block_meets_twenty_minutes(): void
    {
        $log = MediaProcessingLog::factory()->livestream()->pending()->create([
            'sermon_start_time' => 300.0,
            'sermon_end_time' => 2100.0,
            'source_file_path' => 'livestreams/review-none.mp4',
        ]);

        LivestreamSegment::factory()->speech()->create([
            'media_processing_log_id' => $log->id,
            'segment_index' => 1,
            'segment_order' => 1,
            'start_time' => 0.0,
            'end_time' => 600.0,
            'duration' => 600.0,
        ]);

        LivestreamSegment::factory()->speech()->create([
            'media_processing_log_id' => $log->id,
            'segment_index' => 2,
            'segment_order' => 2,
            'start_time' => 650.0,
            'end_time' => 1250.0,
            'duration' => 600.0,
        ]);

        $mockExtractor = $this->createMock(VideoExtractionService::class);
        $mockExtractor->expects($this->never())->method('extractMedia');
        $mockExtractor->expects($this->never())->method('storePublicAudio');

        $mockStorage = $this->createStub(VideoStorageService::class);

        Mail::fake();
        Log::shouldReceive('warning')->zeroOrMoreTimes();
        Log::shouldReceive('info')->zeroOrMoreTimes();

        $job = new ExtractSermon($log);
        $this->runJob($job, $mockExtractor, $mockStorage);

        $log->refresh();
        $this->assertSame('failed', $log->status->value);
        $this->assertSame('manual_review_required', $log->current_step);
        $this->assertStringContainsString('Identify one sermon section before extraction.', $log->error_message ?? '');
        Mail::assertQueued(ManualReviewRequired::class);
    }

    #[Test]
    public function it_marks_for_manual_review_when_ratio_threshold_is_not_met(): void
    {
        $log = MediaProcessingLog::factory()->livestream()->pending()->create([
            'sermon_start_time' => 300.0,
            'sermon_end_time' => 2100.0,
            'source_file_path' => 'livestreams/review-ratio.mp4',
        ]);

        // 22 minutes - only one exceeds 20 min threshold
        LivestreamSegment::factory()->speech()->create([
            'media_processing_log_id' => $log->id,
            'segment_index' => 1,
            'segment_order' => 1,
            'start_time' => 0.0,
            'end_time' => 1320.0,
            'duration' => 1320.0,
        ]);

        // 15 minutes - 1320 < 900 * 1.5 = 1350, so ratio fails
        LivestreamSegment::factory()->speech()->create([
            'media_processing_log_id' => $log->id,
            'segment_index' => 2,
            'segment_order' => 2,
            'start_time' => 1400.0,
            'end_time' => 2300.0,
            'duration' => 900.0,
        ]);

        $mockExtractor = $this->createMock(VideoExtractionService::class);
        $mockExtractor->expects($this->never())->method('extractMedia');
        $mockExtractor->expects($this->never())->method('storePublicAudio');

        $mockStorage = $this->createStub(VideoStorageService::class);

        Mail::fake();
        Log::shouldReceive('warning')->zeroOrMoreTimes();
        Log::shouldReceive('info')->zeroOrMoreTimes();

        $job = new ExtractSermon($log);
        $this->runJob($job, $mockExtractor, $mockStorage);

        $log->refresh();
        $this->assertSame('failed', $log->status->value);
        $this->assertSame('manual_review_required', $log->current_step);
        $this->assertStringContainsString('Identify one sermon section before extraction.', $log->error_message ?? '');
        Mail::assertQueued(ManualReviewRequired::class);
    }

    #[Test]
    public function it_throws_when_extraction_throws(): void
    {
        config(['media-processing.storage.temp_disk' => 'local']);
        config(['filesystems.disks.local.driver' => 'local']);

        $tempDir = storage_path('app/livestreams');
        if (! is_dir($tempDir)) {
            mkdir($tempDir, 0755, true);
        }
        $videoFile = $tempDir.'/fail-video.mp4';
        file_put_contents($videoFile, str_repeat("\x00", 1024));

        $log = MediaProcessingLog::factory()->livestream()->pending()->create([
            'sermon_start_time' => 300.0,
            'sermon_end_time' => 2100.0,
            'source_file_path' => 'livestreams/fail-video.mp4',
        ]);

        ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id,
            'section_type' => ServiceSectionType::Sermon,
            'start_time' => $log->sermon_start_time,
            'end_time' => $log->sermon_end_time,
            'duration' => $log->sermon_end_time - $log->sermon_start_time,
            'needs_manual_review' => false,
        ]);

        $mockExtractor = $this->createMock(VideoExtractionService::class);
        $mockExtractor->expects($this->once())
            ->method('extractMedia')
            ->willThrowException(new \Exception('FFmpeg segfault'));

        $mockStorage = $this->createStub(VideoStorageService::class);

        Log::shouldReceive('info')->atLeast()->once();
        Log::shouldReceive('error')->once();

        $job = new ExtractSermon($log);

        try {
            $this->runJob($job, $mockExtractor, $mockStorage);
            $this->fail('Expected exception was not thrown');
        } catch (\Exception $e) {
            $this->assertEquals('FFmpeg segfault', $e->getMessage());
        }

        $log->refresh();
        $this->assertNotSame(ProcessingStatus::Failed, $log->status, 'The failure handler decides that, once no attempt is left.');

        @unlink($videoFile);
    }

    #[Test]
    public function it_throws_when_audio_file_does_not_exist_after_extraction(): void
    {
        config(['media-processing.storage.temp_disk' => 'local']);
        config(['filesystems.disks.local.driver' => 'local']);

        $tempDir = storage_path('app/livestreams');
        if (! is_dir($tempDir)) {
            mkdir($tempDir, 0755, true);
        }
        $videoFile = $tempDir.'/verify-video.mp4';
        file_put_contents($videoFile, str_repeat("\x00", 1024));

        $log = MediaProcessingLog::factory()->livestream()->pending()->create([
            'sermon_start_time' => 300.0,
            'sermon_end_time' => 2100.0,
            'source_file_path' => 'livestreams/verify-video.mp4',
        ]);

        ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id,
            'section_type' => ServiceSectionType::Sermon,
            'start_time' => $log->sermon_start_time,
            'end_time' => $log->sermon_end_time,
            'duration' => $log->sermon_end_time - $log->sermon_start_time,
            'needs_manual_review' => false,
        ]);

        $mockExtractor = $this->createMock(VideoExtractionService::class);
        $mockExtractor->expects($this->once())
            ->method('extractMedia')
            ->willReturn($this->extracted('extracted/sermon-video.mp4'));

        $mockExtractor->expects($this->once())
            ->method('storePublicAudio')
            ->willReturn([
                'audio_path' => 'extracted/ghost-audio.mp3',
                'full_path' => '/nonexistent/path/ghost-audio.mp3',
                'original_size' => 10485760,
                'final_size' => 5242880, 'size' => 5242880,
                'compression_applied' => false,
                'compression_ratio' => 1.0,
                'valid_for_transcription' => true,
            ]);

        $mockStorage = $this->createStub(VideoStorageService::class);

        Log::shouldReceive('info')->atLeast()->once();
        Log::shouldReceive('error')->once();

        $job = new ExtractSermon($log);

        try {
            $this->runJob($job, $mockExtractor, $mockStorage);
            $this->fail('Expected exception was not thrown');
        } catch (\Exception $e) {
            $this->assertStringContainsString('file does not exist', $e->getMessage());
        }

        @unlink($videoFile);
    }

    #[Test]
    public function it_rejects_a_zero_length_extracted_video(): void
    {
        config(['media-processing.storage.temp_disk' => 'local']);
        config(['filesystems.disks.local.driver' => 'local']);

        $tempDir = storage_path('app/livestreams');
        if (! is_dir($tempDir)) {
            mkdir($tempDir, 0755, true);
        }
        $videoFile = $tempDir.'/zero-duration-video.mp4';
        file_put_contents($videoFile, str_repeat("\x00", 1024));

        $extractedDir = storage_path('app/extracted');
        if (! is_dir($extractedDir)) {
            mkdir($extractedDir, 0755, true);
        }
        $extractedAudioFile = $extractedDir.'/zero-duration-audio.mp3';
        file_put_contents($extractedAudioFile, str_repeat("\xFF\xFB", 512));

        $log = MediaProcessingLog::factory()->livestream()->pending()->create([
            'sermon_start_time' => 300.0,
            'sermon_end_time' => 2100.0,
            'source_file_path' => 'livestreams/zero-duration-video.mp4',
        ]);

        ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id,
            'section_type' => ServiceSectionType::Sermon,
            'start_time' => $log->sermon_start_time,
            'end_time' => $log->sermon_end_time,
            'duration' => $log->sermon_end_time - $log->sermon_start_time,
            'needs_manual_review' => false,
        ]);

        $mockExtractor = $this->createMock(VideoExtractionService::class);
        $mockExtractor->expects($this->once())
            ->method('extractMedia')
            ->willReturn($this->extracted('extracted/zero-duration-video.mp4'));
        // The MP3 is made from the measured video, so an empty video is refused
        // before any audio is cut from it.
        $mockExtractor->expects($this->never())->method('storePublicAudio');

        $mockStorage = $this->createStub(VideoStorageService::class);

        Log::shouldReceive('info')->atLeast()->once();
        Log::shouldReceive('error')->once();

        $job = new ExtractSermon($log);

        try {
            $this->runJob($job, $mockExtractor, $mockStorage, $this->probeWithDuration(0.0));
            $this->fail('Expected zero-duration extraction to fail');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('positive duration', $exception->getMessage());
        }

        $log->refresh();
        $this->assertNotSame(ProcessingStatus::Failed, $log->status, 'The failure handler decides that, once no attempt is left.');

        @unlink($videoFile);
        @unlink($extractedAudioFile);
    }

    #[Test]
    public function failed_method_leaves_the_run_to_the_failure_handler(): void
    {
        $log = MediaProcessingLog::factory()->livestream()->processing()->create();

        Log::shouldReceive('error')->once();

        $job = new ExtractSermon($log);
        $job->failed(new \Exception('Extraction timeout'));

        $log->refresh();
        $this->assertNotSame(ProcessingStatus::Failed, $log->status, 'The failure handler decides that, once no attempt is left.');
    }

    /**
     * D1: the 2024-02-11 evening was a visiting mission's presentation with no
     * sermon in it. RMS speech duration cannot tell that from one long block of
     * speech, so the run failed on `candidate_exceeds_maximum_duration` — a
     * content fact reported as a defect. The structure now says it outright, and
     * extraction stands down instead of extracting or failing.
     */
    #[Test]
    public function it_concludes_without_extracting_when_the_structure_asserts_no_sermon(): void
    {
        Bus::fake();

        $log = MediaProcessingLog::factory()->livestream()->pending()->create([
            'source_file_path' => 'livestreams/mission-evening.mp4',
            'duration' => 4401.83,
            'processing_metadata' => [
                'service_structure' => [
                    'sections' => [],
                    'sermon_absence' => [
                        'occasion' => 'mission_presentation',
                        'explanation' => 'A visiting mission presented its work for the whole evening.',
                    ],
                ],
            ],
        ]);

        // One unbroken block of speech: exactly the shape that produced
        // `candidate_exceeds_maximum_duration`.
        LivestreamSegment::factory()->create([
            'media_processing_log_id' => $log->id,
            'classification' => 'speech',
            'start_time' => 0.0,
            'end_time' => 4401.83,
            'duration' => 4401.83,
        ]);

        $mockExtractor = $this->createMock(VideoExtractionService::class);
        $mockExtractor->expects($this->never())->method('extractMedia');
        $mockExtractor->expects($this->never())->method('extractMedia');

        $this->runJob(new ExtractSermon($log), $mockExtractor, $this->createStub(VideoStorageService::class));

        $log->refresh();

        $this->assertFalse($log->isFailed());
        $this->assertNull($log->processing_metadata?->manualReview?->status);

        // A service with no sermon still has clips to cut and promote, and working copies to release.
        Bus::assertChained([PrepareSectionPublicationCandidates::class, SendCompletionNotification::class, PromoteHistoricAssets::class, CleanupTemporaryFiles::class]);
    }

    /**
     * 894 (operator, 2026-10-15): the livestream download of a Sunday whose 1080p local
     * capture already holds the sermon. The service keeps this run's structure and songs,
     * so their clips are still prepared, but the sermon stays the better recording's: no
     * cut, no sermon row, and nothing downstream writes through it.
     */
    #[Test]
    public function it_adopts_the_sermon_a_better_recording_of_the_service_holds(): void
    {
        Bus::fake();

        $service = ChurchService::factory()->create();
        $capture = MediaProcessingLog::factory()->create([
            'church_service_id' => $service->id,
            'status' => ProcessingStatus::Completed,
            'processing_metadata' => ['format_details' => ['height' => 1080, 'bit_rate' => 2_663_497]],
        ]);
        $held = Sermon::factory()->create([
            'livestream_processing_id' => $capture->processing_id,
            'content_type' => TalkType::Sermon,
            'duration' => 1790.0,
        ]);
        $log = MediaProcessingLog::factory()->livestream()->pending()->create([
            'church_service_id' => $service->id,
            'sermon_start_time' => 300.0,
            'sermon_end_time' => 2100.0,
            'source_file_path' => 'livestreams/full-service.mp4',
            'processing_metadata' => ['format_details' => ['height' => 720, 'bit_rate' => 490_906]],
        ]);
        ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id,
            'section_type' => ServiceSectionType::Sermon,
            'start_time' => 300.0,
            'end_time' => 2100.0,
            'duration' => 1800.0,
            'needs_manual_review' => false,
        ]);

        $mockExtractor = $this->createMock(VideoExtractionService::class);
        $mockExtractor->expects($this->never())->method('extractMedia');

        $this->runJob(new ExtractSermon($log), $mockExtractor, $this->createStub(VideoStorageService::class));

        $log->refresh();

        $this->assertFalse($log->isFailed());
        $this->assertNull($log->sermon_id);
        $this->assertSame(
            ['sermon_id' => $held->id, 'holder_processing_id' => $capture->processing_id],
            array_intersect_key($log->processing_metadata?->toArray()['sermon_adopted'] ?? [], array_flip(['sermon_id', 'holder_processing_id'])),
        );
        Bus::assertChained([PrepareSectionPublicationCandidates::class, SendCompletionNotification::class, PromoteHistoricAssets::class, CleanupTemporaryFiles::class]);
    }

    #[Test]
    public function it_still_extracts_when_a_sermon_section_sits_beside_a_stray_absence_assertion(): void
    {
        $log = MediaProcessingLog::factory()->livestream()->pending()->create([
            'source_file_path' => 'livestreams/test.mp4',
            'duration' => 3600.0,
            'sermon_start_time' => 600.0,
            'sermon_end_time' => 2400.0,
            'processing_metadata' => [
                'service_structure' => [
                    'sections' => [[
                        'type' => 'sermon',
                        'title' => 'A real sermon',
                        'start_time' => 600.0,
                        'end_time' => 2400.0,
                        'confidence' => 0.95,
                        'oos_item_id' => null,
                        'song_title' => null,
                        'reading_reference' => null,
                        'sermon_reference' => null,
                        'summary' => null,
                        'notes' => [],
                    ]],
                    'sermon_absence' => [
                        'occasion' => null,
                        'explanation' => 'No preaching took place.',
                    ],
                ],
            ],
        ]);

        $this->assertNull($log->assertedSermonAbsence());
    }

    #[Test]
    public function a_re_cut_that_supersedes_a_stored_video_marks_the_run_for_replacement(): void
    {
        config(['media-processing.storage.temp_disk' => 'local']);
        config(['filesystems.disks.local.driver' => 'local']);

        [$videoFile, $extractedAudioFile] = $this->stageExtractionFiles();

        $sermon = Sermon::factory()->create([
            'video_file_path' => 'sermons/1135/video.mp4',
        ]);

        $log = MediaProcessingLog::factory()->livestream()->pending()->create([
            'sermon_id' => $sermon->id,
            'sermon_start_time' => 300.0,
            'sermon_end_time' => 2100.0,
            'source_file_path' => 'livestreams/test-video.mp4',
        ]);

        // What the earlier extraction produced, and what StoreSermonVideo put on disk.
        $log->recordStoredSermonVideo(1549.27);

        $this->assertFalse($log->fresh()->isReExtraction());

        ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id,
            'section_type' => ServiceSectionType::Sermon,
            'start_time' => $log->sermon_start_time,
            'end_time' => $log->sermon_end_time,
            'duration' => $log->sermon_end_time - $log->sermon_start_time,
            'needs_manual_review' => false,
        ]);

        $this->runJob(
            new ExtractSermon($log->fresh()),
            $this->extractorStubbedTo($extractedAudioFile),
            $this->createStub(VideoStorageService::class),
            $this->probeWithDuration(1916.83, Storage::disk('local')->path('extracted/sermon-video.mp4')),
        );

        $this->assertTrue(
            $log->fresh()->isReExtraction(),
            'A cut that no longer matches the stored video must authorise its replacement.',
        );

        @unlink($videoFile);
        @unlink($extractedAudioFile);
    }

    #[Test]
    public function a_corpus_recut_that_supersedes_a_stored_video_stays_a_corpus_recut(): void
    {
        config(['media-processing.storage.temp_disk' => 'local']);
        config(['filesystems.disks.local.driver' => 'local']);

        [$videoFile, $extractedAudioFile] = $this->stageExtractionFiles();

        $sermon = Sermon::factory()->create([
            'video_file_path' => 'sermons/1135/video.mp4',
        ]);

        $log = MediaProcessingLog::factory()->livestream()->pending()->create([
            'sermon_id' => $sermon->id,
            'sermon_start_time' => 300.0,
            'sermon_end_time' => 2100.0,
            'source_file_path' => 'livestreams/test-video.mp4',
        ]);

        // What the earlier extraction produced, and what StoreSermonVideo put on disk.
        $log->recordStoredSermonVideo(1549.27);

        $log->markAsReExtraction(corpusRerun: true);

        ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id,
            'section_type' => ServiceSectionType::Sermon,
            'start_time' => $log->sermon_start_time,
            'end_time' => $log->sermon_end_time,
            'duration' => $log->sermon_end_time - $log->sermon_start_time,
            'needs_manual_review' => false,
        ]);

        $this->runJob(
            new ExtractSermon($log->fresh()),
            $this->extractorStubbedTo($extractedAudioFile),
            $this->createStub(VideoStorageService::class),
            $this->probeWithDuration(1916.83, Storage::disk('local')->path('extracted/sermon-video.mp4')),
        );

        $this->assertTrue($log->fresh()->isReExtraction());
        $this->assertTrue(
            $log->fresh()->isCorpusRerunExtraction(),
            'Re-authorising a changed cut must not turn a corpus re-cut into one that overwrites the previous media.',
        );

        @unlink($videoFile);
        @unlink($extractedAudioFile);
    }

    #[Test]
    public function an_unchanged_re_cut_leaves_the_stored_video_alone(): void
    {
        config(['media-processing.storage.temp_disk' => 'local']);
        config(['filesystems.disks.local.driver' => 'local']);

        [$videoFile, $extractedAudioFile] = $this->stageExtractionFiles();

        $sermon = Sermon::factory()->create([
            'video_file_path' => 'sermons/1141/video.mp4',
        ]);

        $log = MediaProcessingLog::factory()->livestream()->pending()->create([
            'sermon_id' => $sermon->id,
            'sermon_start_time' => 300.0,
            'sermon_end_time' => 2100.0,
            'source_file_path' => 'livestreams/test-video.mp4',
        ]);

        $log->recordStoredSermonVideo(1792.25);

        ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id,
            'section_type' => ServiceSectionType::Sermon,
            'start_time' => $log->sermon_start_time,
            'end_time' => $log->sermon_end_time,
            'duration' => $log->sermon_end_time - $log->sermon_start_time,
            'needs_manual_review' => false,
        ]);

        $this->runJob(
            new ExtractSermon($log->fresh()),
            $this->extractorStubbedTo($extractedAudioFile),
            $this->createStub(VideoStorageService::class),
            $this->probeWithDuration(1792.25, Storage::disk('local')->path('extracted/sermon-video.mp4')),
        );

        $this->assertFalse(
            $log->fresh()->isReExtraction(),
            'An identical re-cut is not a replacement and must not claim the authority to be one.',
        );

        @unlink($videoFile);
        @unlink($extractedAudioFile);
    }

    #[Test]
    public function a_re_cut_that_moves_the_span_without_changing_its_length_marks_the_run_for_replacement(): void
    {
        config(['media-processing.storage.temp_disk' => 'local']);
        config(['filesystems.disks.local.driver' => 'local']);

        [$videoFile, $extractedAudioFile] = $this->stageExtractionFiles();

        $sermon = Sermon::factory()->create([
            'video_file_path' => 'sermons/1203/video.mp4',
        ]);

        // The corrected plan: the same 30 minutes, one minute later.
        $log = MediaProcessingLog::factory()->livestream()->pending()->create([
            'sermon_id' => $sermon->id,
            'sermon_start_time' => 360.0,
            'sermon_end_time' => 2160.0,
            'source_file_path' => 'livestreams/test-video.mp4',
        ]);

        // The stored video was cut from the slipped span.
        $log->recordStoredSermonVideo(1800.0, [['start_time' => 300.0, 'end_time' => 2100.0]]);

        ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id,
            'section_type' => ServiceSectionType::Sermon,
            'start_time' => $log->sermon_start_time,
            'end_time' => $log->sermon_end_time,
            'duration' => $log->sermon_end_time - $log->sermon_start_time,
            'needs_manual_review' => false,
        ]);

        $this->runJob(
            new ExtractSermon($log->fresh()),
            $this->extractorStubbedTo($extractedAudioFile),
            $this->createStub(VideoStorageService::class),
            $this->probeWithDuration(1800.0, Storage::disk('local')->path('extracted/sermon-video.mp4')),
        );

        $this->assertTrue(
            $log->fresh()->isReExtraction(),
            'A cut from different source time is a replacement even when its length is unchanged.',
        );

        @unlink($videoFile);
        @unlink($extractedAudioFile);
    }

    #[Test]
    public function a_moved_span_is_detected_from_the_previous_trim_when_the_stored_video_predates_its_spans(): void
    {
        config(['media-processing.storage.temp_disk' => 'local']);
        config(['filesystems.disks.local.driver' => 'local']);

        [$videoFile, $extractedAudioFile] = $this->stageExtractionFiles();

        $sermon = Sermon::factory()->create([
            'video_file_path' => 'sermons/1183/video.mp4',
        ]);

        $log = MediaProcessingLog::factory()->livestream()->pending()->create([
            'sermon_id' => $sermon->id,
            'sermon_start_time' => 360.0,
            'sermon_end_time' => 2160.0,
            'source_file_path' => 'livestreams/test-video.mp4',
            'processing_metadata' => [
                'trim' => [
                    'observed_duration' => 1800.0,
                    'segments' => [['start_time' => 300.0, 'end_time' => 2100.0]],
                ],
            ],
        ]);

        ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id,
            'section_type' => ServiceSectionType::Sermon,
            'start_time' => $log->sermon_start_time,
            'end_time' => $log->sermon_end_time,
            'duration' => $log->sermon_end_time - $log->sermon_start_time,
            'needs_manual_review' => false,
        ]);

        $this->runJob(
            new ExtractSermon($log->fresh()),
            $this->extractorStubbedTo($extractedAudioFile),
            $this->createStub(VideoStorageService::class),
            $this->probeWithDuration(1800.0, Storage::disk('local')->path('extracted/sermon-video.mp4')),
        );

        $this->assertTrue(
            $log->fresh()->isReExtraction(),
            'The previous extraction\'s spans describe the stored video on runs that predate the recorded spans.',
        );

        @unlink($videoFile);
        @unlink($extractedAudioFile);
    }

    #[Test]
    public function a_re_cut_from_the_same_spans_leaves_the_stored_video_alone(): void
    {
        config(['media-processing.storage.temp_disk' => 'local']);
        config(['filesystems.disks.local.driver' => 'local']);

        [$videoFile, $extractedAudioFile] = $this->stageExtractionFiles();

        $sermon = Sermon::factory()->create([
            'video_file_path' => 'sermons/1305/video.mp4',
        ]);

        $log = MediaProcessingLog::factory()->livestream()->pending()->create([
            'sermon_id' => $sermon->id,
            'sermon_start_time' => 360.0,
            'sermon_end_time' => 2160.0,
            'source_file_path' => 'livestreams/test-video.mp4',
        ]);

        $log->recordStoredSermonVideo(1800.0, [['start_time' => 360.0, 'end_time' => 2160.0]]);

        ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id,
            'section_type' => ServiceSectionType::Sermon,
            'start_time' => $log->sermon_start_time,
            'end_time' => $log->sermon_end_time,
            'duration' => $log->sermon_end_time - $log->sermon_start_time,
            'needs_manual_review' => false,
        ]);

        $this->runJob(
            new ExtractSermon($log->fresh()),
            $this->extractorStubbedTo($extractedAudioFile),
            $this->createStub(VideoStorageService::class),
            $this->probeWithDuration(1800.0, Storage::disk('local')->path('extracted/sermon-video.mp4')),
        );

        $this->assertFalse($log->fresh()->isReExtraction());

        @unlink($videoFile);
        @unlink($extractedAudioFile);
    }

    /**
     * Review finding 2: a re-cut of a sermon already published is compared with the published
     * bytes as they stood before the cut, written to a key of its own, and parked before
     * submission while held, so the published URL keeps serving the original throughout review.
     */
    #[Test]
    public function a_much_shorter_recut_is_staged_beside_the_published_file_and_parks_before_submission(): void
    {
        config(['media-processing.storage.temp_disk' => 'local', 'filesystems.disks.local.driver' => 'local']);
        Storage::fake('public');
        config(['media-processing.storage.sermon_disk' => 'public']);
        Mail::fake();

        $tempDir = storage_path('app/livestreams');
        if (! is_dir($tempDir)) {
            mkdir($tempDir, 0755, true);
        }
        file_put_contents($tempDir.'/recut-service.mp3', str_repeat("\xFF\xFB", 512));
        $extractedDir = storage_path('app/extracted');
        if (! is_dir($extractedDir)) {
            mkdir($extractedDir, 0755, true);
        }
        $extractedAudioFile = $extractedDir.'/recut-service.mp3';
        file_put_contents($extractedAudioFile, str_repeat("\xFF\xFB", 512));

        $log = MediaProcessingLog::factory()->audio()->pending()->create([
            'processing_intent' => ProcessingIntent::WholeService,
            'sermon_start_time' => 600.0,
            'sermon_end_time' => 1800.0,
            'source_file_path' => 'livestreams/recut-service.mp3',
        ]);
        $publishedKey = "sermons/audio/{$log->processing_id}_sermon.mp3";
        Storage::disk('public')->put($publishedKey, 'the published recording');
        $sermon = Sermon::factory()->create(['audio_file_path' => $publishedKey, 'asset_disk' => 'public']);
        $log->update(['sermon_id' => $sermon->id]);
        ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id, 'section_type' => 'sermon',
            'start_time' => 600.0, 'end_time' => 1800.0, 'duration' => 1200.0, 'needs_manual_review' => false,
            'metadata' => ['confidence_level' => 'high', 'classification_mode' => 'openlp_aligned'],
        ]);

        $published = $this->createStub(ExtractedMediaDurationProbe::class);
        $published->method('durationOf')->willReturn(2800.0);
        $this->app->instance(ExtractedMediaDurationProbe::class, $published);

        $sha = hash('sha256', 'the published recording');
        $extractor = $this->createMock(VideoExtractionService::class);
        $extractor->method('extractMedia')->willReturn(new ExtractedMedia(null, 'temp/recut-service.mp3', null, [
            'passed' => true, 'expected_samples' => 57_600_000, 'observed_samples' => 57_600_000, 'sample_rate' => 48000, 'tolerance_samples' => 2305,
        ]));
        $extractor->expects($this->once())
            ->method('storePublicAudio')
            ->with($this->anything(), "{$log->processing_id}_sermon_".substr($sha, 0, 12).'.mp3')
            ->willReturn(['audio_path' => 'extracted/recut-service.mp3', 'full_path' => $extractedAudioFile, 'size' => 1024]);

        Log::shouldReceive('info')->zeroOrMoreTimes();
        Log::shouldReceive('warning')->zeroOrMoreTimes();

        $job = new ExtractSermon($log);
        $job->chain([new SubmitToProcessing($log), new PrepareSectionPublicationCandidates($log)]);
        $candidateJob = $job->chained[1];
        $this->runJob($job, $extractor, $this->createStub(VideoStorageService::class), $this->probeWithDuration(1200.0));

        $this->assertSame([$candidateJob], $job->chained, 'Submission waits for the operator; song candidates go on.');
        $log->refresh();
        $this->assertSame('manual_review_required', $log->current_step);
        $this->assertSame(FlagSermonRecutShortening::FLAG, $log->manualReviewMetadata()['reason_code'] ?? null);
        $this->assertSame($sha, $log->processing_metadata->toArray()['recut_shortening']['incumbent_sha256']);
        $this->assertTrue($log->processing_metadata->toArray()['recut_shortening']['held']);
        $this->assertSame($publishedKey, $sermon->fresh()->audio_file_path);
        $this->assertSame('the published recording', Storage::disk('public')->get($publishedKey));

        @unlink($tempDir.'/recut-service.mp3');
        @unlink($extractedAudioFile);
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function stageExtractionFiles(): array
    {
        $tempDir = storage_path('app/livestreams');
        if (! is_dir($tempDir)) {
            mkdir($tempDir, 0755, true);
        }
        $videoFile = $tempDir.'/test-video.mp4';
        file_put_contents($videoFile, str_repeat("\x00", 1024));

        $extractedDir = storage_path('app/extracted');
        if (! is_dir($extractedDir)) {
            mkdir($extractedDir, 0755, true);
        }
        $extractedAudioFile = $extractedDir.'/sermon-audio.mp3';
        file_put_contents($extractedAudioFile, str_repeat("\xFF\xFB", 512));

        return [$videoFile, $extractedAudioFile];
    }

    private function extractorStubbedTo(string $extractedAudioFile): VideoExtractionService
    {
        $extractor = $this->createStub(VideoExtractionService::class);
        $extractor->method('extractMedia')->willReturn($this->extracted('extracted/sermon-video.mp4'));
        $extractor->method('storePublicAudio')->willReturn([
            'audio_path' => 'extracted/sermon-audio.mp3',
            'full_path' => $extractedAudioFile,
            'original_size' => 10485760,
            'final_size' => 5242880, 'size' => 5242880,
            'compression_applied' => false,
            'compression_ratio' => 1.0,
            'valid_for_transcription' => true,
        ]);

        return $extractor;
    }

    /**
     * The §4.1b duration census: 12 sermon MP3s lost their closing words while
     * their videos kept them. An MP3 that is not its video's whole audio track is
     * held, whatever produced it.
     */
    #[Test]
    public function a_re_cut_from_the_same_spans_with_new_audio_overrides_replaces_the_stored_video(): void
    {
        config(['media-processing.storage.temp_disk' => 'local']);
        config(['filesystems.disks.local.driver' => 'local']);

        [$videoFile, $extractedAudioFile] = $this->stageExtractionFiles();

        $sermon = Sermon::factory()->create([
            'video_file_path' => 'sermons/1305/video.mp4',
        ]);

        $log = MediaProcessingLog::factory()->livestream()->pending()->create([
            'sermon_id' => $sermon->id,
            'sermon_start_time' => 360.0,
            'sermon_end_time' => 2160.0,
            'source_file_path' => 'livestreams/test-video.mp4',
        ]);

        $log->recordStoredSermonVideo(1800.0, [['start_time' => 360.0, 'end_time' => 2160.0]]);
        // The operator turns on hum removal for this recording after the video was stored.
        $this->artisan('media:audio-treatment', ['run' => $log->id, 'profile' => 'speech', '--set' => ['hum_hz=50']])->assertSuccessful();

        ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id,
            'section_type' => ServiceSectionType::Sermon,
            'start_time' => $log->sermon_start_time,
            'end_time' => $log->sermon_end_time,
            'duration' => $log->sermon_end_time - $log->sermon_start_time,
            'needs_manual_review' => false,
        ]);

        $this->runJob(
            new ExtractSermon($log->fresh()),
            $this->extractorStubbedTo($extractedAudioFile),
            $this->createStub(VideoStorageService::class),
            $this->probeWithDuration(1800.0, Storage::disk('local')->path('extracted/sermon-video.mp4')),
        );

        $this->assertTrue($log->fresh()->isReExtraction());

        @unlink($videoFile);
        @unlink($extractedAudioFile);
    }

    #[Test]
    public function it_holds_the_sermon_when_its_mp3_is_shorter_than_its_video(): void
    {
        $sourceDirectory = storage_path('app/livestreams');
        if (! is_dir($sourceDirectory)) {
            mkdir($sourceDirectory, 0755, true);
        }
        file_put_contents($sourceDirectory.'/audio-length.mp4', str_repeat("\x00", 1024));

        $extractedDirectory = storage_path('app/extracted');
        if (! is_dir($extractedDirectory)) {
            mkdir($extractedDirectory, 0755, true);
        }
        $extractedAudioFile = $extractedDirectory.'/audio-length.mp3';
        file_put_contents($extractedAudioFile, str_repeat("\xFF\xFB", 512));

        $log = MediaProcessingLog::factory()->livestream()->pending()->create([
            'sermon_start_time' => null,
            'sermon_end_time' => null,
            'source_file_path' => 'livestreams/audio-length.mp4',
        ]);

        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id,
            'section_type' => 'sermon',
            'start_time' => 420.0,
            'end_time' => 1980.0,
            'duration' => 1560.0,
            'needs_manual_review' => false,
            'metadata' => [
                'confidence_level' => 'high',
                'classification_mode' => 'openlp_aligned',
            ],
        ]);

        $extractor = $this->createStub(VideoExtractionService::class);
        $extractor->method('extractMedia')->willReturn($this->extracted('extracted/audio-length-video.mp4'));
        $extractor->method('storePublicAudio')->willReturn([
            'audio_path' => 'extracted/audio-length.mp3',
            'full_path' => $extractedAudioFile,
            'original_size' => 1024,
            'final_size' => 1024, 'size' => 1024,
            'compression_applied' => false,
            'compression_ratio' => 1.0,
            'valid_for_transcription' => true,
        ]);

        $videoLength = $this->createStub(Format::class);
        $videoLength->method('get')->willReturn(1560.0);
        $audioLength = $this->createStub(Format::class);
        $audioLength->method('get')->willReturn(1548.0);

        $ffprobe = $this->createStub(FFProbe::class);
        $ffprobe->method('format')->willReturnCallback(
            fn (string $path): Format => str_ends_with($path, '.mp3') ? $audioLength : $videoLength,
        );

        Log::shouldReceive('info')->zeroOrMoreTimes();
        Log::shouldReceive('warning')->zeroOrMoreTimes();

        $this->runJob(new ExtractSermon($log), $extractor, $this->createStub(VideoStorageService::class), $ffprobe);

        $log->refresh();
        $section->refresh();

        $this->assertSame('extraction_complete', $log->current_step);
        $this->assertEqualsWithDelta(1548.0, $log->processing_metadata['trim']['audio_duration'] ?? null, 0.01);
        $this->assertContains(FlagSermonAudioLengthMismatch::FLAG, $section->metadata?->toArray()['review_flags'] ?? []);
        $this->assertTrue($section->needs_manual_review);
    }

    /**
     * @param  array<string, mixed>  $report  what the cut's audio treatment reported
     */
    #[Test]
    #[DataProvider('soundNeedingHearing')]
    public function it_records_the_audio_treatment_and_holds_a_sermon_whose_sound_needs_hearing(array $report, string $flag): void
    {
        $sourceDirectory = storage_path('app/livestreams');
        if (! is_dir($sourceDirectory)) {
            mkdir($sourceDirectory, 0755, true);
        }
        file_put_contents($sourceDirectory.'/untreated-part.mp4', str_repeat("\x00", 1024));

        $extractedDirectory = storage_path('app/extracted');
        if (! is_dir($extractedDirectory)) {
            mkdir($extractedDirectory, 0755, true);
        }
        $extractedAudioFile = $extractedDirectory.'/untreated-part.mp3';
        file_put_contents($extractedAudioFile, str_repeat("\xFF\xFB", 512));

        $log = MediaProcessingLog::factory()->livestream()->pending()->create([
            'sermon_start_time' => null,
            'sermon_end_time' => null,
            'source_file_path' => 'livestreams/untreated-part.mp4',
        ]);

        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id,
            'section_type' => 'sermon',
            'start_time' => 420.0,
            'end_time' => 1980.0,
            'duration' => 1560.0,
            'needs_manual_review' => false,
            'metadata' => [
                'confidence_level' => 'high',
                'classification_mode' => 'openlp_aligned',
            ],
        ]);

        $extractor = $this->createStub(VideoExtractionService::class);
        $extractor->method('extractMedia')->willReturn(new ExtractedMedia('extracted/untreated-part-video.mp4', 'temp/sermon.mp3', ['settings' => ['profile' => 'speech'], ...$report]));
        $extractor->method('storePublicAudio')->willReturn([
            'audio_path' => 'extracted/untreated-part.mp3',
            'full_path' => $extractedAudioFile,
            'original_size' => 1024,
            'final_size' => 1024, 'size' => 1024,
            'compression_applied' => false,
            'compression_ratio' => 1.0,
            'valid_for_transcription' => true,
        ]);

        $videoLength = $this->createStub(Format::class);
        $videoLength->method('get')->willReturn(1560.0);
        $audioLength = $this->createStub(Format::class);
        $audioLength->method('get')->willReturn(1560.0);

        $ffprobe = $this->createStub(FFProbe::class);
        $ffprobe->method('format')->willReturnCallback(
            fn (string $path): Format => str_ends_with($path, '.mp3') ? $audioLength : $videoLength,
        );

        Log::shouldReceive('info')->zeroOrMoreTimes();
        Log::shouldReceive('warning')->zeroOrMoreTimes();

        $this->runJob(new ExtractSermon($log), $extractor, $this->createStub(VideoStorageService::class), $ffprobe);

        $log->refresh();
        $section->refresh();

        $this->assertSame('extraction_complete', $log->current_step);
        $this->assertEquals($report['parts'], $log->processing_metadata['audio_treatment']['parts'] ?? null, 'The measurements are kept for the reviewer.');
        $this->assertSame('extracted/untreated-part.mp3', $log->audio_file_path);
        $flags = $section->metadata?->toArray()['review_flags'] ?? [];
        $this->assertSame([$flag], array_values(array_intersect($flags, [FlagSermonAudioPartUntreated::FLAG, FlagSermonAudioLoudnessMissed::FLAG, FlagSermonAudioSpeechNearNoise::FLAG])));
        $this->assertNotContains(FlagSermonAudioLengthMismatch::FLAG, $flags);
        $this->assertTrue($section->needs_manual_review);
    }

    /** @return array<string, array{0: array<string, mixed>, 1: string}> */
    public static function soundNeedingHearing(): array
    {
        return [
            'a part left untreated' => [['parts' => [['untreated_reason' => PartLoudness::Silent]], 'loudness_misses' => []], FlagSermonAudioPartUntreated::FLAG],
            'a part off target' => [
                ['parts' => [['untreated_reason' => null, 'video' => ['integrated' => -18.4, 'true_peak' => -3.0, 'misses' => ['integrated -18.4 LUFS, target -16.0 ±1.0']]]], 'loudness_misses' => ['part 1 video integrated -18.4 LUFS, target -16.0 ±1.0']],
                FlagSermonAudioLoudnessMissed::FLAG,
            ],
            'a part whose speech is close to the room noise' => [
                ['parts' => [['untreated_reason' => null, 'pause_relative' => -12.9], ['untreated_reason' => null, 'pause_relative' => -37.0]], 'loudness_misses' => []],
                FlagSermonAudioSpeechNearNoise::FLAG,
            ],
        ];
    }

    private function runJob(
        ExtractSermon $job,
        VideoExtractionService $mockExtractor,
        VideoStorageService $mockStorage,
        ?FFProbe $ffprobe = null,
    ): void {
        $this->handleJob(
            $job,
            $mockExtractor,
            $mockStorage,
            app(StorageAdapterHelper::class),
            app(SermonExtractionPlanResolver::class),
            new ExtractedMediaDurationProbe(
                app(StorageAdapterHelper::class),
                $ffprobe ?? $this->probeWithDuration(1800.0),
            ),
        );
    }

    private function probeWithDuration(float $duration, ?string $expectedPath = null): FFProbe
    {
        $format = $this->createStub(Format::class);
        $format->method('get')->willReturn($duration);

        if ($expectedPath === null) {
            $ffprobe = $this->createStub(FFProbe::class);
            $ffprobe->method('format')->willReturn($format);

            return $ffprobe;
        }

        // The final video is measured, then the MP3 made from it.
        $ffprobe = $this->createMock(FFProbe::class);
        $ffprobe->expects($this->exactly(2))
            ->method('format')
            ->with($this->logicalOr($expectedPath, $this->stringEndsWith('.mp3')))
            ->willReturn($format);

        return $ffprobe;
    }

    /** What a speech extraction hands back: the video, its own MP3, and a report with every part treated. */
    private function extracted(string $videoPath): ExtractedMedia
    {
        return new ExtractedMedia($videoPath, 'temp/sermon.mp3', ['parts' => []]);
    }
}
