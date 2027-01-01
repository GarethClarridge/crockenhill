<?php

declare(strict_types=1);

namespace Tests\Feature\Database;

use App\Enums\ProcessingStatus;
use App\Models\MediaProcessingLog;
use App\Models\Sermon;
use App\Presenters\SermonUrlBuilder;
use App\Support\SeedSignature;
use Database\Seeders\PreacherSeeder;
use Database\Seeders\SermonSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class SermonSeederTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function the_seeded_run_does_not_claim_a_recording_that_does_not_exist(): void
    {
        $this->seed([PreacherSeeder::class, SermonSeeder::class]);

        $this->assertSeededRunHasFailedWithoutAudio();
        $this->get(app(SermonUrlBuilder::class)->canonicalUrl(Sermon::query()->where('slug', 'the-prodigal-son')->sole()))
            ->assertOk()
            ->assertSee('The Prodigal Son')
            ->assertDontSee('<audio', false);
    }

    #[Test]
    public function a_sermon_with_a_recording_still_offers_playback(): void
    {
        Storage::fake('public');
        $sermon = Sermon::factory()->withAudio()->create();
        Storage::disk('public')->put($sermon->audio_file_path, 'audio');

        $this->get(app(SermonUrlBuilder::class)->canonicalUrl($sermon))
            ->assertOk()
            ->assertSee('<audio', false);
    }

    #[Test]
    public function seeding_again_corrects_a_run_seeded_as_completed(): void
    {
        $this->seed([PreacherSeeder::class, SermonSeeder::class]);
        MediaProcessingLog::query()->where('processing_id', SeedSignature::PROCESSING_ID)->sole()->update([
            'status' => ProcessingStatus::Completed,
            'current_step' => 'completed',
            'error_message' => null,
            'audio_file_path' => 'sermons/seed/2024-11-24.mp3',
        ]);

        $this->seed(SermonSeeder::class);

        $this->assertSeededRunHasFailedWithoutAudio();
    }

    private function assertSeededRunHasFailedWithoutAudio(): void
    {
        $run = MediaProcessingLog::query()->where('processing_id', SeedSignature::PROCESSING_ID)->sole();

        $this->assertSame(ProcessingStatus::Failed, $run->status);
        $this->assertNull($run->audio_file_path);
        $this->assertNotNull($run->error_message);
        $this->assertSame('the-prodigal-son', $run->sermon?->slug);
        $this->assertNull($run->sermon->audio_file_path);
    }
}
