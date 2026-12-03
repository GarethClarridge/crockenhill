<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Media;

use App\Data\ServiceSourceMap;
use App\Data\ServiceSourcePart;
use App\Services\Media\ServiceSourceAssembler;
use Illuminate\Support\Facades\Config;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class ServiceSourceAssemblerTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();

        Config::set('media-processing.ffmpeg.ffprobe_path', '/usr/bin/ffprobe');
        Config::set('media-processing.ffmpeg.ffmpeg_path', '/usr/bin/ffmpeg');
        $this->directory = sys_get_temp_dir().'/source-assembler-'.uniqid();
        mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->directory.'/*') ?: []);
        rmdir($this->directory);

        parent::tearDown();
    }

    #[Test]
    public function two_sides_are_joined_end_to_end_with_the_join_on_an_exact_sample(): void
    {
        $a = $this->wav('a.wav', 440, 2.0, 8000);
        $b = $this->wav('b.wav', 880, 1.5, 8000);

        $result = app(ServiceSourceAssembler::class)->assemble([
            $this->part(1, 'side-a', $a),
            $this->part(2, 'side-b', $b),
        ], $this->directory.'/working.flac');

        $map = $result['map'];

        $this->assertSame(8000, $map->sampleRate);
        $this->assertSame(16000, $map->parts[0]['decoded_samples']);
        $this->assertSame(16000, $map->parts[1]['axis_start_sample']);
        $this->assertSame(28000, $map->totalSamples);
        $this->assertSame([2.0], $map->joinSeconds());
        $this->assertFileExists($result['working_path']);
        $this->assertSame(hash_file('sha256', $result['working_path']), $map->workingSha256);
        $this->assertSame([], glob($this->directory.'/.assembly-*') ?: []);
    }

    #[Test]
    public function the_order_given_is_the_order_on_the_axis(): void
    {
        $a = $this->wav('a.wav', 440, 2.0, 8000);
        $b = $this->wav('b.wav', 880, 1.0, 8000);

        $map = app(ServiceSourceAssembler::class)->assemble([
            $this->part(1, 'side-b', $b),
            $this->part(2, 'side-a', $a),
        ], $this->directory.'/working.flac')['map'];

        $this->assertSame('side-b', $map->parts[0]['source_key']);
        $this->assertSame([1.0], $map->joinSeconds());
    }

    #[Test]
    public function parts_with_different_rates_are_joined_at_one_declared_rate(): void
    {
        $a = $this->wav('a.wav', 440, 1.0, 22050);
        $b = $this->wav('b.wav', 440, 1.0, 44100);

        $map = app(ServiceSourceAssembler::class)->assemble([
            $this->part(1, 'a', $a),
            $this->part(2, 'b', $b),
        ], $this->directory.'/working.flac')['map'];

        $this->assertSame(48000, $map->sampleRate);
        $this->assertEqualsWithDelta(2.0, $map->durationSeconds(), 0.01);
        $this->assertSame(22050, $map->parts[0]['source_sample_rate']);
    }

    #[Test]
    public function a_part_that_is_not_the_approved_file_stops_the_assembly(): void
    {
        $a = $this->wav('a.wav', 440, 1.0, 8000);
        $b = $this->wav('b.wav', 880, 1.0, 8000);
        $tampered = new ServiceSourcePart(2, 'b', $b, str_repeat('0', 64), (int) filesize($b));

        try {
            app(ServiceSourceAssembler::class)->assemble([$this->part(1, 'a', $a), $tampered], $this->directory.'/working.flac');
            $this->fail('A part with the wrong sha256 was assembled.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('sha256', $exception->getMessage());
        }

        $this->assertFileDoesNotExist($this->directory.'/working.flac');
    }

    #[Test]
    public function a_later_part_that_cannot_be_decoded_leaves_no_shorter_service_behind(): void
    {
        $a = $this->wav('a.wav', 440, 1.0, 8000);
        $broken = $this->directory.'/broken.mp3';
        file_put_contents($broken, 'not a recording');

        $this->expectException(RuntimeException::class);

        try {
            app(ServiceSourceAssembler::class)->assemble([$this->part(1, 'a', $a), $this->part(2, 'b', $broken)], $this->directory.'/working.flac');
        } finally {
            $this->assertFileDoesNotExist($this->directory.'/working.flac');
            $this->assertSame([], glob($this->directory.'/.assembly-*') ?: []);
        }
    }

    #[Test]
    public function an_existing_working_source_is_never_overwritten(): void
    {
        $a = $this->wav('a.wav', 440, 1.0, 8000);
        $b = $this->wav('b.wav', 880, 1.0, 8000);
        file_put_contents($this->directory.'/working.flac', 'kept');

        $this->expectException(RuntimeException::class);

        app(ServiceSourceAssembler::class)->assemble([$this->part(1, 'a', $a), $this->part(2, 'b', $b)], $this->directory.'/working.flac');
    }

    #[Test]
    public function a_long_silence_either_side_of_the_join_is_cut_to_a_short_pause(): void
    {
        $a = $this->wav('a.wav', 440, 2.0, 8000, tailSilence: 6.0);
        $b = $this->wav('b.wav', 880, 1.5, 8000, headSilence: 3.0);

        $map = app(ServiceSourceAssembler::class)->assemble([
            $this->part(1, 'side-a', $a),
            $this->part(2, 'side-b', $b),
        ], $this->directory.'/working.flac')['map'];

        // 2 s of speech, 0.25 s of the 6 s tail, 0.25 s of the 3 s head, 1.5 s of speech.
        $this->assertSame(32000, $map->totalSamples);
        $this->assertSame(64000, $map->parts[0]['decoded_samples']);
        $this->assertSame(18000, $map->parts[0]['axis_end_sample']);
        $this->assertSame(46000, $map->parts[0]['trimmed_tail_samples']);
        $this->assertSame(0, $map->parts[0]['trimmed_head_samples']);
        $this->assertSame(18000, $map->parts[1]['axis_start_sample']);
        $this->assertSame(22000, $map->parts[1]['trimmed_head_samples']);
        $this->assertSame([2.25], $map->joinSeconds());
        $this->assertEqualsWithDelta(4.0, $map->durationSeconds(), 0.001);
        $this->assertSame($map->sha256(), ServiceSourceMap::fromArray($map->toArray())?->sha256());
    }

    #[Test]
    public function a_short_pause_at_the_join_is_left_as_recorded(): void
    {
        $a = $this->wav('a.wav', 440, 2.0, 8000, tailSilence: 0.6);
        $b = $this->wav('b.wav', 880, 1.5, 8000, headSilence: 0.5);

        $map = app(ServiceSourceAssembler::class)->assemble([
            $this->part(1, 'side-a', $a),
            $this->part(2, 'side-b', $b),
        ], $this->directory.'/working.flac')['map'];

        $this->assertSame(0, $map->parts[0]['trimmed_tail_samples']);
        $this->assertSame(0, $map->parts[1]['trimmed_head_samples']);
        $this->assertEqualsWithDelta(4.6, $map->durationSeconds(), 0.001);
    }

    #[Test]
    public function a_part_that_is_all_silence_is_never_trimmed_away(): void
    {
        $a = $this->wav('a.wav', 440, 2.0, 8000);
        $silent = $this->directory.'/silent.wav';
        (new Process(['/usr/bin/ffmpeg', '-v', 'error', '-y', '-f', 'lavfi', '-i', 'anullsrc=r=8000:cl=mono', '-t', '4', '-c:a', 'pcm_s16le', $silent]))->mustRun();

        $map = app(ServiceSourceAssembler::class)->assemble([
            $this->part(1, 'side-a', $a),
            $this->part(2, 'side-b', $silent),
        ], $this->directory.'/working.flac')['map'];

        $this->assertSame(0, $map->parts[1]['trimmed_head_samples']);
        $this->assertEqualsWithDelta(6.0, $map->durationSeconds(), 0.001);
    }

    private function part(int $ordinal, string $key, string $path): ServiceSourcePart
    {
        return new ServiceSourcePart($ordinal, $key, $path, (string) hash_file('sha256', $path), (int) filesize($path));
    }

    private function wav(string $name, int $frequency, float $seconds, int $rate, float $headSilence = 0.0, float $tailSilence = 0.0): string
    {
        $path = $this->directory.'/'.$name;
        $filters = array_filter([
            $headSilence > 0 ? sprintf('adelay=%d:all=1', (int) round($headSilence * 1000)) : null,
            $tailSilence > 0 ? sprintf('apad=pad_dur=%s', $tailSilence) : null,
        ]);
        (new Process([
            '/usr/bin/ffmpeg', '-v', 'error', '-y', '-f', 'lavfi',
            '-i', "sine=frequency={$frequency}:duration={$seconds}:sample_rate={$rate}",
            ...($filters === [] ? [] : ['-af', implode(',', $filters)]),
            '-c:a', 'pcm_s16le', $path,
        ]))->mustRun();

        return $path;
    }
}
