<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\Sermon;
use App\Services\Media\Thumbnail\ThumbnailGenerationService;
use App\Services\Media\Thumbnail\ThumbnailSeriesPalette;
use App\Services\Sermon\SermonExposurePolicy;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

final class RefreshSermonSeriesThumbnail implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 240;

    public function __construct(public readonly int $sermonId, public readonly string $seriesKey) {}

    public function handle(ThumbnailGenerationService $thumbnails, SermonExposurePolicy $exposure): void
    {
        $sermon = Sermon::query()->find($this->sermonId);
        if ($sermon === null || ThumbnailSeriesPalette::key($sermon->series) !== $this->seriesKey) {
            return;
        }

        $result = $thumbnails->refreshSeriesThumbnail($sermon);
        if (! $result->isSuccess()) {
            return;
        }

        $replaced = DB::transaction(function () use ($sermon, $result, $exposure): bool {
            $current = Sermon::query()->lockForUpdate()->find($this->sermonId);
            // Never publish a stale render over a new series, a manual selection or withdrawn media.
            if ($current === null || ThumbnailSeriesPalette::key($current->series) !== $this->seriesKey
                || $current->thumbnail_file_path !== $sermon->thumbnail_file_path
                || $current->thumbnail_metadata?->raw !== $sermon->thumbnail_metadata?->raw
                || $current->video_file_path !== $sermon->video_file_path
                || ! $exposure->shouldExposeOnSermonApi($current)
                || ! $exposure->shouldExposeVideo($current)) {
                return false;
            }

            $current->update([
                'thumbnail_file_path' => $result->thumbnailPath,
                'thumbnail_generated_at' => now(),
                'thumbnail_metadata' => $result->metadata,
            ]);

            return true;
        });

        // Give existing feeds, pages and CDN entries a week to move to the new URLs.
        // A superseded job's unreferenced outputs can be retired by the same guarded job.
        $retirePaths = $replaced ? RetireSermonSeriesThumbnails::renderPaths($sermon) : array_values(array_filter([
            $result->thumbnailPath,
            is_string($result->metadata['card_thumbnail_path'] ?? null) ? $result->metadata['card_thumbnail_path'] : null,
        ]));
        if ($retirePaths !== []) {
            RetireSermonSeriesThumbnails::dispatch(
                $this->sermonId,
                $retirePaths,
                (string) config('thumbnail-generation.storage.disk', 'public'),
                (string) config('thumbnail-generation.storage.path', 'sermons/thumbnails'),
            )->delay(now()->addWeek());
        }

        if (! $replaced) {
            return;
        }

        Log::info('Series thumbnail refresh rendered', ['sermon_id' => $this->sermonId]);
    }
}
