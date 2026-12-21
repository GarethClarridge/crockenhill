<?php

declare(strict_types=1);

namespace Tests\Integration\Services;

use App\Enums\SermonPublicationState;
use App\Enums\SermonVideoVisibilityOverride;
use App\Jobs\RefreshSermonSeriesThumbnail;
use App\Models\Sermon;
use App\Services\Media\Thumbnail\ThumbnailForegroundExtractionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Intervention\Image\Encoders\WebpEncoder;
use Intervention\Image\Laravel\Facades\Image;
use Tests\TestCase;

final class RefreshSermonSeriesThumbnailTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'thumbnail-generation.enabled' => true,
            'thumbnail-generation.theme.style' => 'series',
            'thumbnail-generation.storage.disk' => 'public',
            'thumbnail-generation.frame_review.enabled' => true,
        ]);

        Queue::fake();
        Storage::fake('local');
        Storage::fake('public');
        Http::preventStrayRequests();
    }

    public function test_series_edit_refreshes_from_the_saved_frame_and_keeps_previous_files(): void
    {
        $sermon = $this->sermon();
        $sermon->update(['series' => 'John']);
        Queue::assertPushed(RefreshSermonSeriesThumbnail::class, fn (RefreshSermonSeriesThumbnail $job): bool => $job->sermonId === $sermon->id && $job->seriesKey === 'john');

        $extractor = $this->mock(ThumbnailForegroundExtractionService::class);
        $extractor->shouldReceive('extract')->once()->andReturnNull();
        app()->call([new RefreshSermonSeriesThumbnail($sermon->id, 'john'), 'handle']);

        $fresh = $sermon->fresh();
        $this->assertNotSame('sermons/thumbnails/old.webp', $fresh?->thumbnail_file_path);
        $this->assertSame('john', $fresh?->thumbnail_metadata?->raw['thumbnail_series_key'] ?? null);
        $this->assertSame('candidate-1', $fresh?->thumbnail_metadata?->selectedThumbnailCandidateId);
        Storage::disk('public')->assertExists([
            'sermons/thumbnails/old.webp',
            'sermons/thumbnails/old-plain.webp',
            (string) $fresh?->thumbnail_file_path,
        ]);
    }

    public function test_pending_refresh_never_overwrites_a_newer_series_or_releases_a_held_sermon(): void
    {
        $sermon = $this->sermon();
        $sermon->update(['series' => 'John']);
        $sermon->update(['series' => 'Romans']);
        $this->mock(ThumbnailForegroundExtractionService::class)->shouldNotReceive('extract');
        app()->call([new RefreshSermonSeriesThumbnail($sermon->id, 'john'), 'handle']);

        Queue::fake();
        $sermon->update(['series' => 'Joshua', 'publication_state' => SermonPublicationState::Quarantined]);
        Queue::assertNotPushed(RefreshSermonSeriesThumbnail::class);
        app()->call([new RefreshSermonSeriesThumbnail($sermon->id, 'joshua'), 'handle']);
        $this->assertSame('sermons/thumbnails/old.webp', $sermon->fresh()?->thumbnail_file_path);
    }

    private function sermon(): Sermon
    {
        $plain = 'sermons/thumbnails/old-plain.webp';
        $overlay = 'sermons/thumbnails/old.webp';
        $data = (string) Image::createImage(1280, 720)->fill('#cccccc')->encode(new WebpEncoder);
        Storage::disk('public')->put($plain, $data);
        Storage::disk('public')->put($overlay, $data);

        return Sermon::factory()->withVideo()->create([
            'title' => 'Time to move, remember and commit to Joshua and Jesus',
            'series' => 'Joshua',
            'video_visibility_override' => SermonVideoVisibilityOverride::ForceShow,
            'thumbnail_file_path' => $overlay,
            'thumbnail_generated_at' => now(),
            'thumbnail_metadata' => [
                'thumbnail_series_key' => 'joshua',
                'overlay_thumbnail_path' => $overlay,
                'selected_thumbnail_candidate_id' => 'candidate-1',
                'thumbnail_candidates' => [[
                    'id' => 'candidate-1',
                    'timestamp' => 350.0,
                    'score' => 0.65,
                    'plain_path' => $plain,
                    'overlay_path' => $overlay,
                ]],
            ],
        ]);
    }
}
