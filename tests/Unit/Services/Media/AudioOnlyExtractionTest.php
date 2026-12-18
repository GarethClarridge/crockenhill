<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Media;

use App\Data\ServiceSourceMap;
use App\Enums\AudioProfile;
use App\Exceptions\VideoProcessingException;
use App\Services\Media\Audio\AudioCompressionService;
use App\Services\Media\AudioOutputChecker;
use App\Services\Media\Video\VideoExtractionService;
use App\Services\Processing\StorageAdapterHelper;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * Real FFmpeg audio-only cuts of an MP3 shaped like a 2003–13 service recording:
 * a quiet reading, a louder sermon and the cassette's cover art.
 */
class AudioOnlyExtractionTest extends TestCase
{
    private const array READING = ['start_time' => 0.5, 'end_time' => 14.5];

    private const array SERMON = ['start_time' => 16.0, 'end_time' => 39.0];

    private VideoExtractionService $service;

    private string $sourceDirectory;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Config::set('media-processing.ffmpeg.ffmpeg_path', '/usr/bin/ffmpeg');
        Config::set('media-processing.ffmpeg.ffprobe_path', '/usr/bin/ffprobe');
        Config::set('media-processing.storage.temp_disk', 'local');

        $this->sourceDirectory = storage_path('framework/testing/audio-only-sources');
        if (! is_dir($this->sourceDirectory)) {
            mkdir($this->sourceDirectory, 0755, true);
        }

