<?php

declare(strict_types=1);

namespace Tests\Integration\Actions;

use App\Actions\FlagSermonRunsIntoRecordingEnd;
use App\Models\MediaProcessingLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class FlagSermonRunsIntoRecordingEndTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function a_span_that_runs_into_digital_padding_is_cut_at_the_last_sound(): void
    {
        Storage::fake('local');
        config(['media-processing.storage.temp_disk' => 'local']);
        $lines = [];
        for ($frame = 0; $frame * 0.5 < 2000.0; $frame++) {
            $time = $frame * 0.5;
            $lines[] = "frame:{$frame} pts:{$frame} pts_time:{$time}";
            $lines[] = 'lavfi.astats.Overall.RMS_level='.($time < 1500.0 ? '-24.0' : '-inf');
        }
        Storage::disk('local')->put('temp/rms.log', implode("\n", $lines));
        $log = MediaProcessingLog::factory()->audio()->create(['rms_log_path' => 'temp/rms.log']);

        $cut = app(FlagSermonRunsIntoRecordingEnd::class)($log, [
            ['start_time' => 300.0, 'end_time' => 900.0],
            ['start_time' => 1000.0, 'end_time' => 1800.0],
        ]);

        $this->assertEqualsWithDelta(1500.5, $cut, 0.001);
        $this->assertEqualsWithDelta(1800.0, $log->fresh()->processing_metadata->toArray()['recording_tail']['trimmed_from_seconds'], 0.001);
    }

    #[Test]
    public function a_run_with_no_rms_log_is_left_as_planned(): void
    {
        $log = MediaProcessingLog::factory()->audio()->create(['rms_log_path' => null]);
        $this->assertNull(app(FlagSermonRunsIntoRecordingEnd::class)($log, [['start_time' => 0.0, 'end_time' => 100.0]]));
        $this->assertArrayNotHasKey('recording_tail', $log->fresh()->processing_metadata?->toArray() ?? []);
    }
}
