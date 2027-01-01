<?php

declare(strict_types=1);

namespace Tests\Unit\Providers;

use App\Services\Processing\UnifiedMediaProcessor;
use App\Services\Sermon\LivestreamSegmentationService;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class MediaProcessingServiceProviderTest extends TestCase
{
    #[Test]
    public function it_resolves_unified_media_processor_from_the_container(): void
    {
        $this->assertInstanceOf(UnifiedMediaProcessor::class, app(UnifiedMediaProcessor::class));
    }

    #[Test]
    public function it_resolves_livestream_segmentation_service_from_the_container(): void
    {
        $this->assertInstanceOf(LivestreamSegmentationService::class, app(LivestreamSegmentationService::class));
    }
}
