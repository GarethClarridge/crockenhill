<?php

declare(strict_types=1);

namespace Tests\Feature\Console;

use App\Data\ChurchServiceTranscript;
use App\Enums\ServiceSectionType;
use App\Models\MediaProcessingLog;
use App\Models\ServiceSection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\AudioTimelineFixture;
use Tests\TestCase;

class AuditInteriorSpeechCommandTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function it_lists_without_recording_unless_executed(): void
    {
        $log = $this->runWithAGap();

        $this->artisan('service:audit-interior-speech')->assertSuccessful();

        $this->assertArrayNotHasKey('interior_speech_audit', $log->fresh()->processing_metadata->toArray());
    }

    #[Test]
    public function it_records_the_audit_on_the_run(): void
    {
        $log = $this->runWithAGap();

        $this->artisan('service:audit-interior-speech', ['--execute' => true])->assertSuccessful();

        $audit = $log->fresh()->processing_metadata->toArray()['interior_speech_audit'];
        $this->assertSame(1, $audit['buckets']['words_and_speech']);
        $this->assertEqualsWithDelta(200.0, $audit['gaps'][0]['start'], 0.001);
    }

    #[Test]
    public function superseded_and_named_runs_are_skipped(): void
    {
        $superseded = $this->runWithAGap();
        $superseded->forceFill(['superseded_at' => now()])->save();
        $named = $this->runWithAGap();

        $this->artisan('service:audit-interior-speech', ['--execute' => true, '--except' => [(string) $named->id]])->assertSuccessful();

        $this->assertArrayNotHasKey('interior_speech_audit', $superseded->fresh()->processing_metadata->toArray());
        $this->assertArrayNotHasKey('interior_speech_audit', $named->fresh()->processing_metadata->toArray());
    }

    #[Test]
    public function a_run_with_no_timeline_is_recorded_as_missing_evidence(): void
    {
        $log = $this->runWithAGap(timeline: false);

        $this->artisan('service:audit-interior-speech', ['--execute' => true])->assertSuccessful();

        $this->assertSame(1, $log->fresh()->processing_metadata->toArray()['interior_speech_audit']['buckets']['missing_evidence']);
    }

    private function runWithAGap(bool $timeline = true): MediaProcessingLog
    {
        $log = MediaProcessingLog::factory()->livestream()->completed()->create();

        foreach ([[0.0, 200.0], [260.0, 400.0]] as $order => [$start, $end]) {
            ServiceSection::factory()->create([
                'media_processing_log_id' => $log->id,
                'section_order' => $order + 1,
                'section_type' => ServiceSectionType::Other,
                'start_time' => $start,
                'end_time' => $end,
                'duration' => $end - $start,
            ]);
        }

        $transcript = ChurchServiceTranscript::fromCues([['start' => 205.0, 'end' => 255.0, 'text' => 'Our next hymn is forty-two.']], 400.0, ChurchServiceTranscript::SOURCE_MOCK);
        $path = 'temp/service_transcript_'.$log->processing_id.'.json';
        Storage::disk('local')->put($path, (string) json_encode($transcript));
        $log->putServiceTranscriptPath($path);

        if ($timeline) {
            $timelinePath = 'temp/audio_timeline_'.$log->processing_id.'.classes.json';
            Storage::disk('local')->put($timelinePath, AudioTimelineFixture::json([[205, 255, 0.05, 0.9]], 400.0));
            $log->forceFill(['audio_timeline_path' => $timelinePath])->save();
        }

        return $log->fresh();
    }
}
