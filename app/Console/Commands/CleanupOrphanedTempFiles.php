<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\ProcessingStatus;
use App\Models\MediaProcessingLog;
use App\Services\HistoricMedia\HistoricReviewSourceReclaimer;
use App\Services\Media\Thumbnail\ThumbnailGenerationService;
use App\Services\Media\Video\VideoExtractionService;
use App\Services\Media\Video\VideoStorageService;
use App\Support\Path;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Number;

class CleanupOrphanedTempFiles extends Command
{
    /**
     * The name and signature of the console command.
     */
    protected $signature = 'media:cleanup-temp-files
                          {--hours=24 : Delete files older than this many hours}
                          {--dry-run : Show what would be deleted without actually deleting}';

    /**
     * The console command description.
     */
    protected $description = 'Clean up orphaned temporary files from media processing';

    /**
     * Execute the console command.
     */
    public function handle(HistoricReviewSourceReclaimer $historicReviewSourceReclaimer, VideoStorageService $videoStorage): int
    {
        if (config('media-processing.processing.pause_temporary_file_cleanup')) {
            $this->warn('Temporary file cleanup is paused (MEDIA_PAUSE_TEMP_FILE_CLEANUP); nothing was deleted.');

            return self::SUCCESS;
        }

        $hours = (int) $this->option('hours');
        $dryRun = $this->option('dry-run');
        $cutoffTime = now()->subHours($hours);

        $this->info("Cleaning up temporary files older than {$hours} hours (cutoff: {$cutoffTime->toDateTimeString()})");

        if ($dryRun) {
            $this->warn('DRY RUN MODE - No files will be deleted');
        }

        $protectedPaths = $this->loadProtectedPaths();

        $totalDeleted = 0;
        $totalSkipped = 0;
        $totalSize = 0;

        // Clean up livestream/temp directory
        $this->info('');
        $this->info('Cleaning livestream/temp directory...');
        [$deleted, $skipped, $size] = $this->cleanupDirectory('livestream/temp', $cutoffTime, $dryRun, $protectedPaths);
        $totalDeleted += $deleted;
        $totalSkipped += $skipped;
        $totalSize += $size;

        // Clean up livewire-tmp directory (Livewire's default temp uploads)
        $this->info('');
        $this->info('Cleaning livewire-tmp directory...');
        [$deleted, $skipped, $size] = $this->cleanupDirectory('livewire-tmp', $cutoffTime, $dryRun, $protectedPaths);
        $totalDeleted += $deleted;
        $totalSkipped += $skipped;
        $totalSize += $size;

        // Clean up temp/livewire-upload directory (used by MediaUpload component)
        $this->info('');
        $this->info('Cleaning temp/livewire-upload directory...');
        [$deleted, $skipped, $size] = $this->cleanupDirectory('temp/livewire-upload', $cutoffTime, $dryRun, $protectedPaths);
        $totalDeleted += $deleted;
        $totalSkipped += $skipped;
        $totalSize += $size;

        // Clean up temp/thumbnails directory (used by ThumbnailGenerationService for S3 video downloads)
        $this->info('');
        $this->info('Cleaning temp/thumbnails directory...');
        [$deleted, $skipped, $size] = $this->cleanupDirectory('temp/thumbnails', $cutoffTime, $dryRun, $protectedPaths);
        $totalDeleted += $deleted;
        $totalSkipped += $skipped;
        $totalSize += $size;

        // Clean up temp/audio_extraction directory (used by VideoExtractionService)
        $this->info('');
        $this->info('Cleaning temp/audio_extraction directory...');
        [$deleted, $skipped, $size] = $this->cleanupDirectory('temp/audio_extraction', $cutoffTime, $dryRun, $protectedPaths);
        $totalDeleted += $deleted;
        $totalSkipped += $skipped;
        $totalSize += $size;

        // Clean up temp/video-processing directory (used by UnifiedMediaProcessor)
        $this->info('');
        $this->info('Cleaning temp/video-processing directory...');
        [$deleted, $skipped, $size] = $this->cleanupDirectory('temp/video-processing', $cutoffTime, $dryRun, $protectedPaths);
        $totalDeleted += $deleted;
        $totalSkipped += $skipped;
        $totalSize += $size;

        // Clean up temp/audio-validation directory (used by ValidateAudioFile job)
        $this->info('');
        $this->info('Cleaning temp/audio-validation directory...');
        [$deleted, $skipped, $size] = $this->cleanupDirectory('temp/audio-validation', $cutoffTime, $dryRun, $protectedPaths);
        $totalDeleted += $deleted;
        $totalSkipped += $skipped;
        $totalSize += $size;

        // Clean up temp directory (general temp files, only direct children to avoid recursion)
        $this->info('');
        $this->info('Cleaning temp directory (direct files only)...');
        [$deleted, $skipped, $size] = $this->cleanupDirectory('temp', $cutoffTime, $dryRun, $protectedPaths, 1);
        $totalDeleted += $deleted;
        $totalSkipped += $skipped;
        $totalSize += $size;

        $this->info('');
        $this->info('Removing the recordings of runs that failed or were cancelled too long ago...');
        [$deleted, $size] = $this->removeExpiredRecordings($videoStorage, $dryRun, $protectedPaths);
        $totalDeleted += $deleted;
        $totalSize += $size;

        $this->info('');
        $this->info('Reclaiming resolved historic review sources...');
        $historicReviewSources = $historicReviewSourceReclaimer->sweep($dryRun);
        $totalDeleted += $historicReviewSources['deleted'];
        $totalSkipped += $historicReviewSources['skipped'];
        $totalSize += $historicReviewSources['bytes'];

        $historicFiles = $dryRun
            ? $historicReviewSources['eligible']
            : $historicReviewSources['deleted'];
        $historicVerb = $dryRun ? 'Would delete' : 'Deleted';

        if ($historicFiles === 0) {
            $this->line('  No resolved historic review sources found.');
        } else {
            $this->line(sprintf(
                '  %s %d resolved historic review source(s) (%s).',
                $historicVerb,
                $historicFiles,
                Number::fileSize($historicReviewSources['bytes'], precision: 2),
            ));
        }

        $this->info('');
        $this->info('========================================');
        $totalSizeDisplay = Number::fileSize($totalSize, precision: 2);

        if ($dryRun) {
            $this->info("Would delete {$totalDeleted} files ({$totalSizeDisplay})");
        } else {
            $this->info("Deleted {$totalDeleted} files ({$totalSizeDisplay})");
        }

        if ($totalSkipped > 0) {
            $this->warn("Skipped {$totalSkipped} file(s) protected by active processing logs or unresolved review obligations");
        }
        $this->info('========================================');

        // Log the cleanup
        if (! $dryRun) {
            Log::info('Orphaned temp files cleaned up', [
                'files_deleted' => $totalDeleted,
                'files_skipped' => $totalSkipped,
                'size_bytes' => $totalSize,
                'size_display' => $totalSizeDisplay,
                'cutoff_hours' => $hours,
                'cutoff_time' => $cutoffTime->toDateTimeString(),
                'historic_review_sources' => $historicReviewSources,
            ]);
        }

        return Command::SUCCESS;
    }

