<?php

declare(strict_types=1);

namespace Tests\Browser;

use App\Data\ChurchServiceTranscript;
use App\Enums\ServiceSectionType;
use App\Models\ChurchService;
use App\Models\MediaProcessingLog;
use App\Models\ServiceSection;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\Storage;
use Laravel\Dusk\Browser;
use PHPUnit\Framework\Attributes\Test;
use Tests\DuskTestCase;

/**
 * Review question redesign step 3 (docs/plans/SERVICE-REVIEW-2026-12-12.md): a talk check plays
 * its introduction and opening words from the archived recording, then stops.
 */
class ChurchServiceSectionCheckTest extends DuskTestCase
{
    use DatabaseTruncation;

    /** @var list<string> */
    private array $localFiles = [];

    /** @var list<string> */
    private array $publicFiles = [];

    protected function tearDown(): void
    {
        Storage::disk('local')->delete($this->localFiles);
        Storage::disk('public')->delete($this->publicFiles);
        parent::tearDown();
    }

    #[Test]
    public function a_talk_check_plays_from_twenty_seconds_before_the_talk_and_stops_after_its_opening(): void
    {
        config([
            'media-processing.storage.temp_disk' => 'local',
            'media-processing.storage.transcript_disk' => 'local',
            'media-processing.storage.service_artifact_disk' => 'public',
        ]);
        $service = ChurchService::factory()->create();
        $log = MediaProcessingLog::factory()->livestream()->completed()->create(['church_service_id' => $service->id]);

        $transcriptPath = 'temp/service_transcript_'.$log->processing_id.'.json';
        Storage::disk('local')->put($transcriptPath, (string) json_encode(ChurchServiceTranscript::fromCues([
            ['start' => 584.0, 'end' => 590.0, 'text' => 'I am going to hand over to Laurie.'],
            ['start' => 600.0, 'end' => 610.0, 'text' => 'Good morning everyone.'],
        ], 700.0, ChurchServiceTranscript::SOURCE_MOCK)));
        $this->localFiles[] = $transcriptPath;

        // Eleven and a half minutes of silent 8 kHz PCM, archived as the run's service audio.
        $audioPath = 'service-audio/dusk-'.$log->processing_id.'.wav';
        $bytes = 8000 * 690;
        Storage::disk('public')->put($audioPath, 'RIFF'.pack('V', $bytes + 36).'WAVEfmt '.pack('VvvVVvv', 16, 1, 1, 8000, 8000, 1, 8)
            .'data'.pack('V', $bytes).str_repeat(chr(128), $bytes));
        $this->publicFiles[] = $audioPath;

        $log->forceFill(['processing_metadata' => [
            'service_transcript_path' => $transcriptPath,
            'service_artifacts' => [['kind' => 'audio', 'disk' => 'public', 'path' => $audioPath]],
        ]])->save();

        $section = ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id,
            'section_type' => ServiceSectionType::ShortTalk->value,
            'title' => 'Mission update',
            'start_time' => 600.0,
            'end_time' => 680.0,
            'needs_manual_review' => true,
        ]);
        $panel = "[data-section-check-previews=\"{$section->id}\"]";
        $audio = "document.querySelector('{$panel} audio')";

        $this->browse(function (Browser $browser) use ($service, $panel, $audio): void {
            $browser->resize(390, 844)->loginAs(User::factory()->crockenhillAdmin()->create())
                ->visit("/admin/services/{$service->id}")
                ->waitFor("{$panel} [data-ensemble-play=\"opening\"]")
                ->assertSeeIn($panel, 'Its introduction and opening words')
                ->assertSeeIn($panel, 'I am going to hand over to Laurie.')
                ->click("{$panel} [data-ensemble-play=\"opening\"]")
                ->waitUntil("!{$audio}.paused && {$audio}.currentTime >= 580 && {$audio}.currentTime < 584");
            // Near the preview's end (10:45, 45 seconds into the talk), playback stops on its own.
            $browser->script("{$audio}.currentTime = 642");
            $browser->waitUntil("{$audio}.paused && {$audio}.currentTime >= 644.5 && {$audio}.currentTime < 646.5", 15)
                ->assertScript('document.documentElement.scrollWidth <= window.innerWidth');
        });
    }
}
