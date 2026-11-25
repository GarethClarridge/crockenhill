<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Media;

use App\Exceptions\DenoiserUnavailableException;
use App\Services\Media\Audio\DeepFilterDenoiser;
use Illuminate\Support\Facades\Config;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * The real binary arrives with B21; these stand-ins behave as it does at its
 * interface (`-D -o <dir> <wav>` writes `<dir>/<name>`).
 */
class DeepFilterDenoiserTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();

        Config::set('media-processing.ffmpeg.ffmpeg_path', '/usr/bin/ffmpeg');
        $this->directory = sys_get_temp_dir().'/deep-filter-'.uniqid();
        mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        (new Process(['rm', '-rf', $this->directory]))->run();

        parent::tearDown();
    }

    #[Test]
    public function the_denoised_part_is_returned_when_it_keeps_every_sample(): void
    {
        $this->standIn('mkdir -p "$3"; cp "$4" "$3/$(basename "$4")"');

        $output = app(DeepFilterDenoiser::class)->denoise($this->part(), $this->directory);

        $this->assertFileExists($output);
        $this->assertSame(48000 * 2, app(DeepFilterDenoiser::class)->sampleCount($output));
    }

    /** Review finding 12c: a 90-minute part is ~494 MiB of PCM; counting it must not hold it in PHP. */
    #[Test]
    public function counting_samples_does_not_hold_the_decoded_part_in_memory(): void
    {
        $path = $this->directory.'/long.wav';
        (new Process(['/usr/bin/ffmpeg', '-v', 'error', '-y', '-f', 'lavfi', '-i', 'anullsrc=r=48000:cl=mono', '-t', '300', '-c:a', 'pcm_s16le', $path]))->mustRun();
        gc_collect_cycles();
        $before = memory_get_usage();
        $peakBefore = memory_get_peak_usage();

        $count = app(DeepFilterDenoiser::class)->sampleCount($path);

        $this->assertSame(48000 * 300, $count);
        $this->assertLessThan(8 * 1024 * 1024, max(memory_get_peak_usage() - $peakBefore, memory_get_usage() - $before), 'the whole decoded part (28.8 MB) was held');
    }

    #[Test]
    public function the_hops_the_model_drops_at_the_end_come_from_its_padding_and_the_part_keeps_its_length(): void
    {
        // As the release does with -D: the start aligned, three 480-sample hops missing at the end.
        $this->standIn('mkdir -p "$3"; n=$(/usr/bin/ffprobe -v error -show_entries stream=duration_ts -of csv=p=0 "$4"); /usr/bin/ffmpeg -v error -y -i "$4" -af "atrim=end_sample=$((n - 1440))" "$3/$(basename "$4")"');

        $output = app(DeepFilterDenoiser::class)->denoise($this->part(), $this->directory);

        $this->assertSame(96000, app(DeepFilterDenoiser::class)->sampleCount($output));
    }

    #[Test]
    public function a_part_returned_shorter_than_it_went_in_holds_it(): void
    {
        $this->standIn('mkdir -p "$3"; /usr/bin/ffmpeg -v error -y -i "$4" -t 1.5 "$3/$(basename "$4")"');

        $this->expectException(DenoiserUnavailableException::class);
        $this->expectExceptionMessage('returned less than the part (96000 samples in, 72000 out)');

        app(DeepFilterDenoiser::class)->denoise($this->part(), $this->directory);
    }

    #[Test]
    public function a_crash_holds_the_part(): void
    {
        $this->standIn('echo "model failed" >&2; exit 3');

        $this->expectException(DenoiserUnavailableException::class);
        $this->expectExceptionMessage('deep-filter failed (exit 3): model failed');

        app(DeepFilterDenoiser::class)->denoise($this->part(), $this->directory);
    }

    #[Test]
    public function a_missing_binary_or_a_timeout_holds_the_part(): void
    {
        Config::set('media-processing.speech_treatment.deep_filter.binary', $this->directory.'/absent');

        try {
            app(DeepFilterDenoiser::class)->denoise($this->part(), $this->directory);
            $this->fail('A missing binary did not hold the part.');
        } catch (DenoiserUnavailableException $exception) {
            $this->assertStringContainsString('not installed', $exception->getMessage());
        }

        $this->standIn('sleep 5');
        Config::set('media-processing.speech_treatment.deep_filter.timeout_seconds', 1);

        $this->expectException(DenoiserUnavailableException::class);
        $this->expectExceptionMessage('timed out');

        app(DeepFilterDenoiser::class)->denoise($this->part(), $this->directory);
    }

    private function standIn(string $body): void
    {
        $binary = $this->directory.'/deep-filter';
        file_put_contents($binary, "#!/bin/sh\n{$body}\n");
        chmod($binary, 0755);
        Config::set('media-processing.speech_treatment.deep_filter.binary', $binary);
    }

    private function part(): string
    {
        $path = $this->directory.'/part-1.wav';

        if (! is_file($path)) {
            (new Process(['/usr/bin/ffmpeg', '-v', 'error', '-y', '-f', 'lavfi', '-i', 'sine=frequency=300:sample_rate=48000:duration=2', '-c:a', 'pcm_s16le', $path]))->mustRun();
        }

        return $path;
    }
}
