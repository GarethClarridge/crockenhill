<?php

declare(strict_types=1);

namespace Tests\Integration\Actions;

use App\Actions\TrimPlannedSermon;
use App\Models\MediaProcessingLog;
use App\Services\ChurchService\OutputEdgeWordTimings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class TrimPlannedSermonTest extends TestCase
{
    use RefreshDatabase;

    /** Speech from 113 s to 500 s, but for quiet between two parts at 300–330 s; digital padding from 500 s. */
    private const array PARTS = [['start_time' => 100.0, 'end_time' => 300.0], ['start_time' => 300.0, 'end_time' => 520.0]];

    #[Test]
    public function the_ending_leaves_the_padding_and_the_opening_moves_up_to_the_voice(): void
    {
        $trimmed = app(TrimPlannedSermon::class)($this->recording(), self::PARTS, null, withVideo: true);

        $this->assertEqualsWithDelta(112.0, $trimmed['segments'][0]['start_time'], 0.15);
        $this->assertEqualsWithDelta(500.0, $trimmed['segments'][1]['end_time'], 1.1);
        $this->assertNull($trimmed['audio_segments'], 'the MP3 is cut with the video');
    }

    #[Test]
    public function a_picture_keeps_the_seam_whole_and_sound_alone_starts_the_later_part_at_its_voice(): void
    {
        $log = $this->recording();

        $video = app(TrimPlannedSermon::class)($log, self::PARTS, null, withVideo: true);
        $sound = app(TrimPlannedSermon::class)($log, self::PARTS, null, withVideo: false);

        $this->assertSame([300.0, 300.0], [$video['segments'][0]['end_time'], $video['segments'][1]['start_time']]);
        $this->assertSame(300.0, $sound['segments'][0]['end_time']);
        $this->assertEqualsWithDelta(329.0, $sound['segments'][1]['start_time'], 0.15);
    }

    /** An MP3 edge that was the video's follows it (review finding 5, 2026-11-23); one the join split placed stays. */
    #[Test]
    public function the_mp3_follows_the_edges_the_trims_moved_and_keeps_the_ones_its_split_placed(): void
    {
        $split = [['start_time' => 100.0, 'end_time' => 299.0], ['start_time' => 328.0, 'end_time' => 520.0]];

        $trimmed = app(TrimPlannedSermon::class)($this->recording(), self::PARTS, $split, withVideo: true);

        $this->assertSame([299.0, 328.0], [$trimmed['audio_segments'][0]['end_time'], $trimmed['audio_segments'][1]['start_time']]);
        $this->assertSame($trimmed['segments'][0]['start_time'], $trimmed['audio_segments'][0]['start_time']);
        $this->assertSame($trimmed['segments'][1]['end_time'], $trimmed['audio_segments'][1]['end_time']);
        $this->assertNotSame(100.0, $trimmed['audio_segments'][0]['start_time']);
    }

    #[Test]
    public function an_mp3_that_is_not_the_video_less_a_gap_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        app(TrimPlannedSermon::class)($this->recording(), self::PARTS, [self::PARTS[0]], withVideo: true);
    }

    /**
     * #1564 part 3: speech nobody could transcribe is never trimmed as quiet, in the first part or a later one. The ending
     * still leaves the digital padding: past the last sound there is nothing to keep.
     */
    #[Test]
    public function speech_nobody_could_transcribe_is_not_trimmed_as_quiet_but_padding_still_goes(): void
    {
        $unresolved = [['interval' => [102.0, 111.0], 'section_id' => 1], ['interval' => [310.0, 325.0], 'section_id' => 2], ['interval' => [490.0, 505.0], 'section_id' => 3]];

        $trimmed = app(TrimPlannedSermon::class)($this->recording(), self::PARTS, null, withVideo: false, unresolved: $unresolved);

        $this->assertSame([100.0, 300.0], array_column($trimmed['segments'], 'start_time'));
        $this->assertEqualsWithDelta(500.0, $trimmed['segments'][1]['end_time'], 1.1);
    }

    #[Test]
    public function a_run_with_no_level_log_is_cut_as_planned(): void
    {
        $log = MediaProcessingLog::factory()->livestream()->create(['rms_log_path' => null]);

        $this->assertSame(['segments' => self::PARTS, 'audio_segments' => null], app(TrimPlannedSermon::class)($log, self::PARTS, null, withVideo: true));
    }

    private function recording(): MediaProcessingLog
    {
        Storage::fake('local');
        config(['media-processing.storage.temp_disk' => 'local']);
        $lines = [];

        for ($frame = 0; $frame < 6000; $frame++) {
            $time = round($frame * 0.1, 4);
            $lines[] = "frame:{$frame} pts:{$frame} pts_time:{$time}";
            $lines[] = 'lavfi.astats.Overall.RMS_level='.match (true) {
                $time >= 500.0 => '-inf',
                $time < 113.0, $time >= 300.0 && $time < 330.0 => '-46.0',
                default => '-26.0',
            };
        }

        Storage::disk('local')->put('temp/rms.log', implode("\n", $lines));
        $this->mock(OutputEdgeWordTimings::class, fn ($mock) => $mock->shouldReceive('cues')
            ->andReturn([['start' => 490.0, 'end' => 499.0, 'text' => 'And all God\'s people said, Amen.']]));

        return MediaProcessingLog::factory()->livestream()->create(['rms_log_path' => 'temp/rms.log', 'duration' => 600.0]);
    }
}
