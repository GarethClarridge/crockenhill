<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Media\Video;

use App\Services\Media\Video\RecordingConcatenator;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\Support\RecordingFixture;
use Tests\TestCase;

class RecordingConcatenatorTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();

        config(['media-processing.ffmpeg.ffmpeg_path' => RecordingFixture::FFMPEG]);
        // Quotes and spaces in a path must reach ffmpeg's list file whole.
        $this->directory = sys_get_temp_dir()."/a preacher's parts ".uniqid();
        mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->directory);

        parent::tearDown();
    }

    #[Test]
    public function it_copies_parts_of_one_format_end_to_end_in_the_order_given(): void
    {
        $red = RecordingFixture::video($this->directory.'/red.mkv', 2);
        $blue = RecordingFixture::video($this->directory.'/blue.mkv', 2, 'blue');
        $joined = $this->directory.'/joined.mkv';

        app(RecordingConcatenator::class)->copy([$blue, $red], $joined);

        $this->assertSame('blue', RecordingFixture::colourAt($joined, 1.5));
        $this->assertSame('red', RecordingFixture::colourAt($joined, 2.5));
        $this->assertCount(3, File::files($this->directory), 'The list ffmpeg reads is removed.');
    }

    #[Test]
    public function it_encodes_parts_of_different_formats_as_one(): void
    {
        $red = RecordingFixture::video($this->directory.'/red.mkv', 2);
        $blue = RecordingFixture::video($this->directory.'/blue.mp4', 2, 'blue', arguments: ['-r', '30', '-ar', '44100', '-ac', '1']);
        $joined = $this->directory.'/joined.mp4';

        app(RecordingConcatenator::class)->reencode([$red, $blue], $joined);

        $this->assertSame('red', RecordingFixture::colourAt($joined, 1.5));
        $this->assertSame('blue', RecordingFixture::colourAt($joined, 2.5));
    }

    #[Test]
    public function it_stops_ffmpeg_at_the_time_limit(): void
    {
        $slow = $this->directory.'/ffmpeg';
        file_put_contents($slow, "#!/bin/sh\nexec sleep 30\n");
        chmod($slow, 0755);
        config(['media-processing.ffmpeg.ffmpeg_path' => $slow]);
        $startedAt = microtime(true);

        try {
            app(RecordingConcatenator::class)->copy(['/a.mkv', '/b.mkv'], $this->directory.'/joined.mkv', 0.5);
            $this->fail('The join should have been stopped.');
        } catch (RuntimeException $exception) {
            $this->assertSame('FFmpeg concat did not finish in time.', $exception->getMessage());
        }

        $this->assertLessThan(15, microtime(true) - $startedAt);
        $this->assertCount(1, File::files($this->directory));
    }

    #[Test]
    public function it_says_why_ffmpeg_failed(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('FFmpeg concat failed: ');

        app(RecordingConcatenator::class)->copy([$this->directory.'/missing.mkv'], $this->directory.'/joined.mkv');
    }

    #[Test]
    public function it_refuses_to_encode_one_file_as_a_join(): void
    {
        $this->expectExceptionMessage('at least two input files');

        app(RecordingConcatenator::class)->reencode([$this->directory.'/red.mkv'], $this->directory.'/joined.mp4');
    }
}
