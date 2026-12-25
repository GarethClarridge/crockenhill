<?php

declare(strict_types=1);

namespace Tests\Integration\Services;

use App\Services\Media\Audio\AudioCompressionService;
use App\Services\Processing\StorageAdapterHelper;
use FFMpeg\FFMpeg;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * The service MP3 times every word, and the cut is made on the video's own clock. Run 1332's recording (14 March 2021) loses
 * 4.8 s at 49:53; its MP3 closed the hole, so each later word was timed 4.8 s early and the sermon stopped before its closing
 * prayer. A service joined from several files loses a little at each join: 942's words ended 0.36 s early.
 */
class ExtractedAudioKeepsTheRecordingsTimeTest extends TestCase
{
    private string $source;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Config::set('media-processing.ffmpeg.ffmpeg_path', '/usr/bin/ffmpeg');
        Config::set('media-processing.ffmpeg.ffprobe_path', '/usr/bin/ffprobe');
        Config::set('media-processing.storage.temp_disk', 'local');
        Config::set('media-processing.storage.sermon_disk', 'local');
        $this->source = sys_get_temp_dir().'/recording-'.uniqid().'.mkv';
    }

    protected function tearDown(): void
    {
        @unlink($this->source);

        parent::tearDown();
    }

    /** @param  list<array{0: float, 1: float}>  $holes  Where the recording holds no sound at all, not even silence */
    #[Test]
    #[TestWith([[]], 'a whole recording')]
    #[TestWith([[[4.0, 7.0]]], 'one long hole')]
    #[TestWith([[[2.0, 2.08], [3.0, 3.08], [4.0, 4.08], [5.0, 5.08], [6.0, 6.08]]], 'a little lost at each of five joins')]
    public function a_sound_is_heard_when_the_recording_has_it(array $holes): void
    {
        $this->recordingWithATone(at: 9.0, holes: $holes);

        // The app leaves FFmpeg out under test, so the service is given a real one.
        $helper = $this->getStubBuilder(StorageAdapterHelper::class)->disableOriginalConstructor()->onlyMethods(['createFFMpeg'])->getStub();
        $helper->method('createFFMpeg')->willReturn(FFMpeg::create(['ffmpeg.binaries' => '/usr/bin/ffmpeg', 'ffprobe.binaries' => '/usr/bin/ffprobe', 'timeout' => 60]));

        $audio = (new AudioCompressionService($helper))->extractOptimizedAudio($this->source, (object) ['startTime' => 0.0, 'endTime' => 12.0], 'service.mp3');

        $this->assertEqualsWithDelta(9.0, $this->toneStartsAt($audio['full_path']), 0.06);
    }

    /** @param  list<array{0: float, 1: float}>  $holes */
    private function recordingWithATone(float $at, array $holes): void
    {
        $missing = $holes === [] ? '0' : implode('+', array_map(static fn (array $hole): string => "between(t,{$hole[0]},{$hole[1]})", $holes));
        $this->ffmpeg(['-y', '-f', 'lavfi', '-i', 'color=c=black:s=160x120:r=10:d=12',
            '-f', 'lavfi', '-i', "aevalsrc='0.5*sin(2*PI*440*t)*between(t,{$at},{$at}+0.5)':s=48000:d=12:n=480",
            '-af', "aselect='not({$missing})'", '-c:v', 'libx264', '-c:a', 'pcm_s16le', $this->source]);
    }

    private function toneStartsAt(string $path): float
    {
        $log = $this->ffmpeg(['-i', $path, '-af', 'silencedetect=n=-20dB:d=0.3', '-f', 'null', '-']);
        $this->assertSame(1, preg_match('/silence_end: ([\d.]+)/', $log, $match), $log);

        return (float) $match[1];
    }

    /** @param  list<string>  $arguments */
    private function ffmpeg(array $arguments): string
    {
        $process = new Process(['/usr/bin/ffmpeg', '-hide_banner', ...$arguments]);
        $process->mustRun();

        return $process->getErrorOutput();
    }
}
