<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Media\Audio;

use App\Services\Media\Audio\LoudnessEnvelope;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class LoudnessEnvelopeTest extends TestCase
{
    #[Test]
    public function it_measures_one_byte_per_hundred_milliseconds_that_follows_the_loudness(): void
    {
        $path = $this->wave([[1.0, 12000], [1.0, 0], [1.0, 1500]]);

        try {
            $envelope = (new LoudnessEnvelope)->fromFile($path);
        } finally {
            @unlink($path);
        }

        $this->assertNotNull($envelope);
        $this->assertEqualsWithDelta(30, strlen($envelope), 2);

        $loud = ord($envelope[5]);
        $silent = ord($envelope[15]);
        $quiet = ord($envelope[25]);

        $this->assertSame(0, $silent, 'Silence is the floor.');
        $this->assertGreaterThan($quiet, $loud);
        $this->assertGreaterThan($silent, $quiet);
    }

    #[Test]
    public function it_returns_null_for_a_file_ffmpeg_cannot_read(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'loud');
        file_put_contents($path, 'not audio');

        try {
            $this->assertNull((new LoudnessEnvelope)->fromFile($path));
        } finally {
            @unlink($path);
        }
    }

    #[Test]
    public function it_reads_a_span_of_a_run_rms_log_as_one_power_averaged_byte_per_hundred_milliseconds(): void
    {
        // Frames every 25 ms: 0.0-0.1 s at -20 dB, 0.1-0.2 s two at -20 and two at -inf, 0.2-0.3 s at -40 dB.
        $levels = ['-20', '-20', '-20', '-20', '-20', '-20', '-inf', '-inf', '-40', '-40', '-40', '-40'];
        $log = '';
        foreach ($levels as $i => $level) {
            $log .= sprintf("frame:%d    pts:%d       pts_time:%s\nlavfi.astats.Overall.RMS_level=%s\n", $i, $i * 200, $i * 0.025, $level);
        }

        $envelope = (new LoudnessEnvelope)->fromRmsLog($log, 0.0, 0.3);

        $this->assertSame(3, strlen($envelope));
        $this->assertSame((int) round(70 * 2.8), ord($envelope[0]));
        // Half the power of -20 dB is -23.01 dB.
        $this->assertSame((int) round((-23.0103 + 90) * 2.8), ord($envelope[1]));
        $this->assertSame((int) round(50 * 2.8), ord($envelope[2]));
    }

    #[Test]
    public function it_reads_only_the_span_asked_for_and_floors_a_window_with_no_frames(): void
    {
        $log = "frame:0 pts:0 pts_time:10.0\nlavfi.astats.Overall.RMS_level=-30\n"
            ."frame:1 pts:1 pts_time:10.05\nlavfi.astats.Overall.RMS_level=-30\n"
            ."frame:2 pts:2 pts_time:10.25\nlavfi.astats.Overall.RMS_level=-10\n"
            ."frame:3 pts:3 pts_time:10.45\nlavfi.astats.Overall.RMS_level=-10\n";

        $envelope = (new LoudnessEnvelope)->fromRmsLog($log, 10.0, 10.3);

        $this->assertSame(3, strlen($envelope));
        $this->assertSame((int) round(60 * 2.8), ord($envelope[0]));
        $this->assertSame(0, ord($envelope[1]), 'A window with no frame is the floor.');
        $this->assertSame((int) round(80 * 2.8), ord($envelope[2]));
    }

    /**
     * A 4 kHz mono WAV of sine stretches: [seconds, amplitude].
     *
     * @param  list<array{0: float, 1: int}>  $stretches
     */
    private function wave(array $stretches): string
    {
        $samples = '';

        foreach ($stretches as [$seconds, $amplitude]) {
            for ($i = 0, $n = (int) ($seconds * 4000); $i < $n; $i++) {
                $samples .= pack('v', (int) round($amplitude * sin(2 * M_PI * 440 * $i / 4000)) & 0xFFFF);
            }
        }

        $header = 'RIFF'.pack('V', 36 + strlen($samples)).'WAVEfmt '.pack('VvvVVvv', 16, 1, 1, 4000, 8000, 2, 16).'data'.pack('V', strlen($samples));
        $path = tempnam(sys_get_temp_dir(), 'loud').'.wav';
        file_put_contents($path, $header.$samples);

        return $path;
    }
}
