<?php

declare(strict_types=1);

namespace Tests\Integration\Services;

use App\Enums\SermonPublicationState;
use App\Enums\SermonVideoVisibilityOverride;
use App\Jobs\RefreshSermonSeriesThumbnail;
use App\Jobs\RetireSermonSeriesThumbnails;
use App\Models\Sermon;
use App\Services\Media\Thumbnail\ThumbnailForegroundExtractionService;
use App\Services\Media\Thumbnail\ThumbnailGenerationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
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
        Storage::fake('thumbnail_foregrounds');
        Http::preventStrayRequests();
    }

    public function test_series_edit_reuses_private_cutout_and_keeps_previous_files_for_a_week(): void
    {
        $sermon = $this->sermon();
        $extractor = $this->mock(ThumbnailForegroundExtractionService::class);
        $extractor->shouldReceive('extract')->once()->andReturn([ // @phpstan-ignore method.notFound (Mockery runtime expectation)
            'image' => Image::createImage(1280, 720)->fill('rgba(0, 0, 0, 0)'),
            'bounds' => ['x' => 450, 'y' => 100, 'width' => 340, 'height' => 600],
            'coverage' => 0.22,
            'method' => 'pixian',
        ]);

        $this->assertNotNull($sermon->thumbnail_metadata);
        $metadata = $sermon->thumbnail_metadata->raw;
        unset($metadata['thumbnail_series_key']);
        $sermon->update(['thumbnail_metadata' => $metadata]);
        $initial = app(ThumbnailGenerationService::class)->renderSelectedThumbnailCandidate($sermon, 'candidate-1');
        $this->assertTrue($initial->isSuccess());
        $sermon->update(['thumbnail_file_path' => $initial->thumbnailPath, 'thumbnail_metadata' => $initial->metadata]);
        $previous = $sermon->fresh();
        $this->assertNotNull($previous);
        $paths = Storage::disk('thumbnail_foregrounds')->allFiles();
        $this->assertCount(1, $paths);
        $png = Storage::disk('thumbnail_foregrounds')->get($paths[0]);
        $this->assertIsString($png);
        $this->assertStringStartsWith("\x89PNG\r\n\x1a\n", $png);
        Storage::disk('public')->assertMissing($paths[0]);

        $this->freezeTime();
        $sermon->update(['series' => 'John']);
        Queue::assertPushed(RefreshSermonSeriesThumbnail::class, fn (RefreshSermonSeriesThumbnail $job): bool => $job->sermonId === $sermon->id && $job->seriesKey === 'john');
        app()->call([new RefreshSermonSeriesThumbnail($sermon->id, 'john'), 'handle']);

        $fresh = $sermon->fresh();
        $this->assertNotNull($fresh);
        $this->assertNotSame($previous->thumbnail_file_path, $fresh->thumbnail_file_path);
        $this->assertNotNull($fresh->thumbnail_metadata);
        $this->assertSame('john', $fresh->thumbnail_metadata->raw['thumbnail_series_key'] ?? null);
        $this->assertSame('candidate-1', $fresh->thumbnail_metadata->selectedThumbnailCandidateId);
        $this->assertSame('pixian', $fresh->thumbnail_metadata->raw['foreground_extraction_method'] ?? null);
        $oldPaths = RetireSermonSeriesThumbnails::renderPaths($previous);
        Storage::disk('public')->assertExists($oldPaths);
        Queue::assertPushed(RetireSermonSeriesThumbnails::class, fn (RetireSermonSeriesThumbnails $job): bool => $job->paths === $oldPaths && $job->delay instanceof \DateTimeInterface && $job->delay->getTimestamp() === now()->addWeek()->getTimestamp());
        $this->assertSame($paths, Storage::disk('thumbnail_foregrounds')->allFiles());

        // Even a queued cleanup with an active or unrelated path must not remove it.
        $this->travel(7)->days();
        $activePaths = RetireSermonSeriesThumbnails::renderPaths($fresh);
        $retirement = new RetireSermonSeriesThumbnails($sermon->id, [...$oldPaths, ...$activePaths, 'sermons/thumbnails/old-plain.webp'], 'public', 'sermons/thumbnails');
        $retirement->handle();
        Storage::disk('public')->assertMissing($oldPaths);
        Storage::disk('public')->assertExists([...$activePaths, 'sermons/thumbnails/old-plain.webp']);
    }

    public function test_series_refresh_without_cached_foreground_keeps_existing_thumbnail(): void
    {
        $sermon = $this->sermon();
        $sermon->update(['series' => 'John']);
        $this->mock(ThumbnailForegroundExtractionService::class)->shouldNotReceive('extract');

        app()->call([new RefreshSermonSeriesThumbnail($sermon->id, 'john'), 'handle']);

        $this->assertSame('sermons/thumbnails/old.webp', $sermon->fresh()?->thumbnail_file_path);
        Queue::assertNotPushed(RetireSermonSeriesThumbnails::class);
    }

    public function test_observer_queues_only_after_commit_and_never_on_rollback(): void
    {
        $sermon = $this->sermon();
        DB::beginTransaction();
        $sermon->update(['series' => 'John']);
        Queue::assertNotPushed(RefreshSermonSeriesThumbnail::class);
        DB::rollBack();
        Queue::assertNotPushed(RefreshSermonSeriesThumbnail::class);

        $sermon->refresh();
        DB::beginTransaction();
        $sermon->update(['series' => 'Romans']);
        Queue::assertNotPushed(RefreshSermonSeriesThumbnail::class);
        DB::commit();
        Queue::assertPushed(RefreshSermonSeriesThumbnail::class, fn (RefreshSermonSeriesThumbnail $job): bool => $job->seriesKey === 'romans');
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

    public function test_a_series_corrected_while_held_is_redrawn_when_the_sermon_is_published(): void
    {
        $sermon = $this->sermon();
        $sermon->update(['publication_state' => SermonPublicationState::Quarantined]);
        $sermon->update(['series' => 'John']);
        Queue::assertNotPushed(RefreshSermonSeriesThumbnail::class);

        $sermon->update(['publication_state' => SermonPublicationState::Published]);

        Queue::assertPushedTimes(RefreshSermonSeriesThumbnail::class, 1);
        Queue::assertPushed(RefreshSermonSeriesThumbnail::class, fn (RefreshSermonSeriesThumbnail $job): bool => $job->seriesKey === 'john');
    }

    public function test_publishing_a_sermon_whose_series_is_already_drawn_queues_nothing(): void
    {
        $sermon = $this->sermon();
        $sermon->update(['publication_state' => SermonPublicationState::Quarantined]);
        $sermon->update(['publication_state' => SermonPublicationState::Published]);

        Queue::assertNotPushed(RefreshSermonSeriesThumbnail::class);
    }

    public function test_deleting_a_sermon_removes_only_its_own_private_cutouts_and_only_after_commit(): void
    {
        $sermon = $this->sermon();
        $own = $sermon->id.'/cutout.png';
        $other = ($sermon->id + 1).'/cutout.png';
        $foregrounds = Storage::disk('thumbnail_foregrounds');
        $foregrounds->put($own, 'png');
        $foregrounds->put($other, 'png');

        DB::beginTransaction();
        $sermon->delete();
        DB::rollBack();
        $foregrounds->assertExists($own);

        Sermon::query()->findOrFail($sermon->id)->delete();
        $foregrounds->assertMissing($own);
        $foregrounds->assertExists($other);
    }

    private function sermon(): Sermon
    {
        $plain = 'sermons/thumbnails/old-plain.webp';
        $overlay = 'sermons/thumbnails/old.webp';
        $data = (string) Image::createImage(1280, 720)->fill('#cccccc')->encode(new WebpEncoder);
        Storage::disk('public')->put($plain, $data);
        Storage::disk('public')->put($overlay, $data);

        $sermon = Sermon::factory()->withVideo()->create([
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
        $this->assertInstanceOf(Sermon::class, $sermon);

        return $sermon;
    }
}
