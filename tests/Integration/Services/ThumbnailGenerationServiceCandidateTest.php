<?php

declare(strict_types=1);

namespace Tests\Integration\Services;

use App\Data\ThumbnailResult;
use App\Models\Sermon;
use App\Services\Media\Thumbnail\ThumbnailCanvasComposer;
use App\Services\Media\Thumbnail\ThumbnailForegroundExtractionService;
use App\Services\Media\Thumbnail\ThumbnailGenerationService;
use App\Services\Media\Video\FrameExtractionService;
use App\Services\Processing\StorageAdapterHelper;
use App\Services\Sermon\SermonExposurePolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ThumbnailGenerationServiceCandidateTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Storage::fake('public');

        Config::set('thumbnail-generation', [
            'enabled' => true,
            'storage' => [
                'disk' => 'public',
                'path' => 'sermons/thumbnails',
            ],
            'extraction' => [
                'start_offset' => 300,
                'end_buffer' => 60,
                'fallback_position' => 0.5,
                'min_video_duration' => 420,
            ],
            'processing' => [
                'temp_disk' => 'local',
                'temp_path' => 'temp/thumbnails',
                'cleanup_temp_files' => true,
            ],
            'ffmpeg' => [
                'path' => '/usr/bin/ffmpeg',
                'probe_path' => '/usr/bin/ffprobe',
                'timeout' => 300,
                'threads' => 2,
            ],
        ]);
    }

    public function test_it_selects_the_highest_scoring_thumbnail_candidate(): void
    {
        $sermon = Sermon::factory()->create([
            'title' => 'Scored Sermon',
            'date' => now(),
        ]);

        $frameExtractionService = $this->createConfiguredMock(FrameExtractionService::class, [
            'videoFileExists' => true,
            'ensureLocalVideoPath' => '/videos/test.mp4',
            'getVideoMetadata' => [
                'duration' => 1800.0,
                'width' => 1920,
                'height' => 1080,
                'format_name' => 'mp4',
                'size' => 1000000,
                'bit_rate' => 5000000,
                'codec' => 'h264',
            ],
            'calculateCandidateTimestamps' => [120.0, 240.0, 360.0],
        ]);

        $framePaths = [
            'temp/thumbnails/frame-1.webp',
            'temp/thumbnails/frame-2.webp',
            'temp/thumbnails/frame-3.webp',
        ];

        $this->writeFlatImage($framePaths[0], 128, 128, 128);
        $this->writeHorizontalGradient($framePaths[1]);
        $this->writeCheckerboard($framePaths[2]);

        $frameExtractionService->expects($this->exactly(3))
            ->method('extractBaseFrame')
            ->willReturnOnConsecutiveCalls(...$framePaths);

        $frameExtractionService->expects($this->once())
            ->method('cleanupDownloadedVideo')
            ->with(null);

        $service = new ThumbnailGenerationService(
            $frameExtractionService,
            app(StorageAdapterHelper::class),
            app(ThumbnailForegroundExtractionService::class),
            app(ThumbnailCanvasComposer::class),
            app(SermonExposurePolicy::class),
        );

        $result = $service->generateThumbnail($sermon, 'videos/test.mp4', 'public');

        $this->assertInstanceOf(ThumbnailResult::class, $result);
        $this->assertTrue($result->isSuccess());
        $this->assertSame('candidate-3', $result->metadata['selected_thumbnail_candidate_id']);
        $this->assertSame('sermons/thumbnails/sermon_'.$sermon->id.'_'.date('Y-m-d').'_candidate-3_overlay.webp', $result->thumbnailPath);
        $this->assertCount(3, $result->metadata['thumbnail_candidates']);
        $this->assertSame('sermons/thumbnails/sermon_'.$sermon->id.'_'.date('Y-m-d').'_candidate-3_plain.webp', $result->metadata['plain_thumbnail_path']);
        $this->assertSame('sermons/thumbnails/sermon_'.$sermon->id.'_'.date('Y-m-d').'_candidate-3_card.webp', $result->metadata['card_thumbnail_path']);
        $candidatesById = collect($result->metadata['thumbnail_candidates'])->keyBy('id');
        $this->assertArrayHasKey('card_path', $candidatesById['candidate-3']);
        $this->assertArrayHasKey('overlay_path', $candidatesById['candidate-3']);
        $this->assertArrayNotHasKey('overlay_path', $candidatesById['candidate-1']);
        $this->assertArrayNotHasKey('overlay_path', $candidatesById['candidate-2']);
    }

    public function test_it_keeps_successful_candidates_when_one_plain_candidate_fails(): void
    {
        $sermon = Sermon::factory()->create([
            'title' => 'Partial Sermon',
            'date' => now(),
        ]);

        $frameExtractionService = $this->createConfiguredMock(FrameExtractionService::class, [
            'videoFileExists' => true,
            'ensureLocalVideoPath' => '/videos/test.mp4',
            'getVideoMetadata' => [
                'duration' => 1800.0,
                'width' => 1920,
                'height' => 1080,
                'format_name' => 'mp4',
                'size' => 1000000,
                'bit_rate' => 5000000,
                'codec' => 'h264',
            ],
            'calculateCandidateTimestamps' => [120.0, 240.0, 360.0],
        ]);

        $framePaths = [
            'temp/thumbnails/partial-frame-1.webp',
            'temp/thumbnails/partial-frame-2.webp',
            'temp/thumbnails/partial-frame-3.webp',
        ];

        $this->writeCheckerboard($framePaths[0]);
        $this->writeCheckerboard($framePaths[1]);
        $this->writeCheckerboard($framePaths[2]);

        $frameExtractionService->expects($this->exactly(3))
            ->method('extractBaseFrame')
            ->willReturnOnConsecutiveCalls(...$framePaths);

        $frameExtractionService->expects($this->once())
            ->method('cleanupDownloadedVideo')
            ->with(null);

        $service = $this->getMockBuilder(ThumbnailGenerationService::class)
            ->setConstructorArgs([
                $frameExtractionService,
                app(StorageAdapterHelper::class),
                app(ThumbnailForegroundExtractionService::class),
                app(ThumbnailCanvasComposer::class),
                app(SermonExposurePolicy::class),
            ])
            ->onlyMethods(['createPlainThumbnail'])
            ->getMock();

        $plainCall = 0;
        $service->method('createPlainThumbnail')
            ->willReturnCallback(function () use (&$plainCall): ?string {
                $plainCall++;

                if ($plainCall === 2) {
                    return null;
                }

                $path = "temp/thumbnails/plain-{$plainCall}.webp";
                $this->writeFlatImage($path, 180, 180, 180);

                return $path;
            });

        $result = $service->generateThumbnail($sermon, 'videos/test.mp4', 'public');

        $this->assertTrue($result->isSuccess());
        $this->assertCount(2, $result->metadata['thumbnail_candidates']);
        $this->assertSame(['candidate-1', 'candidate-3'], array_column($result->metadata['thumbnail_candidates'], 'id'));
        $candidatesById = collect($result->metadata['thumbnail_candidates'])->keyBy('id');
        $selectedCandidateId = $result->metadata['selected_thumbnail_candidate_id'];
        $this->assertContains($selectedCandidateId, ['candidate-1', 'candidate-3']);
        $this->assertArrayHasKey('card_path', $candidatesById[$selectedCandidateId]);
        $this->assertArrayHasKey('overlay_path', $candidatesById[$selectedCandidateId]);

        $nonSelectedCandidateId = $selectedCandidateId === 'candidate-1' ? 'candidate-3' : 'candidate-1';
        $this->assertArrayNotHasKey('overlay_path', $candidatesById[$nonSelectedCandidateId]);
    }

    /** @return array<string, array{list<string>, string|null, int, int}> */
    public static function reviewedCandidateCases(): array
    {
        return [
            'first round accepted' => [['candidate-2'], 'candidate-2', 3, 1],
            'second round accepted' => [['NONE', 'candidate-5'], 'candidate-5', 6, 1],
            'no acceptable portrait' => [['NONE', 'NONE'], null, 6, 0],
            'unavailable verdict falls back to local scoring' => [['invalid'], 'candidate-1', 3, 1],
            'unavailable second verdict cannot undo first rejection' => [['NONE', 'invalid'], null, 6, 0],
        ];
    }

    /** @param list<string> $picks */
    #[DataProvider('reviewedCandidateCases')]
    public function test_it_reviews_at_most_two_batches_and_only_extracts_one_portrait(
        array $picks,
        ?string $selectedId,
        int $frameCount,
        int $extractionCount,
    ): void {
        Config::set('thumbnail-generation.frame_review.enabled', true);
        Config::set('openai.api_key', 'fake-key');
        Http::preventStrayRequests();
        $sequence = Http::fakeSequence('https://api.openai.com/v1/responses');
        foreach ($picks as $pick) {
            $sequence->push([
                'status' => 'completed',
                'output' => [['content' => [[
                    'type' => 'output_text',
                    'text' => json_encode([
                        'pick' => $pick,
                        'pose' => $pick === 'NONE' ? null : 'open_hand',
                        'face' => $pick === 'NONE' ? null : ['x' => 500, 'y' => 150, 'width' => 180, 'height' => 230],
                    ]),
                ]]]],
            ]);
        }

        Sermon::factory()->create([
            'series' => 'Series test',
            'date' => '2026-01-04',
            'thumbnail_generated_at' => now(),
            'thumbnail_metadata' => ['frame_review_pose' => 'raised_hand'],
        ]);
        $sermon = Sermon::factory()->create([
            'series' => 'Series test',
            'date' => '2026-01-11',
        ]);

        $frameExtractionService = $this->createConfiguredMock(FrameExtractionService::class, [
            'videoFileExists' => true,
            'ensureLocalVideoPath' => '/videos/test.mp4',
            'getVideoMetadata' => ['duration' => 1800.0, 'width' => 1920, 'height' => 1080],
        ]);
        $frameExtractionService->expects($this->once())
            ->method('calculateCandidateTimestamps')
            ->with(1800.0, 6)
            ->willReturn([300.0, 500.0, 700.0, 900.0, 1100.0, 1300.0]);

        $timestamps = [];
        $frameExtractionService->expects($this->exactly($frameCount))
            ->method('extractBaseFrame')
            ->willReturnCallback(function (string $path, float $timestamp) use (&$timestamps): string {
                $timestamps[] = $timestamp;
                $frame = 'temp/thumbnails/review-'.count($timestamps).'.webp';
                $this->writeCheckerboard($frame);

                return $frame;
            });

        $extractor = $this->createMock(ThumbnailForegroundExtractionService::class);
        $extractor->expects($this->exactly($extractionCount))->method('extract')->willReturn(null);
        $service = new ThumbnailGenerationService(
            $frameExtractionService,
            app(StorageAdapterHelper::class),
            $extractor,
            app(ThumbnailCanvasComposer::class),
            app(SermonExposurePolicy::class),
        );

        $result = $service->generateThumbnail($sermon, 'videos/test.mp4', 'public');

        $this->assertTrue($result->isSuccess());
        $this->assertSame($selectedId, $result->metadata['selected_thumbnail_candidate_id']);
        $this->assertCount($frameCount, $result->metadata['thumbnail_candidates']);
        $this->assertSame(array_slice([300.0, 700.0, 1100.0, 500.0, 900.0, 1300.0], 0, $frameCount), $timestamps);
        Http::assertSentCount(count($picks));
        Http::assertSent(fn (Request $request): bool => $request['model'] === 'gpt-6-luna'
            && $request['store'] === false
            && str_contains($request['input'][0]['content'][0]['text'], 'raised_hand')
            && count(array_filter($request['input'][0]['content'], fn (array $part): bool => $part['type'] === 'input_image')) === 3);

        if ($selectedId === 'candidate-2' || $selectedId === 'candidate-5') {
            $this->assertSame($selectedId, $result->metadata['frame_review_candidate_id']);
            $this->assertSame(['x' => 500, 'y' => 150, 'width' => 180, 'height' => 230], $result->metadata['frame_review_face']);
        }

        if ($selectedId === null) {
            $this->assertStringEndsWith('_text_only_overlay.webp', (string) $result->thumbnailPath);
            $this->assertSame('flat_fallback', $result->metadata['composition_mode']);
            $this->assertNull($result->metadata['plain_thumbnail_path']);
            foreach ($result->metadata['thumbnail_candidates'] as $candidate) {
                $this->assertArrayNotHasKey('overlay_path', $candidate);
            }
        }
    }

    private function writeFlatImage(string $path, int $red, int $green, int $blue): void
    {
        $image = imagecreatetruecolor(64, 36);
        $color = imagecolorallocate($image, $red, $green, $blue);
        imagefill($image, 0, 0, $color);

        $this->storeWebpImage($path, $image);
    }

    private function writeHorizontalGradient(string $path): void
    {
        $image = imagecreatetruecolor(64, 36);

        for ($x = 0; $x < 64; $x++) {
            $shade = (int) round(($x / 63) * 255);
            $color = imagecolorallocate($image, $shade, $shade, $shade);
            imageline($image, $x, 0, $x, 35, $color);
        }

        $this->storeWebpImage($path, $image);
    }

    private function writeCheckerboard(string $path): void
    {
        $image = imagecreatetruecolor(64, 36);
        $white = imagecolorallocate($image, 245, 245, 245);
        $black = imagecolorallocate($image, 15, 15, 15);

        for ($y = 0; $y < 36; $y += 6) {
            for ($x = 0; $x < 64; $x += 6) {
                imagefilledrectangle(
                    $image,
                    $x,
                    $y,
                    $x + 5,
                    $y + 5,
                    (($x + $y) / 6) % 2 === 0 ? $white : $black
                );
            }
        }

        $this->storeWebpImage($path, $image);
    }

    private function storeWebpImage(string $path, \GdImage $image): void
    {
        ob_start();
        imagewebp($image);
        $contents = ob_get_clean();
        imagedestroy($image);

        if (! is_string($contents)) {
            $this->fail('Failed to generate test image contents.');
        }

        Storage::disk('local')->put($path, $contents);
    }
}
