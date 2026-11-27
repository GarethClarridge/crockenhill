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
