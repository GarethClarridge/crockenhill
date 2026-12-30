<?php

declare(strict_types=1);

namespace App\Services\Media\Audio;

use App\Models\MediaProcessingLog;
use App\Traits\SanitizesLogData;
use Exception;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

class TranscriptStorageService
{
    use SanitizesLogData;

    private const TRANSCRIPT_DIRECTORY = 'transcripts';

    /** @var array<int, string>|null */
    private ?array $transcriptReadDisks = null;

    /**
     * Store transcript content to file
     *
     * @param  int  $sermonId  The sermon ID
     * @param  string  $transcript  The transcript content
     * @return string The file path where transcript was stored
     *
     * @throws Exception When storage fails
     */
    public function storeTranscript(int $sermonId, string $transcript): string
    {
        $filePath = self::TRANSCRIPT_DIRECTORY.'/'.$this->getTranscriptFilename($sermonId);
        $directory = self::TRANSCRIPT_DIRECTORY;
        $disk = $this->transcriptDisk();
        $storage = Storage::disk($disk);

        try {
            // Ensure transcript directory exists
            if (! $storage->exists($directory)) {
                $storage->makeDirectory($directory);
                Log::info('Created transcript directory', $this->sanitizeArrayForLog([
                    'directory' => $directory,
                    'disk' => $disk,
                ]));
            }

            // Store the transcript
            $success = $storage->put($filePath, $transcript);

            if (! $success) {
                throw new Exception('Failed to write transcript to storage');
            }

            Log::info('Transcript stored successfully', $this->sanitizeArrayForLog([
                'sermon_id' => $sermonId,
                'file_path' => $filePath,
                'disk' => $disk,
                'size' => strlen($transcript),
            ]));

            return $filePath;
        } catch (Exception $e) {
            Log::error('Failed to store transcript', $this->sanitizeArrayForLog([
                'sermon_id' => $sermonId,
                'file_path' => $filePath,
                'disk' => $disk,
                'error' => $e->getMessage(),
                'trace' => $this->sanitizeStackTrace($e->getTraceAsString()),
            ]));
            throw new Exception("Failed to store transcript for sermon {$sermonId}: ".$e->getMessage());
        }
    }

    /**
     * Retrieve transcript content from storage
     *
     * @param  int  $sermonId  The sermon ID
     * @return string|null The transcript content or null if not found
     */
    public function getTranscript(int $sermonId): ?string
    {
        $filename = $this->getTranscriptFilename($sermonId);
        $filePath = self::TRANSCRIPT_DIRECTORY.'/'.$filename;
        $disk = $this->transcriptDisk();
        $storage = Storage::disk($disk);

        if (! $storage->exists($filePath)) {
            Log::info('Transcript file not found', $this->sanitizeArrayForLog([
                'sermon_id' => $sermonId,
                'file_path' => $filePath,
                'disk' => $disk,
            ]));

            return null;
        }

        try {
            $content = $storage->get($filePath);

            if (! is_string($content)) {
                return null;
            }

            Log::info('Transcript retrieved successfully', $this->sanitizeArrayForLog([
                'sermon_id' => $sermonId,
                'file_path' => $filePath,
                'disk' => $disk,
                'size' => strlen($content),
            ]));

            return $content;
        } catch (Exception $e) {
            Log::error('Failed to retrieve transcript', $this->sanitizeArrayForLog([
                'sermon_id' => $sermonId,
                'file_path' => $filePath,
                'disk' => $disk,
                'error' => $e->getMessage(),
                'trace' => $this->sanitizeStackTrace($e->getTraceAsString()),
            ]));

            return null;
        }
    }

    /**
     * Check if transcript exists for a sermon
     *
     * @param  int  $sermonId  The sermon ID
     * @return bool True if transcript exists
     */
    public function transcriptExists(int $sermonId): bool
    {
        $filename = $this->getTranscriptFilename($sermonId);
        $filePath = self::TRANSCRIPT_DIRECTORY.'/'.$filename;

        return Storage::disk($this->transcriptDisk())->exists($filePath);
    }

