<?php

declare(strict_types=1);

namespace Tests\Unit\Services;

use App\Services\Media\Video\VideoSegmentationService;
use FFMpeg\FFProbe;
use FFMpeg\FFProbe\DataMapping\Format;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\TestCase;

class VideoSegmentationServiceTest extends TestCase
{
    #[Test]
    public function it_accepts_a_container_it_supports_and_refuses_one_it_does_not(): void
    {
        $this->assertTrue($this->serviceProbing('mov,mp4,m4a,3gp,3g2,mj2')->validateVideoFile('/path/to/video.mp4'));
        $this->assertFalse($this->serviceProbing('image2')->validateVideoFile('/path/to/picture.jpg'));
    }

    #[Test]
    public function it_refuses_a_file_the_probe_cannot_read(): void
    {
        $probe = $this->createStub(FFProbe::class);
        $probe->method('format')->willThrowException(new RuntimeException('Unable to probe'));
        $service = $this->app->make(VideoSegmentationService::class, ['ffprobe' => $probe]);

        $this->assertFalse($service->validateVideoFile('/path/to/video.mp4'));

        $this->expectExceptionMessage('Unable to probe');
        $service->getVideoMetadata('/path/to/video.mp4');
    }

    private function serviceProbing(string $formatName): VideoSegmentationService
    {
        $probe = $this->createStub(FFProbe::class);
        $probe->method('format')->willReturn(new Format(['format_name' => $formatName]));

        return $this->app->make(VideoSegmentationService::class, ['ffprobe' => $probe]);
    }
}
