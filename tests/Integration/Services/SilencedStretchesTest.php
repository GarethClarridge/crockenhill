<?php

declare(strict_types=1);

namespace Tests\Integration\Services;

use App\Services\Media\Audio\SilencedStretches;
use Illuminate\Support\Facades\Config;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class SilencedStretchesTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();

        Config::set('media-processing.ffmpeg.ffmpeg_path', '/usr/bin/ffmpeg');
        $this->directory = sys_get_temp_dir().'/silenced-'.uniqid();
        mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        (new Process(['rm', '-rf', $this->directory]))->run();

        parent::tearDown();
    }

    #[Test]
    public function a_stretch_is_drawn_in_to_where_the_loss_begins_and_ends(): void
    {
        $this->assertEquals([['start' => 8.0, 'end' => 15.0]], $this->find('volume=0.3', "volume=0.3,volume=0:enable='between(t,8,15)'"));
    }

    #[Test]
    public function sound_the_model_only_lowers_is_not_silenced(): void
    {
        $this->assertSame([], $this->find('volume=0.3', 'volume=0.06'));
    }

    /** Sermon 1334: a fifth of a second was found in a quiet stretch, and a transcriber invented words for it. */
    #[Test]
    public function a_brief_noise_in_a_quiet_stretch_is_not_a_silenced_voice(): void
    {
        $this->assertSame([], $this->find("volume='if(between(t,10,11),0.3,0)':eval=frame", 'volume=0'));
    }

    /** The Christmas talks (runs 1195 and 1293): background that came and went around each short answer was distracting. */
    #[Test]
    public function stretches_close_together_are_put_back_as_one_with_slow_fades_outside_them(): void
    {
        $tone = $this->directory.'/tone.wav';
        $silence = $this->directory.'/silence.wav';
        (new Process(['/usr/bin/ffmpeg', '-v', 'error', '-y', '-f', 'lavfi', '-i', 'sine=frequency=220:sample_rate=48000:duration=40', '-c:a', 'pcm_f32le', $tone]))->mustRun();
        (new Process(['/usr/bin/ffmpeg', '-v', 'error', '-y', '-i', $tone, '-af', 'volume=0', '-c:a', 'pcm_f32le', $silence]))->mustRun();

        $output = app(SilencedStretches::class)->putBack($tone, $silence, [
            ['start' => 8.0, 'end' => 13.0], ['start' => 16.0, 'end' => 21.0], ['start' => 32.0, 'end' => 37.0],
        ], $this->directory.'/output.wav');

        $full = $this->level($tone, 8.0, 1.0);
        $this->assertEqualsWithDelta($full, $this->level($output, 8.1, 0.5), 0.5);
        $this->assertEqualsWithDelta($full, $this->level($output, 14.0, 1.0), 0.5);
        $this->assertEqualsWithDelta($full, $this->level($output, 20.4, 0.5), 0.5);
        $this->assertLessThan($full - 3.0, $this->level($output, 7.0, 0.5));
        $this->assertGreaterThan($full - 40.0, $this->level($output, 7.0, 0.5));
        $this->assertLessThan(-80.0, $this->level($output, 25.0, 4.0));
    }

    private function level(string $path, float $start, float $length): float
    {
        $process = new Process(['/usr/bin/ffmpeg', '-hide_banner', '-ss', (string) $start, '-t', (string) $length, '-i', $path, '-af', 'volumedetect', '-f', 'null', '-']);
        $process->mustRun();
        preg_match('/mean_volume: (-?[\d.]+) dB/', $process->getErrorOutput(), $match);

        return (float) ($match[1] ?? -999.0);
    }

    /**
     * @return list<array{start: float, end: float}>
     */
    private function find(string $original, string $treated): array
    {
        foreach (['original' => $original, 'treated' => $treated] as $name => $filter) {
            (new Process(['/usr/bin/ffmpeg', '-v', 'error', '-y', '-f', 'lavfi', '-i', 'sine=frequency=220:sample_rate=48000:duration=30',
                '-af', 'asetnsamples=n=480,'.$filter, '-c:a', 'pcm_f32le', $this->directory."/{$name}.wav"]))->mustRun();
        }

        return app(SilencedStretches::class)->find($this->directory.'/original.wav', $this->directory.'/treated.wav', 20.0, 5.0);
    }
}