    /**
     * Delete transcript file for a sermon
     *
     * @param  int  $sermonId  The sermon ID
     * @return bool True if deleted or didn't exist
     */
    public function deleteTranscript(int $sermonId): bool
    {
        $filename = $this->getTranscriptFilename($sermonId);
        $filePath = self::TRANSCRIPT_DIRECTORY.'/'.$filename;
        $disk = $this->transcriptDisk();
        $storage = Storage::disk($disk);

        if (! $storage->exists($filePath)) {
            Log::info('Transcript file does not exist, nothing to delete', $this->sanitizeArrayForLog([
                'sermon_id' => $sermonId,
                'file_path' => $filePath,
                'disk' => $disk,
            ]));

            return true;
        }

        try {
            $success = $storage->delete($filePath);

            if ($success) {
                Log::info('Transcript deleted successfully', $this->sanitizeArrayForLog([
                    'sermon_id' => $sermonId,
                    'file_path' => $filePath,
                    'disk' => $disk,
                ]));
            } else {
                Log::warning('Failed to delete transcript file', $this->sanitizeArrayForLog([
                    'sermon_id' => $sermonId,
                    'file_path' => $filePath,
                    'disk' => $disk,
                ]));
            }

            return $success;
        } catch (Exception $e) {
            Log::error('Error deleting transcript', $this->sanitizeArrayForLog([
                'sermon_id' => $sermonId,
                'file_path' => $filePath,
                'disk' => $disk,
                'error' => $e->getMessage(),
                'trace' => $this->sanitizeStackTrace($e->getTraceAsString()),
            ]));

            return false;
        }
    }

    /**
     * Clean up transcript files on processing failure
     *
     * @param  int  $sermonId  The sermon ID
     */
    public function cleanupOnFailure(int $sermonId): void
    {
        Log::info('Cleaning up transcript files after processing failure', $this->sanitizeArrayForLog([
            'sermon_id' => $sermonId,
        ]));

        $this->deleteTranscript($sermonId);
    }

    /**
     * Get the transcript filename for a sermon
     *
     * @param  int  $sermonId  The sermon ID
     * @return string The filename
     */
    private function getTranscriptFilename(int $sermonId): string
    {
        return "sermon_{$sermonId}.md";
    }

    /**
     * Get the full transcript file path for a sermon
     *
     * @param  int  $sermonId  The sermon ID
     * @return string The full file path
     */
    public function getTranscriptPath(int $sermonId): string
    {
        $filename = $this->getTranscriptFilename($sermonId);

        return self::TRANSCRIPT_DIRECTORY.'/'.$filename;
    }

    /**
     * Read transcript content from a given path, trying all candidate read disks in priority order.
     *
     * When $ownerDisk is given — a sermon's own `asset_disk`, e.g. a historic
     * sermon's quarantine disk — it is checked first. That is where a promoted
     * historic transcript actually lives once its staging batch has been
     * cleaned up, and the fixed candidate list below has no way to know about
     * it: `historic_quarantine` is per-operation, not a static config value.
     * The candidate list is still tried afterwards, so a transcript with no
     * owning disk is unaffected and one whose owning disk turned out wrong is
     * still found.
     *
     * @param  string  $transcriptPath  The storage path to the transcript file
     * @param  string|null  $ownerDisk  The asset's own disk, checked before the generic candidates
     * @return string|null The transcript content, or null if not found on any disk
     */
    public function readTranscriptFromPath(string $transcriptPath, ?string $ownerDisk = null): ?string
    {
        $path = trim($transcriptPath);

        if ($path === '') {
            return null;
        }

        $disk = $this->locateTranscriptDisk($path, $ownerDisk);

        return $disk === null ? null : $this->readFromDisk($disk, $path);
    }

    private function readFromDisk(string $disk, string $path): ?string
    {
        try {
            $content = Storage::disk($disk)->get($path);

            return is_string($content) ? $content : null;
        } catch (Exception $e) {
            Log::warning('Failed to read transcript from disk', $this->sanitizeArrayForLog([
                'disk' => $disk,
                'transcript_file_path' => $path,
                'error' => $e->getMessage(),
                'trace' => $this->sanitizeStackTrace($e->getTraceAsString()),
            ]));

            return null;
        }
    }

