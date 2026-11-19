<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\RecordingAvailability;
use App\Enums\SermonPublicationState;
use App\Models\Sermon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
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