    /**
     * Build a set of file paths that must not be deleted because they are
     * referenced by active processing logs, by a run that stopped recently enough
     * to be retried, or by any unresolved review obligation.
     *
     * @return array<string, true>
     */
    private function loadProtectedPaths(): array
    {
        /** @var array<string, true> $paths */
        $paths = MediaProcessingLog::query()
            ->withUnresolvedReviewObligation()
            ->whereNotNull('source_file_path')
            ->pluck('source_file_path')
            ->filter()
            ->mapWithKeys(fn (string $path): array => [$path => true])
            ->all();

        // The files a held recording was uploaded in stay as long as it does.
        $uploadedInParts = MediaProcessingLog::query()
            ->withUnresolvedReviewObligation()
            ->whereNotNull('processing_metadata->'.MediaProcessingLog::RECORDED_PARTS_KEY)
            ->lazyById(100);

        foreach ($uploadedInParts as $run) {
            $paths += array_fill_keys($run->recordedParts()?->paths() ?? [], true);
        }

        // A retry can resume partway and read any of the run's working files, not only its recording.
        $retryable = MediaProcessingLog::query()
            ->where(function (Builder $query): void {
                $query->whereIn('status', [
                    ProcessingStatus::Pending->value,
                    ProcessingStatus::Started->value,
                    ProcessingStatus::Processing->value,
                ])->orWhere(fn (Builder $query): Builder => $this->stoppedRuns($query, '>='));
            })
            ->lazyById(100);

        foreach ($retryable as $run) {
            $paths += array_fill_keys($run->temporaryFilePaths(), true);
        }

        return $paths;
    }

    /**
     * Failed and cancelled runs that stopped before or since the retention cutoff. A hold and an
     * audio or direct video failure record no finish time, so their last change stands in for it.
     *
     * @param  Builder<MediaProcessingLog>  $query
     * @param  '>='|'<'  $operator
     * @return Builder<MediaProcessingLog>
     */
    private function stoppedRuns(Builder $query, string $operator): Builder
    {
        return $query
            ->whereIn('status', [ProcessingStatus::Failed->value, ProcessingStatus::Cancelled->value])
            ->whereRaw("COALESCE(completed_at, updated_at) {$operator} ?", [
                now()->subDays((int) config('media-processing.processing.failed_recording_retention_days')),
            ]);
    }

