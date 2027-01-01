<?php

declare(strict_types=1);

namespace App\Services\Processing;

use App\Enums\SermonService;
use App\Services\Sermon\SermonFilenameParser;
use App\Traits\SanitizesLogData;
use Carbon\Carbon;
use FFMpeg\FFProbe;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Owenoj\LaravelGetId3\GetId3;

/**
 * @see SermonFilenameParser for the pure date/service inference rules this service delegates to.
 */

/**
 * Service for extracting sermon metadata from various media sources.
 *
 * This service implements a multi-layered extraction strategy for dates and
 * church services, using file metadata (FFprobe, GetID3), filename parsing,
 * and client-provided timestamps with cascading fallbacks to ensure metadata
 * is populated even when source data is incomplete.
 *
 * @phpstan-type Id3Metadata array{
 *     title: string|null,
 *     preacher: string|null,
 *     series: string|null,
 *     reference: string|null
 * }
 * @phpstan-type Id3MetadataExtended array{
 *     title: string|null,
 *     preacher: string|null,
 *     series: string|null,
 *     reference: string|null,
 *     date: string|null,
 *     duration: float|null
 * }
 */
class MetadataExtractionService
{
    use SanitizesLogData;

    public function __construct(
        private readonly SermonFilenameParser $filenameParser = new SermonFilenameParser,
    ) {}

    /**
     * Extract a sermon date from a filename using multiple regex patterns.
     *
     * @param  string  $filename  The filename to parse
     * @return Carbon The extracted date, or Carbon::today() as a final fallback
     */
    public function extractDateFromFilename(string $filename): Carbon
    {
        return $this->filenameParser->extractDateFromFilename($filename);
    }

    /**
     * Determine the sermon service based on a specific time of day.
     *
     * @param  Carbon  $time  The time to evaluate
     * @return SermonService The identified service
     */
    public function determineServiceFromTime(Carbon $time): SermonService
    {
        return $this->filenameParser->determineServiceFromTime($time);
    }

    /**
     * Determine the sermon service based on filename keywords and patterns.
     *
     * @param  string  $filename  The filename to scan
     * @return SermonService The identified service (defaults to Morning)
     */
    public function determineServiceFromFilename(string $filename): SermonService
    {
        return $this->filenameParser->determineServiceFromFilename($filename);
    }

    /**
     * Verify if the given year, month, and day form a valid calendar date.
     *
     * @param  int  $year  Four-digit year
     * @param  int  $month  Month (1-12)
     * @param  int  $day  Day (1-31)
     * @return bool True if the date is valid and within bounds
     */
    public function isValidDate(int $year, int $month, int $day): bool
    {
        return $this->filenameParser->isValidDate($year, $month, $day);
    }

    /**
     * Extract duration from GetID3 info array
     *
     * @param  array<string, mixed>  $info
     */
    private function extractDuration(array $info): ?float
    {
        // Try different possible locations for duration in the GetID3 info array
        if (isset($info['playtime_seconds']) && is_numeric($info['playtime_seconds'])) {
            return (float) $info['playtime_seconds'];
        }

        if (isset($info['audio']['playtime_seconds']) && is_numeric($info['audio']['playtime_seconds'])) {
            return (float) $info['audio']['playtime_seconds'];
        }

        return null;
    }

