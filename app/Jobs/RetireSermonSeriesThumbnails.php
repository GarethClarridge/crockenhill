<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\Sermon;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

final class RetireSermonSeriesThumbnails implements ShouldQueue
{
    use Queueable;

    /** @param list<string> $paths */
    public function __construct(
        public readonly int $sermonId,
        public readonly array $paths,
        public readonly string $disk,
        public readonly string $directory,
    ) {}

    public function handle(): void
    {
        DB::transaction(function (): void {
            $sermon = Sermon::query()->lockForUpdate()->find($this->sermonId);
            $livePaths = $sermon === null ? [] : self::renderPaths($sermon);
            $pattern = '/^'.preg_quote(rtrim($this->directory, '/').'/sermon_'.$this->sermonId.'_', '/')
                .'[0-9]{4}-[0-9]{2}-[0-9]{2}_(?:candidate-[0-9]+|text_only)_(?:card|overlay)(?:_[A-Za-z0-9]{12})?\\.webp$/D';

            foreach (array_diff($this->paths, $livePaths) as $path) {
                if (preg_match($pattern, $path) === 1) {
                    Storage::disk($this->disk)->delete($path);
                }
            }
        });
    }

    /** @return list<string> */
    public static function renderPaths(Sermon $sermon): array
    {
        $paths = [$sermon->thumbnail_file_path, $sermon->thumbnail_metadata?->overlayThumbnailPath, $sermon->card_thumbnail_file_path];
        foreach ($sermon->thumbnail_candidates as $candidate) {
            $paths[] = $candidate['overlay_path'] ?? null;
            $paths[] = $candidate['card_path'] ?? null;
        }

        return array_values(array_unique(array_filter($paths, static fn (?string $path): bool => $path !== null && $path !== '')));
    }
}