        $this->service = new VideoExtractionService(app(AudioCompressionService::class), app(StorageAdapterHelper::class));
    }

    #[Test]
    public function an_audio_only_cut_is_one_treated_mp3_with_no_video(): void
    {
        $media = $this->service->extractMedia($this->recording(), [self::READING, self::SERMON], AudioProfile::Speech, withPublicAudio: true, withVideo: false);

        $this->assertTrue($media->isAudioOnly());
        $this->assertNull($media->videoPath);
        Storage::disk('local')->assertExists((string) $media->audioPath);
        $this->assertNull($media->audio['video_encoding']);
        $this->assertSame([], $media->loudnessReviewMisses());
        $this->assertCount(2, $media->audio['parts']);
        $this->assertNull($media->audio['parts'][0]['video']);

        $mp3 = Storage::disk('local')->path((string) $media->audioPath);
        $this->assertSame(['audio'], $this->streamTypes($mp3), 'The cover art must not be carried into the cut.');
        $this->assertSame(1, $this->channels($mp3));
        $this->assertTrue($media->audioCheck['passed']);
        $this->assertEqualsWithDelta(37.0 * 48000, $media->audioCheck['observed_samples'], 2 * AudioOutputChecker::MP3_FRAME_SAMPLES + 2);
    }

    #[Test]
    public function a_span_across_a_recording_join_is_treated_as_two_parts(): void
    {
        $map = new ServiceSourceMap([
            ['ordinal' => 1, 'source_key' => 'a', 'sha256' => hash('sha256', 'a'), 'bytes' => 1, 'decoded_samples' => 20 * 1000, 'source_sample_rate' => 1000, 'axis_start_sample' => 0, 'axis_end_sample' => 20 * 1000],
            ['ordinal' => 2, 'source_key' => 'b', 'sha256' => hash('sha256', 'b'), 'bytes' => 1, 'decoded_samples' => 26 * 1000, 'source_sample_rate' => 1000, 'axis_start_sample' => 20 * 1000, 'axis_end_sample' => 46 * 1000],
        ], 1000, 1, 46 * 1000, null, null);

        $media = $this->service->extractMedia($this->recording(), [self::SERMON], AudioProfile::Speech, withPublicAudio: true, withVideo: false, sourceMap: $map);

        $this->assertCount(2, $media->audio['parts']);
        $this->assertEqualsWithDelta(4.0, $media->audio['parts'][0]['duration'], 0.001);
        $this->assertEqualsWithDelta(19.0, $media->audio['parts'][1]['duration'], 0.001);
        $this->assertEqualsWithDelta(23.0 * 48000, $media->audioCheck['observed_samples'], 2 * AudioOutputChecker::MP3_FRAME_SAMPLES + 2);
    }

    #[Test]
    public function an_audio_only_cut_must_produce_its_mp3(): void
    {
        $this->expectException(VideoProcessingException::class);

        $this->service->extractMedia($this->recording(), [self::SERMON], AudioProfile::Speech, withVideo: false);
    }

    #[Test]
    public function a_cut_short_of_its_spans_fails_the_sample_check(): void
    {
        $path = $this->sourceDirectory.'/short-'.getmypid().'.mp3';
        (new Process(['/usr/bin/ffmpeg', '-v', 'error', '-y', '-f', 'lavfi', '-i', 'sine=frequency=440:duration=9:sample_rate=48000', '-ac', '1', '-c:a', 'libmp3lame', $path]))->mustRun();

        try {
            app(AudioOutputChecker::class)->check($path, [['start_time' => 0.0, 'end_time' => 10.0]], 48000);
            $this->fail('A cut a second short passed its sample check.');
        } catch (VideoProcessingException $exception) {
            $this->assertStringContainsString('samples', $exception->getMessage());
        } finally {
            @unlink($path);
        }

        $this->assertSame(480000, app(AudioOutputChecker::class)->check($this->sine(10.0), [['start_time' => 0.0, 'end_time' => 10.0]], 48000)['expected_samples']);
    }

    private function sine(float $seconds): string
    {
        $path = $this->sourceDirectory.'/sine-'.$seconds.'.mp3';

        if (! is_file($path)) {
            (new Process(['/usr/bin/ffmpeg', '-v', 'error', '-y', '-f', 'lavfi', '-i', "sine=frequency=440:duration={$seconds}:sample_rate=48000", '-ac', '1', '-c:a', 'libmp3lame', $path]))->mustRun();
        }

        return $path;
    }

    private function recording(): string
    {
        $path = "{$this->sourceDirectory}/reading-and-sermon-with-cover.mp3";

        if (is_file($path)) {
            return $path;
        }

        $partial = $path.'.part-'.getmypid().'.mp3';
        $cover = $this->sourceDirectory.'/cover-'.getmypid().'.png';
        $level = 'if(lt(t\\,15)\\,0.004\\,if(lt(t\\,40)\\,0.05\\,0))';
        $syllables = '(0.55+0.45*sin(2*PI*3.3*t))';

        (new Process(['/usr/bin/ffmpeg', '-v', 'error', '-y', '-f', 'lavfi', '-i', 'color=c=blue:s=32x32:d=1', '-frames:v', '1', $cover]))->mustRun();
        (new Process([
            '/usr/bin/ffmpeg', '-v', 'error', '-y',
            '-f', 'lavfi', '-i', "aevalsrc={$level}*{$syllables}*(sin(2*PI*220*t)+0.5*sin(2*PI*660*t)):s=44100:d=46",
            '-i', $cover,
            '-map', '0:a', '-map', '1:v', '-c:a', 'libmp3lame', '-b:a', '128k', '-c:v', 'png',
            '-disposition:v', 'attached_pic', '-id3v2_version', '3',
            $partial,
        ]))->setTimeout(180)->mustRun();
        unlink($cover);
        rename($partial, $path);

        return $path;
    }

    /** @return list<string> */
    private function streamTypes(string $path): array
    {
        $process = new Process(['/usr/bin/ffprobe', '-v', 'error', '-show_entries', 'stream=codec_type', '-of', 'csv=p=0', $path]);
        $process->mustRun();

        return array_values(array_filter(array_map('trim', explode("\n", $process->getOutput()))));
    }

    private function channels(string $path): int
    {
        $process = new Process(['/usr/bin/ffprobe', '-v', 'error', '-show_entries', 'stream=channels', '-of', 'csv=p=0', $path]);
        $process->mustRun();

        return (int) trim($process->getOutput());
    }
}
