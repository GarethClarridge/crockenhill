<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Data\SermonCreationOptions;
use App\Enums\ProcessingIntent;
use App\Enums\RecordingAvailability;
use App\Enums\SermonPublicationState;
use App\Enums\SermonService;
use App\Enums\SermonSourceType;
use App\Models\MediaProcessingLog;
use App\Models\Sermon;
use App\Services\HistoricMedia\HistoricProcessingResultReadinessService;
use App\Services\Sermon\SermonCreationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * R2 (audio-only plan §4.8): a sermon kept without a recording keeps its page, says so, and offers
 * no player, download or media structured data.
 */
class SermonWithoutRecordingPageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    #[Test]
    public function its_page_says_no_recording_is_available_and_offers_no_player(): void
    {
        $sermon = $this->sermonWithoutRecording();

        $this->get("/christ/talks/{$sermon->date->format('Y/m')}/{$sermon->slug}")
            ->assertOk()
            ->assertSee('No recording is available for this sermon.')
            ->assertDontSee('<audio', false)
            ->assertDontSee('"AudioObject"', false);
    }

    #[Test]
    public function the_listing_marks_it_and_the_api_says_it_has_no_recording(): void
    {
        $sermon = $this->sermonWithoutRecording();

        $this->get(route('sermons.index'))->assertOk()->assertSee('No recording');
        $this->getJson(route('api.sermons.show', $sermon))->assertOk()->assertJsonPath('data.recording_available', false);
    }

    #[Test]
    public function a_sermon_with_its_recording_shows_no_such_note(): void
    {
        $sermon = Sermon::factory()->withAudio()->create();

        $this->get("/christ/talks/{$sermon->date->format('Y/m')}/{$sermon->slug}")
            ->assertOk()
            ->assertDontSee('No recording is available');
    }

    /**
     * Review finding 12: an upsert attached a verified MP3 but left the sermon marked as having no
     * recording, so the page, the API and readiness still treated it as silent.
     */
    #[Test]
    public function a_recovered_recording_makes_the_sermon_available_again_and_keeps_why_it_had_none(): void
    {
        Storage::fake('public');
        $sermon = $this->sermonWithoutRecording();
        $sermon->update(['recording_metadata' => ['no_recording' => ['reason' => 'exact_silence']], 'date' => '2009-06-14', 'service' => SermonService::Evening]);
        Storage::disk('public')->put('sermons/audio/recovered.mp3', 'recovered audio');
        $run = MediaProcessingLog::factory()->audio()->completed()->create([
            'processing_intent' => ProcessingIntent::WholeService, 'sermon_id' => $sermon->id,
            'extracted_date' => '2009-06-14', 'extracted_service' => SermonService::Evening,
        ]);

        $recovered = app(SermonCreationService::class)->createSermon($run, new SermonCreationOptions(
            audioFilePath: 'sermons/audio/recovered.mp3', originalFilename: 'service.mp3',
            sourceType: SermonSourceType::AudioService, service: SermonService::Evening, date: '2009-06-14',
        ))->fresh();
        Cache::flush();

        $this->assertSame($sermon->id, $recovered->id);
        $this->assertSame(RecordingAvailability::Available, $recovered->recording_availability);
        $this->assertSame('exact_silence', $recovered->recording_metadata['recovered_from_no_recording']['reason'] ?? null);
        $this->assertArrayNotHasKey('no_recording', $recovered->recording_metadata);
        $this->get("/christ/talks/{$recovered->date->format('Y/m')}/{$recovered->slug}")
            ->assertOk()
            ->assertDontSee('No recording is available');
        $this->getJson(route('api.sermons.show', $recovered))->assertOk()->assertJsonPath('data.recording_available', true);
        $this->assertContains('Main sermon transcript_file_path is missing.', app(HistoricProcessingResultReadinessService::class)->audit($run->fresh())->reasons, 'Readiness asks for its media again.');
    }

    private function sermonWithoutRecording(): Sermon
    {
        return Sermon::factory()->create([
            'title' => 'A Sermon Kept Without Its Tape',
            'audio_file_path' => null,
            'video_file_path' => null,
            'recording_availability' => RecordingAvailability::NoRecording,
            'publication_state' => SermonPublicationState::Published,
        ]);
    }
}
