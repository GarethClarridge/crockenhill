<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Media;

use App\Data\SourceMediaCapabilities;
use App\Services\Media\SourceMediaCapabilityProbe;
use Illuminate\Support\Facades\Config;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class SourceMediaCapabilityProbeTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();

        Config::set('media-processing.ffmpeg.ffprobe_path', '/usr/bin/ffprobe');
        $this->directory = sys_get_temp_dir().'/capability-probe-'.uniqid();
        mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->directory.'/*') ?: []);
        rmdir($this->directory);

        parent::tearDown();
    }

    #[Test]
    public function an_mp3_with_cover_art_is_audio_with_an_attached_picture_and_no_moving_picture(): void
    {
        $cover = $this->ffmpeg('cover.png', ['-f', 'lavfi', '-i', 'color=c=red:s=32x32:d=1', '-frames:v', '1']);
        $path = $this->ffmpeg('service.mp3', [
            '-f', 'lavfi', '-i', 'sine=frequency=440:duration=2',
            '-i', $cover,
            '-map', '0:a', '-map', '1:v', '-c:a', 'libmp3lame', '-c:v', 'png',
            '-disposition:v', 'attached_pic', '-id3v2_version', '3',
        ]);

        $capabilities = app(SourceMediaCapabilityProbe::class)->probe($path);

        $this->assertTrue($capabilities->hasAudio);
        $this->assertSame('mp3', $capabilities->audioCodec);
        $this->assertSame(SourceMediaCapabilities::PICTURE_ATTACHED_ONLY, $capabilities->picture);
        $this->assertFalse($capabilities->hasMovingPicture());
        $this->assertEqualsWithDelta(2.0, $capabilities->durationSeconds, 0.1);
    }

    #[Test]
    public function a_plain_mp3_has_audio_and_no_picture(): void
    {
        $path = $this->ffmpeg('plain.mp3', ['-f', 'lavfi', '-i', 'sine=frequency=440:duration=1', '-c:a', 'libmp3lame']);

        $capabilities = app(SourceMediaCapabilityProbe::class)->probe($path);

        $this->assertTrue($capabilities->hasAudio);
        $this->assertSame(SourceMediaCapabilities::PICTURE_ABSENT, $capabilities->picture);
        $this->assertNull($capabilities->pictureStreamIndex);
    }

    #[Test]
    public function a_video_file_has_moving_picture(): void
    {
        $path = $this->ffmpeg('service.mp4', [
            '-f', 'lavfi', '-i', 'testsrc=d=1:s=64x48:r=10',
            '-f', 'lavfi', '-i', 'sine=frequency=440:duration=1',
            '-c:v', 'libx264', '-c:a', 'aac', '-shortest',
        ]);

        $capabilities = app(SourceMediaCapabilityProbe::class)->probe($path);

        $this->assertTrue($capabilities->hasAudio);
        $this->assertTrue($capabilities->hasMovingPicture());
        $this->assertSame('h264', $capabilities->pictureCodec);
    }

    #[Test]
    public function a_file_that_is_not_media_fails_rather_than_reporting_no_streams(): void
    {
        $path = $this->directory.'/broken.mp3';
        file_put_contents($path, 'not a recording');

        $this->expectException(RuntimeException::class);

        app(SourceMediaCapabilityProbe::class)->probe($path);
    }

    #[Test]
    public function a_missing_file_fails(): void
    {
        $this->expectException(RuntimeException::class);

        app(SourceMediaCapabilityProbe::class)->probe($this->directory.'/missing.mp3');
    }

    #[Test]
    public function capabilities_round_trip_through_their_array_form(): void
    {
        $path = $this->ffmpeg('round.mp3', ['-f', 'lavfi', '-i', 'sine=frequency=440:duration=1', '-c:a', 'libmp3lame']);
        $capabilities = app(SourceMediaCapabilityProbe::class)->probe($path);

        $this->assertEquals($capabilities, SourceMediaCapabilities::fromArray($capabilities->toArray()));
        $this->assertNull(SourceMediaCapabilities::fromArray(['schema_version' => 99]));
    }

    /** @param  list<string>  $arguments */
    private function ffmpeg(string $name, array $arguments): string
    {
        $path = $this->directory.'/'.$name;
        (new Process(['/usr/bin/ffmpeg', '-v', 'error', '-y', ...$arguments, $path]))->mustRun();

        return $path;
    }
}
