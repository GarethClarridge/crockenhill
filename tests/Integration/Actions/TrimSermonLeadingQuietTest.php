<?php

declare(strict_types=1);

namespace Tests\Integration\Actions;

use App\Actions\TrimSermonLeadingQuiet;
use App\Models\MediaProcessingLog;
use App\Services\ChurchService\OutputEdgeWordTimings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Support\AudioTimelineFixture;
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
    public function a_later_span_that_opens_on_many_quiet_seconds_also_starts_a_second_before_its_voice(): void
    {
        $log = $this->recording(quietUntil: 0.0, cues: [], quietRanges: [[2682.0, 2708.0]]);

        $starts = app(TrimSermonLeadingQuiet::class)->forSpans($log, [
            ['start_time' => 1515.7, 'end_time' => 1602.2],
            ['start_time' => 2682.67, 'end_time' => 3472.6],
        ]);

        $this->assertSame([1], array_keys($starts));
        $this->assertEqualsWithDelta(2707.0, $starts[1], 0.15);
        $audit = $log->fresh()->processing_metadata->toArray()['leading_quiet_spans'];
        $this->assertSame('none', $audit[0]['decision']);
        $this->assertSame('trimmed', $audit[1]['decision']);
        $this->assertEqualsWithDelta(2682.67, $audit[1]['original_start'], 0.001);
    }

    /**
     * Review finding 5 (2026-11-23): on video, parts that meet stay whole (D1), so the quiet after a seam is kept. Moving
     * the later part's start opened a gap in the picture and left the MP3's list unable to match it.
     */
    #[Test]
    public function on_video_a_span_that_meets_the_one_before_keeps_its_start(): void
    {
        $log = $this->recording(quietUntil: 0.0, cues: [], quietRanges: [[1602.2, 1630.0]]);
        $spans = [['start_time' => 1515.7, 'end_time' => 1602.2], ['start_time' => 1602.2, 'end_time' => 3472.6]];

        $this->assertSame([], app(TrimSermonLeadingQuiet::class)->forSpans($log, $spans, keepTouchingStarts: true));
        $audit = $log->fresh()->processing_metadata->toArray()['leading_quiet_spans'];
        $this->assertSame('kept_touching_seam', $audit[1]['decision']);
        $this->assertNull($audit[1]['new_start']);
        $this->assertGreaterThan(20.0, $audit[1]['lead_seconds'], 'the quiet is still measured and recorded');
    }

    #[Test]
    public function on_audio_a_span_that_meets_the_one_before_still_starts_at_its_voice(): void
    {
        $log = $this->recording(quietUntil: 0.0, cues: [], quietRanges: [[1602.2, 1630.0]]);
        $spans = [['start_time' => 1515.7, 'end_time' => 1602.2], ['start_time' => 1602.2, 'end_time' => 3472.6]];

        $starts = app(TrimSermonLeadingQuiet::class)->forSpans($log, $spans);

        $this->assertEqualsWithDelta(1629.0, $starts[1], 0.15);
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

    /**
     * 32826, 8 March: the handover's last word, a 1.7 s noise as loud as speech, eight quiet seconds, then the reading. The
     * noise was taken for the voice, so nothing was trimmed (operator: "the quiet at the start is too long").
     *
     * @param  list<array{0: float, 1: float, 2: float, 3: float}>|null  $heard  what the classifier hears: from, to, music, speech
     * @param  list<array{start: float, end: float, text: string}>  $cues
     * @param  list<array{0: float, 1: float}>  $untranscribed
     */
    #[Test]
    #[TestWith([[[1500, 1505, 0.0, 0.78], [1505, 1510, 0.0, 0.24], [1510, 1515, 0.0, 0.06]], 1515.25, 1514.25], 'a noise is passed over')]
    #[TestWith([[[1500, 1505, 0.0, 0.78], [1505, 1510, 0.0, 0.8], [1510, 1515, 0.0, 0.06]], 1515.25, null], 'a sound that may be speech is kept')]
    #[TestWith([[[1500, 1515, 0.0, 0.06]], 1509.5, null], 'a short quiet after it is a pause')]
    #[TestWith([null, 1515.25, null], 'with no classifier the sound is kept')]
    #[TestWith([[[1500, 1515, 0.0, 0.06]], 1515.25, null, [['start' => 1505.4, 'end' => 1507.3, 'text' => 'Good morning.']]], 'a whole line of the transcript is kept')]
    #[TestWith([[[1500, 1515, 0.0, 0.06]], 1515.25, null, [], [[1505.4, 1507.3]]], 'speech nobody could transcribe is kept')]
    public function a_noise_before_a_long_quiet_is_not_taken_for_the_voice(?array $heard, float $voice, ?float $expected, array $cues = [['start' => 1504.56, 'end' => 1521.44, 'text' => 'Our reading this morning is Genesis 42']], array $untranscribed = []): void
    {
        $log = $this->recording(quietUntil: 0.0, cues: $cues, quietRanges: [[1504.8, 1505.5], [1507.2, $voice]], heard: $heard);

        $starts = app(TrimSermonLeadingQuiet::class)->forSpans($log, [['start_time' => 1504.3, 'end_time' => 1700.0]], untranscribed: $untranscribed);

        if ($expected === null) {
            $this->assertSame([], $starts);

            return;
        }
        $this->assertEqualsWithDelta($expected, $starts[0], 0.15);
        $this->assertEqualsWithDelta(1504.3, $log->fresh()->processing_metadata->toArray()['leading_quiet']['noises'][0][0], 0.15);
    }

    #[Test]
    public function quiet_before_a_noise_still_goes_when_the_noise_cannot_be_passed_over(): void
    {
        $log = $this->recording(quietUntil: 1511.0, cues: [['start' => 1511.0, 'end' => 1512.0, 'text' => 'Let us pray.']], quietRanges: [[1512.0, 1520.0]], heard: [[1500, 1520, 0.0, 0.05]]);

        $this->assertEqualsWithDelta(1510.0, app(TrimSermonLeadingQuiet::class)($log, [['start_time' => 1504.0, 'end_time' => 1700.0]]), 0.15);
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
     * @param  list<array{0: float, 1: float}>  $quietRanges  further stretches of hiss
     * @param  list<array{0: float, 1: float, 2: float, 3: float}>|null  $heard  the classifier's timeline, which has neither music nor speech elsewhere
     */
    private function recording(float $quietUntil, array $cues, array $quietRanges = [], ?array $heard = null): MediaProcessingLog
    {
        Storage::fake('local');
        config(['media-processing.storage.temp_disk' => 'local', 'media-processing.storage.service_artifact_disk' => 'local']);
        $lines = [];

        for ($frame = 0; $frame * 0.1 < 3600.0; $frame++) {
            $time = round($frame * 0.1, 4);
            $lines[] = "frame:{$frame} pts:{$frame} pts_time:{$time}";
            $quiet = $time < $quietUntil || array_any($quietRanges, static fn (array $range): bool => $time >= $range[0] && $time < $range[1]);
            $lines[] = 'lavfi.astats.Overall.RMS_level='.($quiet ? '-46.0' : '-26.0');
        }

        Storage::disk('local')->put('temp/rms.log', implode("\n", $lines));
        $this->mock(OutputEdgeWordTimings::class, fn ($mock) => $mock->shouldReceive('cues')->andReturn($cues));

        if ($heard !== null) {
            Storage::disk('local')->put('service-transcripts/quiet-test.classes.json', AudioTimelineFixture::json($heard, 3600.0));
        }

        return MediaProcessingLog::factory()->audio()->create([
            'rms_log_path' => 'temp/rms.log',
            'audio_timeline_path' => $heard === null ? null : 'service-transcripts/quiet-test.classes.json',
        ]);
    }
}