    /**
     * Remove what a stopped service run kept for a retry, once that is no longer likely. It works from
     * the runs, because their files can lie outside the directories swept above. Historic sources have
     * their own custody rules ({@see HistoricReviewSourceReclaimer}).
     *
     * @param  array<string, true>  $protectedPaths
     * @return array{0: int, 1: int} [files_deleted, total_size_bytes]
     */
    private function removeExpiredRecordings(VideoStorageService $videoStorage, bool $dryRun, array $protectedPaths): array
    {
        $disk = Storage::disk((string) config('media-processing.storage.temp_disk', 'local'));
        $deletedCount = 0;
        $totalSize = 0;

        /** @return Builder<MediaProcessingLog> */
        $expired = fn (): Builder => $this->stoppedRuns(MediaProcessingLog::query(), '<')
            ->segmentationPipeline()
            ->whereNull('historic_import_operation_id')
            ->whereNull('processing_metadata->historic_import->job_key')
            ->whereNotIn('id', MediaProcessingLog::query()->withUnresolvedReviewObligation()->select('id'));

        foreach ($expired()->pluck('id') as $id) {
            // Read again here: a retry may have started since the list was made.
            $run = $expired()->whereKey($id)->first();

            foreach ($run?->temporaryFilePaths() ?? [] as $path) {
                if (isset($protectedPaths[$path]) || Path::isUnsafe($path) || ! $disk->exists($path)) {
                    continue;
                }

                $size = $disk->size($path);
                $totalSize += $size;
                $display = Number::fileSize($size, precision: 2);

                if ($dryRun) {
                    $this->line("  [DRY RUN] Would delete: {$path} ({$display})");

                    continue;
                }

                $videoStorage->cleanupTemporaryFiles([$path]);
                $deletedCount++;
                $this->line("  Deleted: {$path} ({$display})");
            }
        }

        return [$deletedCount, $totalSize];
    }

    /**
     * Clean up files in a specific directory, skipping any paths referenced
     * by active processing logs.
     *
     * @param  array<string, true>  $protectedPaths
     * @return array{0: int, 1: int, 2: int} [files_deleted, files_skipped, total_size_bytes]
     */
    private function cleanupDirectory(string $directory, Carbon $cutoffTime, bool $dryRun, array $protectedPaths, int $depth = 0): array
    {
        $disk = Storage::disk('local');
        $deletedCount = 0;
        $skippedCount = 0;
        $totalSize = 0;

        try {
            if (! $disk->exists($directory)) {
                $this->line("  Directory does not exist: {$directory}");

                return [0, 0, 0];
            }

            // Get files in the directory (optionally recursive)
            $files = $depth > 0 ? $disk->files($directory) : $disk->allFiles($directory);

            foreach ($files as $file) {
                try {
                    $lastModified = $disk->lastModified($file);
                    $fileTime = Carbon::createFromTimestamp($lastModified);

                    if (! $fileTime->lt($cutoffTime)) {
                        continue;
                    }

                    if (isset($protectedPaths[$file])) {
                        $this->warn("  Skipped (active log): {$file}");
                        Log::warning('Temp file cleanup skipped: file is referenced by an active processing log', [
                            'file' => $file,
                        ]);
                        $skippedCount++;

                        continue;
                    }

                    $fileSize = $disk->size($file);
                    $totalSize += $fileSize;

                    $fileSizeDisplay = Number::fileSize($fileSize, precision: 2);
                    $age = $fileTime->diffForHumans();

                    if ($dryRun) {
                        $this->line("  [DRY RUN] Would delete: {$file} ({$fileSizeDisplay}, {$age})");
                    } else {
                        $disk->delete($file);
                        $deletedCount++;
                        $this->line("  Deleted: {$file} ({$fileSizeDisplay}, {$age})");
                    }
                } catch (\Exception $e) {
                    $this->error("  Failed to process file {$file}: {$e->getMessage()}");
                }
            }

            if ($deletedCount === 0 && $skippedCount === 0 && count($files) === 0) {
                $this->line("  No files found in {$directory}");
            } elseif ($deletedCount === 0 && $skippedCount === 0) {
                $this->line("  No files older than cutoff time in {$directory}");
            }
        } catch (\Exception $e) {
            $this->error("  Failed to clean directory {$directory}: {$e->getMessage()}");
        }

        return [$deletedCount, $skippedCount, $totalSize];
    }
}
