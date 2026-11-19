<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Media;

use App\Services\Media\Audio\MainsHumScan;
use Illuminate\Support\Facades\Config;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class MainsHumScanTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();

        Config::set('media-processing.ffmpeg.ffmpeg_path', '/usr/bin/ffmpeg');
        $this->directory = sys_get_temp_dir().'/hum-scan-'.uniqid();
        mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->directory.'/*') ?: []);
        rmdir($this->directory);

        parent::tearDown();
    }

    #[Test]
    public function noise_alone_shows_no_hum_and_gets_no_notch(): void
    {
        $scan = app(MainsHumScan::class)->scan($this->recording('noise.wav', null), 0, 40);

        $this->assertSame([50.0, 100.0, 150.0, 200.0], array_column($scan['harmonics'], 'nominal_hz'));
        $this->assertLessThan(12.0, max(array_column($scan['harmonics'], 'prominence_db')));
        $this->assertSame([], MainsHumScan::notchFilters($scan, 15.0));
    }

    #[Test]
    public function a_mains_tone_stands_out_and_is_notched_where_it_was_found(): void
    {
        $scan = app(MainsHumScan::class)->scan($this->recording('hum.wav', 50.0), 0, 40);

        $this->assertGreaterThan(20.0, $scan['harmonics'][0]['prominence_db']);
        $this->assertEqualsWithDelta(50.0, $scan['harmonics'][0]['found_hz'], 0.1);
        $this->assertLessThan(12.0, $scan['harmonics'][1]['prominence_db']);
        $filters = MainsHumScan::notchFilters($scan, 15.0);
        $this->assertCount(1, $filters);
        $this->assertMatchesRegularExpression('/\Abandreject=f=(49\.9\d|50\.0\d):width_type=q:w=30\z/', $filters[0]);
    }

    #[Test]
    public function a_tape_played_off_speed_still_has_its_hum_found_and_notched_away(): void
    {
        $path = $this->recording('off-speed.wav', 50.8);
        $scan = app(MainsHumScan::class)->scan($path, 0, 40);

        $this->assertEqualsWithDelta(50.8, $scan['harmonics'][0]['found_hz'], 0.1);
        $filters = MainsHumScan::notchFilters($scan, 15.0);
        $this->assertCount(1, $filters);

        $notched = $this->directory.'/notched.wav';
        (new Process(['/usr/bin/ffmpeg', '-v', 'error', '-y', '-i', $path, '-af', implode(',', $filters), $notched]))->mustRun();
        $this->assertLessThan(15.0, app(MainsHumScan::class)->scan($notched, 0, 40)['harmonics'][0]['prominence_db']);
    }

    #[Test]
    public function a_long_part_is_averaged_over_several_segments_and_a_short_one_over_one(): void
    {
        $path = $this->recording('long.wav', 50.0, 120);

        $this->assertSame(3, app(MainsHumScan::class)->scan($path, 0, 120)['segments']);
        $this->assertSame(1, app(MainsHumScan::class)->scan($path, 10, 20)['segments']);
    }

    /**
     * Review finding 7: the whole 2 kHz decode as a PHP array exhausted the 512 MiB worker limit
     * on a 70-minute part. Only the sampled segments are held now, whatever the part's length.
     */
    #[Test]
    public function a_seventy_five_minute_part_is_scanned_in_a_small_fraction_of_the_worker_limit(): void
    {
        $path = $this->directory.'/long-part.wav';
        (new Process(['/usr/bin/ffmpeg', '-v', 'error', '-y', '-f', 'lavfi',
            '-i', 'anoisesrc=color=pink:amplitude=0.2:sample_rate=2000:duration=4500:seed=7', $path]))->setTimeout(300)->mustRun();
        $baseline = memory_get_usage();
        memory_reset_peak_usage();

        $scan = app(MainsHumScan::class)->scan($path, 0, 4500);

        $this->assertSame(8, $scan['segments']);
        $this->assertEqualsWithDelta(4500.0, $scan['seconds'], 1.0);
        $this->assertLessThan(64 * 1024 * 1024, memory_get_peak_usage() - $baseline, 'The scan holds segments, not the whole part.');
    }

    private function recording(string $name, ?float $humHz, int $seconds = 40): string
    {
        $path = $this->directory.'/'.$name;
        $noise = "anoisesrc=color=pink:amplitude=0.2:sample_rate=16000:duration={$seconds}:seed=7";
        $command = $humHz === null
            ? ['/usr/bin/ffmpeg', '-v', 'error', '-y', '-f', 'lavfi', '-i', $noise, $path]
            : ['/usr/bin/ffmpeg', '-v', 'error', '-y', '-f', 'lavfi', '-i', $noise,
                '-f', 'lavfi', '-i', "sine=frequency={$humHz}:sample_rate=16000:duration={$seconds}",
                '-filter_complex', '[1:a]volume=0.1[h];[0:a][h]amix=inputs=2:normalize=0', $path];
        (new Process($command))->mustRun();

        return $path;
    }
}
