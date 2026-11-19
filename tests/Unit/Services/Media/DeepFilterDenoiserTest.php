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
        $this->standIn('cp "$4" "$3/$(basename "$4")"');

        $output = app(DeepFilterDenoiser::class)->denoise($this->part(), $this->directory);

        $this->assertFileExists($output);
        $this->assertSame(48000 * 2, app(DeepFilterDenoiser::class)->sampleCount($output));
    }

    #[Test]
    public function a_changed_length_holds_the_part(): void
    {
        $this->standIn('/usr/bin/ffmpeg -v error -y -i "$4" -t 1.5 "$3/$(basename "$4")"');

        $this->expectException(DenoiserUnavailableException::class);
        $this->expectExceptionMessage("changed the part's length (96000 samples in, 72000 out)");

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