    /**
     * Extract date from video file metadata (creation date) with fallbacks.
     *
     * Cascading date extraction strategy:
     * 1. Video metadata creation_time tag: Primary source of truth for original
     *    capture time. Extracted via FFprobe.
     * 2. Filename parsing: Common for church recordings (e.g., "2024-01-15_morning.mp4").
     *    Wins over metadata if the metadata date is newer than the filename date,
     *    suggesting the metadata reflects a download/re-encode time.
     * 3. Client-provided file date: Fallback for browser uploads where JS
     *    provides the File.lastModified date (YYYY-MM-DD format).
     * 4. File timestamp: Fallback for non-HTTP uploads using the OS filemtime.
     * 5. Today's date: Final fallback to prevent processing failure.
     *
     * @param  UploadedFile|string  $file  UploadedFile or absolute file path
     * @param  string|null  $clientProvidedDate  Date provided from client-side JavaScript (YYYY-MM-DD format, File.lastModified)
     * @return Carbon The extracted date
     */
    public function extractDateFromVideo(UploadedFile|string $file, ?string $clientProvidedDate = null): Carbon
    {
        $filename = $file instanceof UploadedFile ? $file->getClientOriginalName() : basename($file);
        $clientDate = $this->parseClientProvidedDate($clientProvidedDate, $filename);

        try {
            $filePath = $file instanceof UploadedFile ? $file->getRealPath() : $file;
            $filenameDate = $this->filenameParser->tryExtractDateFromFilename($filename);

            if (! $filePath || ! file_exists($filePath)) {
                Log::warning('Video file not found for date extraction, using available fallbacks', $this->sanitizeArrayForLog([
                    'file_path' => is_string($filePath) ? $filePath : null,
                    'filename' => $filename,
                ]));

                return $filenameDate ?? $clientDate ?? $this->extractDateFromFilename($filename);
            }

            // Strategy 1: Video metadata (FFprobe)
            $metadataDate = $this->extractDateFromVideoMetadata($filePath);

            if ($metadataDate !== null) {
                // If the filename encodes a real date that is older than the metadata date,
                // the metadata is likely a download/re-encode timestamp — prefer the filename.
                if ($filenameDate !== null && $metadataDate->isAfter($filenameDate->copy()->endOfDay())) {
                    Log::info('Filename date preferred: metadata creation_time is newer', $this->sanitizeArrayForLog([
                        'filename' => $filename,
                        'filename_date' => $filenameDate->toDateString(),
                        'metadata_date' => $metadataDate->toDateString(),
                    ]));

                    return $filenameDate;
                }

                Log::info('Extracted creation date from video metadata tags', $this->sanitizeArrayForLog([
                    'filename' => $filename,
                    'metadata_date' => $metadataDate->toDateString(),
                ]));

                return $metadataDate;
            }

            // Strategy 2: Filename parsing
            if ($filenameDate !== null) {
                Log::info('Using filename date for video date extraction', $this->sanitizeArrayForLog([
                    'filename' => $filename,
                    'filename_date' => $filenameDate->toDateString(),
                ]));

                return $filenameDate;
            }

            // Strategy 3: Client-provided file date
            if ($clientDate !== null) {
                Log::info('Using client-provided file modification date', $this->sanitizeArrayForLog([
                    'filename' => $filename,
                    'parsed_date' => $clientDate->toDateString(),
                ]));

                return $clientDate;
            }

            // Strategy 4: File modification timestamp
            $fileTimestampDate = $this->extractDateFromFileTimestamp($filePath);

            if ($fileTimestampDate !== null) {
                Log::info('Using original file modification timestamp', $this->sanitizeArrayForLog([
                    'filename' => $filename,
                    'file_date' => $fileTimestampDate->toDateString(),
                ]));

                return $fileTimestampDate;
            }

            Log::info('No creation date in video metadata or file timestamp, falling back to filename', $this->sanitizeArrayForLog([
                'filename' => $filename,
            ]));

        } catch (\Exception $e) {
            Log::warning('Failed to extract date from video metadata, using filename fallback', $this->sanitizeArrayForLog([
                'filename' => $filename,
                'error' => $e->getMessage(),
            ]));
        }

        // Final fallback to filename extraction
        return $this->filenameParser->tryExtractDateFromFilename($filename) ?? $clientDate ?? $this->extractDateFromFilename($filename);
    }

    /**
     * Extract creation date from video metadata using FFprobe.
     */
    private function extractDateFromVideoMetadata(string $filePath): ?Carbon
    {
        try {
            $ffprobe = FFProbe::create([
                'ffmpeg.binaries' => config('media-processing.ffmpeg.ffmpeg_path'),
                'ffprobe.binaries' => config('media-processing.ffmpeg.ffprobe_path'),
            ]);

            $format = $ffprobe->format($filePath);
            $tags = $format->get('tags');

            if ($tags && isset($tags['creation_time'])) {
                return Carbon::parse($tags['creation_time']);
            }
        } catch (\Exception $e) {
            // Silently fail, cascading to next strategy
        }

        return null;
    }