    /**
     * Read the copy of a transcript whose content is the one recorded, wherever it sits.
     *
     * While a sermon is being cut again two copies share one path: the new one on the transcript
     * disk and the one it replaces on the sermon's own disk, which {@see self::readTranscriptFromPath()}
     * tries first. No order of disks is right in both that case and a repair made in place, so the
     * content decides. With no record, or no copy that matches it, the usual order stands.
     */
    public function readRecordedTranscript(string $transcriptPath, ?string $ownerDisk, ?string $contentHash): ?string
    {
        foreach ($contentHash === null ? [] : array_unique([$ownerDisk, ...$this->getTranscriptReadDisks()]) as $disk) {
            $content = blank($disk) ? null : $this->readFromDisk($disk, trim($transcriptPath));

            if ($content !== null && MediaProcessingLog::hashTranscriptContent($content) === $contentHash) {
                return $content;
            }
        }

        return $this->readTranscriptFromPath($transcriptPath, $ownerDisk);
    }

    /**
     * The disk a stored transcript actually lives on, or null if no candidate holds it.
     *
     * A repair has to write back to the disk it read from. `storeTranscript()`
     * always writes to the *configured* transcript disk, which for a promoted
     * historic sermon is not where its transcript sits — that is the staging
     * batch, and writing there would orphan the new text while the sermon's
     * recorded path still pointed at the quarantine copy. Resolving the disk
     * separately lets a caller repair a transcript in place.
     *
     * @param  string  $transcriptPath  The storage path to the transcript file
     * @param  string|null  $ownerDisk  The asset's own disk, checked before the generic candidates
     */
    public function locateTranscriptDisk(string $transcriptPath, ?string $ownerDisk = null): ?string
    {
        $path = trim($transcriptPath);

        if ($path === '') {
            return null;
        }

        $ownerDisk = trim((string) $ownerDisk);
        $disks = $ownerDisk === ''
            ? $this->getTranscriptReadDisks()
            : array_unique([$ownerDisk, ...$this->getTranscriptReadDisks()]);

        foreach ($disks as $disk) {
            try {
                if (Storage::disk($disk)->exists($path)) {
                    return $disk;
                }
            } catch (Exception $e) {
                Log::warning('Failed to check transcript disk', $this->sanitizeArrayForLog([
                    'disk' => $disk,
                    'transcript_file_path' => $path,
                    'error' => $e->getMessage(),
                    'trace' => $this->sanitizeStackTrace($e->getTraceAsString()),
                ]));
            }
        }

        return null;
    }

    /**
     * Get the ordered list of disks to try when reading a transcript.
     *
     * Performance Optimization: Memoize the list of disks to avoid redundant config() calls
     * and array operations during high-frequency transcript lookups.
     *
     * @return array<int, string>
     */
    public function getTranscriptReadDisks(): array
    {
        if ($this->transcriptReadDisks !== null) {
            return $this->transcriptReadDisks;
        }

        $transcriptDisk = (string) config('media-processing.storage.transcript_disk', '');
        $sermonDisk = (string) config('media-processing.storage.sermon_disk', '');
        $defaultDisk = (string) config('filesystems.default', '');

        $diskCandidates = [
            $transcriptDisk,
            $sermonDisk,
            $defaultDisk,
            'local',
            'public',
        ];

        if (is_string(config('filesystems.disks.do_spaces.bucket')) && config('filesystems.disks.do_spaces.bucket') !== '') {
            $diskCandidates[] = 'do_spaces';
        }

        $this->transcriptReadDisks = array_values(array_filter(array_unique($diskCandidates), fn (string $disk): bool => $disk !== ''));

        return $this->transcriptReadDisks;
    }

    private function transcriptDisk(): string
    {
        return (string) config('media-processing.storage.transcript_disk', config('media-processing.storage.sermon_disk', config('filesystems.default', 'public')));
    }
}
