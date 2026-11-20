<?php

declare(strict_types=1);

namespace Tests\Integration\Actions;

use App\Actions\TrimSermonLeadingQuiet;
use App\Models\MediaProcessingLog;
use App\Services\ChurchService\OutputEdgeWordTimings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class TrimSermonLeadingQuietTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function a_cut_that_opens_on_many_quiet_seconds_starts_a_second_before_the_voice(): void
    {
        $log = $this->recording(quietUntil: 1513.0, cues: [['start' => 1505.76, 'end' => 1518.82, 'text' => "I'm going to turn you to Matthew's Gospel, the birth of"]]);

        $start = app(TrimSermonLeadingQuiet::class)($log, [['start_time' => 1504.91, 'end_time' => 1700.0]]);

        $this->assertEqualsWithDelta(1512.0, $start, 0.15);
        $audit = $log->fresh()->processing_metadata->toArray()['leading_quiet'];
        $this->assertSame('trimmed', $audit['decision']);
        $this->assertEqualsWithDelta(1504.91, $audit['original_start'], 0.001);
        $this->assertGreaterThan(7.0, $audit['lead_seconds']);
    }

    #[Test]
    public function a_short_quiet_opening_is_left_as_planned(): void
    {
        $log = $this->recording(quietUntil: 1507.0, cues: []);

        $this->assertNull(app(TrimSermonLeadingQuiet::class)($log, [['start_time' => 1505.0, 'end_time' => 1700.0]]));
        $this->assertSame('none', $log->fresh()->processing_metadata->toArray()['leading_quiet']['decision']);
    }

    #[Test]
    public function words_the_transcript_places_wholly_inside_the_quiet_stretch_are_never_trimmed_away(): void
    {
        $log = $this->recording(quietUntil: 1513.0, cues: [['start' => 1506.0, 'end' => 1509.0, 'text' => 'Please turn to Matthew']]);

        $this->assertNull(app(TrimSermonLeadingQuiet::class)($log, [['start_time' => 1505.0, 'end_time' => 1700.0]]));
        $this->assertSame('words_in_quiet', $log->fresh()->processing_metadata->toArray()['leading_quiet']['decision']);
    }

    #[Test]
    public function a_run_with_no_level_log_is_left_as_planned(): void
    {
        $log = MediaProcessingLog::factory()->audio()->create(['rms_log_path' => null]);

        $this->assertNull(app(TrimSermonLeadingQuiet::class)($log, [['start_time' => 0.0, 'end_time' => 100.0]]));
        $this->assertArrayNotHasKey('leading_quiet', $log->fresh()->processing_metadata?->toArray() ?? []);
    }

    /**
     * A recording of loud speech from `$quietUntil`, and hiss 20 dB lower before it, logged every 0.1 s.
     *
     * @param  list<array{start: float, end: float, text: string}>  $cues
     */
    private function recording(float $quietUntil, array $cues): MediaProcessingLog
    {
        Storage::fake('local');
        config(['media-processing.storage.temp_disk' => 'local']);
        $lines = [];

        for ($frame = 0; $frame * 0.1 < 2000.0; $frame++) {
            $time = round($frame * 0.1, 4);
            $lines[] = "frame:{$frame} pts:{$frame} pts_time:{$time}";
            $lines[] = 'lavfi.astats.Overall.RMS_level='.($time < $quietUntil ? '-46.0' : '-26.0');
        }

        Storage::disk('local')->put('temp/rms.log', implode("\n", $lines));
        $this->mock(OutputEdgeWordTimings::class, fn ($mock) => $mock->shouldReceive('cues')->andReturn($cues));

        return MediaProcessingLog::factory()->audio()->create(['rms_log_path' => 'temp/rms.log']);
    }
}