    /**
     * Extract date from the file's modification timestamp if it differs significantly from now.
     */
    private function extractDateFromFileTimestamp(string $filePath): ?Carbon
    {
        $mtime = filemtime($filePath);

        if ($mtime === false) {
            return null;
        }

        $fileDate = Carbon::createFromTimestamp($mtime);

        // Only use file timestamp if it's reasonable (not just uploaded seconds ago)
        // and different from current date by at least one full day.
        if (abs($fileDate->diffInDays(Carbon::now())) >= 1) {
            return $fileDate;
        }

        return null;
    }

    private function parseClientProvidedDate(?string $clientProvidedDate, string $filename): ?Carbon
    {
        if (! filled($clientProvidedDate)) {
            return null;
        }

        try {
            return Carbon::parse($clientProvidedDate);
        } catch (\Exception $e) {
            Log::warning('Failed to parse client-provided date, falling back', $this->sanitizeArrayForLog([
                'filename' => $filename,
                'client_date' => (string) $clientProvidedDate,
                'error' => $e->getMessage(),
            ]));

            return null;
        }
    }

    /**
     * Extract ID3 metadata tags from audio file (title, artist/preacher, album/series, reference).
     *
     * @param  UploadedFile  $file  The uploaded audio file
     * @return Id3Metadata
     */
    public function extractId3Metadata(UploadedFile $file): array
    {
        try {
            $track = new GetId3($file);
            $info = $track->extractInfo();

            $title = $track->getTitle();
            $preacher = $track->getArtist();
            $series = $track->getAlbum();

            // Reference is typically stored in comments
            $reference = null;
            if (isset($info['comments']['comment'][0])) {
                $reference = $info['comments']['comment'][0];
            }

            Log::info('Extracted ID3 metadata from audio file', $this->sanitizeArrayForLog([
                'filename' => $file->getClientOriginalName(),
                'title' => (string) $title,
                'preacher' => (string) $preacher,
                'series' => (string) $series,
                'reference' => (string) $reference,
                'title_type' => gettype($title),
                'title_empty' => empty($title),
                'raw_info_keys' => array_keys($info),
            ]));

            return [
                'title' => $title ?: null,
                'preacher' => $preacher ?: null,
                'series' => $series ?: null,
                'reference' => $reference,
            ];
        } catch (\Exception $e) {
            Log::warning('Failed to extract ID3 metadata from audio file', $this->sanitizeArrayForLog([
                'filename' => $file->getClientOriginalName(),
                'error' => $e->getMessage(),
            ]));

            return [
                'title' => null,
                'preacher' => null,
                'series' => null,
                'reference' => null,
            ];
        }
    }

    /**
     * Extract explicitly embedded audio metadata from a filesystem path.
     *
     * @param  string  $filePath  Path to the audio file
     * @return Id3MetadataExtended
     */
    public function extractId3MetadataFromPath(string $filePath): array
    {
        try {
            $track = new GetId3($filePath);
            $info = $track->extractInfo();
            $comments = isset($info['comments']) && is_array($info['comments'])
                ? $info['comments']
                : [];

            return [
                'title' => $this->firstCommentValue($comments, 'title'),
                'preacher' => $this->firstCommentValue($comments, 'artist'),
                'series' => $this->firstCommentValue($comments, 'album'),
                'reference' => $this->firstCommentValue($comments, 'comment'),
                'date' => $this->firstCommentValue($comments, 'date') ?? $this->firstCommentValue($comments, 'year'),
                'duration' => $this->extractDuration($info),
            ];
        } catch (\Exception $e) {
            Log::warning('Failed to extract ID3 metadata from audio file path', $this->sanitizeArrayForLog([
                'filepath' => $filePath,
                'error' => $e->getMessage(),
            ]));

            return [
                'title' => null,
                'preacher' => null,
                'series' => null,
                'reference' => null,
                'date' => null,
                'duration' => null,
            ];
        }
    }

    /**
     * @param  array<string, mixed>  $comments
     */
    private function firstCommentValue(array $comments, string $key): ?string
    {
        $values = $comments[$key] ?? null;

        if (! is_array($values)) {
            return null;
        }

        $value = $values[0] ?? null;

        return filled($value) ? trim((string) $value) : null;
    }
}
