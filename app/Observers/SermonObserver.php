<?php

declare(strict_types=1);

namespace App\Observers;

use App\Jobs\RefreshSermonSeriesThumbnail;
use App\Models\Sermon;
use App\Services\Media\Thumbnail\ThumbnailSeriesPalette;
use App\Services\Public\PodcastFeedService;
use App\Services\Public\SermonRepository;
use App\Services\Scripture\SermonScriptureFilterIndexService;
use App\Services\Sermon\SermonExposurePolicy;
use App\Services\Sermon\SermonStorageService;
use Illuminate\Contracts\Events\ShouldHandleEventsAfterCommit;
use Illuminate\Support\Facades\Storage;

class SermonObserver implements ShouldHandleEventsAfterCommit
{
    public function __construct(
        private readonly PodcastFeedService $podcastFeedService,
        private readonly SermonRepository $sermonRepository,
        private readonly SermonScriptureFilterIndexService $scriptureFilterIndexService,
        private readonly SermonStorageService $sermonStorageService,
    ) {}

    public function saved(Sermon $sermon): void
    {
        if ($sermon->wasRecentlyCreated || $sermon->wasChanged([
            'audio_file_path',
            'video_file_path',
            'transcript_file_path',
            'thumbnail_file_path',
        ])) {
            $this->sermonStorageService->clearCachedMetadata($sermon);
        }

        if ($sermon->wasRecentlyCreated || $sermon->wasChanged(['reference', 'content_type'])) {
            $this->scriptureFilterIndexService->syncForSermon($sermon);
        }

        if ($sermon->wasChanged([...SermonExposurePolicy::EXPOSURE_ATTRIBUTES, 'thumbnail_file_path'])) {
            $this->forgetPublicListingCaches($sermon);
        }
    }

    public function updated(Sermon $sermon): void
    {
        // A series corrected while the sermon was held is drawn once a later change makes it public.
        if ($sermon->wasChanged(['series', ...SermonExposurePolicy::EXPOSURE_ATTRIBUTES])
            && config('thumbnail-generation.enabled') && config('thumbnail-generation.theme.style') === 'series'
            && $sermon->hasVideoGeneratedThumbnail()
            && $sermon->thumbnail_file_path !== null
            && $sermon->thumbnail_metadata?->overlayThumbnailPath === $sermon->thumbnail_file_path
            && app(SermonExposurePolicy::class)->shouldExposeOnSermonApi($sermon)
            && app(SermonExposurePolicy::class)->shouldExposeVideo($sermon)) {
            $seriesKey = ThumbnailSeriesPalette::key($sermon->series);
            if (($sermon->thumbnail_metadata?->raw['thumbnail_series_key'] ?? null) !== $seriesKey) {
                RefreshSermonSeriesThumbnail::dispatch($sermon->id, $seriesKey);
            }
        }
    }

    public function deleted(Sermon $sermon): void
    {
        Storage::disk('thumbnail_foregrounds')->deleteDirectory((string) $sermon->id);
        $this->forgetPublicListingCaches($sermon);
    }

    /**
     * Evict the cached public listings and podcast feeds a sermon can appear
     * in. A stale cached model would otherwise keep publishing its direct
     * media URLs (listing JSON-LD `VideoObject.contentUrl`, RSS enclosures)
     * after an operator hides or deletes them, until the stale window closes.
     */
    private function forgetPublicListingCaches(Sermon $sermon): void
    {
        $this->sermonRepository->forgetPublicListings($sermon);
        $this->podcastFeedService->forgetFeeds();
    }
}
