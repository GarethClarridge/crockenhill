<?php

declare(strict_types=1);

namespace Tests\Unit\Services\ChurchService;

use App\Exceptions\DenoiserUnavailableException;
use App\Services\ChurchService\JoinDenoisedLevels;
use Illuminate\Support\Facades\Config;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Process\Process;
use Tests\TestCase;
use Tests\Unit\Services\Media\DeepFilterDenoiserTest;

/**
 * The real `deep-filter` is stood in for by a copy, as {@see DeepFilterDenoiserTest} does:
 * what is under test is the gain, the high-pass and the frames, and what a failure is read as.
 */
class JoinDenoisedLevelsTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();

        Config::set('media-processing.ffmpeg.ffmpeg_path', '/usr/bin/ffmpeg');
        $this->directory = sys_get_temp_dir().'/join-levels-'.uniqid();
        mkdir($this->directory);
        $binary = $this->directory.'/deep-filter';
        file_put_contents($binary, "#!/bin/sh\nmkdir -p \"\$3\"; cp \"\$4\" \"\$3/\$(basename \"\$4\")\"\n");
        chmod($binary, 0755);
        Config::set('media-processing.speech_treatment.deep_filter.binary', $binary);
    }

    protected function tearDown(): void
    {
        (new Process(['rm', '-rf', $this->directory]))->run();

        parent::tearDown();
    }

    #[Test]
    public function the_levels_follow_the_voice_and_the_digital_silence_between_and_are_timed_from_the_recording(): void
    {
        $levels = app(JoinDenoisedLevels::class)->measure($this->recording(), 1.0, 5.0);

        self::assertEqualsWithDelta(1.0, $levels['start'], JoinDenoisedLevels::FRAME_SECONDS);
        $during = array_values(array_filter($levels['levels'], static fn (array $frame): bool => $frame[0] > 2.2 && $frame[0] < 3.8));
        $voiced = array_values(array_filter($levels['levels'], static fn (array $frame): bool => ($frame[0] > 1.2 && $frame[0] < 1.8) || ($frame[0] > 4.2 && $frame[0] < 4.8)));
        self::assertNotEmpty($during);
        self::assertNotEmpty($voiced);
        foreach ($during as $frame) {
            self::assertLessThan(-80.0, $frame[1], 'the silence between is quiet');
        }
        foreach ($voiced as $frame) {
            self::assertGreaterThan(-40.0, $frame[1], 'the tone either side is not');
        }
    }

    #[Test]
    public function a_quiet_stretch_is_gained_towards_the_standard_before_it_is_denoised(): void
    {
        $levels = app(JoinDenoisedLevels::class)->measure($this->recording(), 0.0, 6.0);

        self::assertGreaterThan(0.0, $levels['gain_db'], 'a tone at −40 dBFS is lifted');
        self::assertLessThanOrEqual(JoinDenoisedLevels::GAIN_LIMIT_DB, $levels['gain_db']);
        self::assertNotNull($levels['loudness_lufs']);
    }

    #[Test]
    public function a_missing_denoiser_is_a_failure_never_a_stretch_with_no_speech(): void
    {
        Config::set('media-processing.speech_treatment.deep_filter.binary', $this->directory.'/not-installed');

        $this->expectException(DenoiserUnavailableException::class);

        app(JoinDenoisedLevels::class)->measure($this->recording(), 0.0, 6.0);
    }

    private function recording(): string
    {
        $path = $this->directory.'/recording.wav';

        if (! is_file($path)) {
            (new Process(['/usr/bin/ffmpeg', '-v', 'error', '-y',
                '-filter_complex', '[0:a]volume=-40dB[a];[1:a]atrim=0:2[b];[2:a]volume=-40dB[c];[a][b][c]concat=n=3:v=0:a=1',
                '-f', 'lavfi', '-i', 'sine=frequency=300:sample_rate=48000:duration=2',
                '-f', 'lavfi', '-i', 'anullsrc=r=48000:cl=mono',
                '-f', 'lavfi', '-i', 'sine=frequency=300:sample_rate=48000:duration=2',
                '-c:a', 'pcm_s16le', $path]))->mustRun();
        }

        return $path;
    }
}
