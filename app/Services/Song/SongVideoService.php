<?php

declare(strict_types=1);

namespace App\Services\Song;

use App\Enums\MediaOutputKind;
use App\Enums\SermonPublicationState;
use App\Enums\ServiceSectionPublicationStatus;
use App\Models\ChurchServiceItem;
use App\Models\ServiceSection;
use App\Models\Song;
use App\Models\SongVideo;
use App\Services\ChurchService\Structure\SongMusicalIntroduction;
use App\Services\HistoricMedia\HistoricStagingUrlGuard;
use App\Support\MediaAssetPath;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Service for managing the lifecycle of song video recordings.
 *
 * This service handles the storage, feature selection, and cleanup of video files
 * associated with individual songs. It supports both manual uploads from the admin
 * interface and automated extractions from church service recordings.
 */
class SongVideoService
{
    /**
     * Get the authenticated playback route for a song video.
     *
     * @param  SongVideo  $video  The video model to get the URL for
     * @return string The absolute URL to the playback gate
     */
    public function getVideoUrl(SongVideo $video): string
    {
        $disk = $this->assetDisk($video);
        HistoricStagingUrlGuard::assertAllowed($disk);

        return route('church.song-videos.show', $video);
    }

    /**
     * Retrieve the currently featured or primary video for a given song.
     *
     * @param  Song  $song  The song model
     * @return SongVideo|null The featured video if one exists
     */
    public function getDisplayVideoForSong(Song $song): ?SongVideo
    {
        return $song->displayVideo();
    }

    /**
     * Set a specific video as the featured video for its song.
     *
     * Only one video can be featured per song at a time. This method ensures
     * that any existing featured video for the same song is unfeatured.
     *
     * @param  SongVideo  $video  The video to feature
     */
    public function featureVideo(SongVideo $video): void
    {
        DB::transaction(function () use ($video): void {
            // Lock the song row to serialize concurrent feature operations,
            // preventing two simultaneous requests from both setting is_featured = true.
            Song::query()->lockForUpdate()->find($video->song_id);

            SongVideo::query()
                ->where('song_id', $video->song_id)
                ->where('is_featured', true)
                ->where('id', '!=', $video->id)
                ->update(['is_featured' => false]);

            $video->is_featured = true;
            $video->save();
        });
    }

    /**
     * Remove the featured status from a video.
     *
     * @param  SongVideo  $video  The video to unfeature
     */
    public function unfeatureVideo(SongVideo $video): void
    {
        $video->is_featured = false;
        $video->save();
    }

    /**
     * Delete a song video record and its corresponding file from storage.
     *
     * If the video was linked to a service section, that section is reset
     * to allow for potential re-extraction in the future.
     *
     * @param  SongVideo  $video  The video to delete
     */
    public function deleteVideo(SongVideo $video): void
    {
        $sectionId = $video->service_section_id;

        Storage::disk($this->assetDisk($video))->delete($video->video_file_path);
        $video->delete();

        if ($sectionId !== null) {
            $this->resetLinkedSectionForReExtraction($sectionId);
        }
    }

    /**
     * Create a new song video from a manual file upload.
     *
     * @param  Song  $song  The song the video belongs to
     * @param  UploadedFile  $file  The uploaded video file
     * @return SongVideo The newly created video record
     */
    public function createFromUpload(Song $song, UploadedFile $file): SongVideo
    {
        $storagePath = 'sermons/songs/'.$song->id.'/'.Str::ulid()->toBase32().'.mp4';

        $disk = $this->storageDisk();
        $stored = Storage::disk($disk)->putFileAs(
            dirname($storagePath),
            $file,
            basename($storagePath),
            ['visibility' => 'private'],
        );

        if ($stored === false) {
            throw new \RuntimeException('Unable to store private song video');
        }

        return SongVideo::query()->create([
            'song_id' => $song->id,
            'video_file_path' => $storagePath,
            'asset_disk' => $disk,
            'is_featured' => false,
        ]);
    }

    /**
     * Create a song video record from an automated extraction process.
     *
     * Links the video to the specific service section and processing run
     * from which it was extracted.
     *
     * @param  ServiceSection  $section  The service section the video was extracted from
     * @param  string  $videoPath  The path to the extracted video file in storage
     * @param  float|null  $clipSeconds  The length measured from the published file. The section
     *                                   span is only what was asked for, and copying it hid every
     *                                   clip that lost its opening; it stands in only when the file
     *                                   could not be measured.
     * @return SongVideo The newly created video record
     *
     * @throws \RuntimeException If the section does not have a linked song or church service item
     */
    public function createFromExtraction(ServiceSection $section, string $videoPath, ?float $clipSeconds = null): SongVideo
    {
        $item = $section->churchServiceItem;
        if (! $item instanceof ChurchServiceItem || $item->song_id === null) {
            throw new \RuntimeException('createFromExtraction requires a section with a linked ChurchServiceItem and song_id');
        }

        $processingLog = $section->processingLog;
        $churchService = $processingLog->churchService;

        $existing = SongVideo::query()->where('service_section_id', $section->id)->first();
        $attributes = [
            'is_featured' => $existing->is_featured ?? false,
            // E25: the pipeline sets it for an opening far quieter than the song; it never clears
            // a flag the clip already has, whether measured before or set by hand.
            'quiet_recording' => ($existing->quiet_recording ?? false) || SongMusicalIntroduction::opensOnQuietRecording($section),
            'song_id' => $item->song_id,
            'service_section_id' => $section->id,
            'church_service_id' => $processingLog->church_service_id,
            'video_file_path' => $videoPath,
            'media_kind' => $section->outputMediaKind() === MediaOutputKind::Audio ? MediaOutputKind::Audio : MediaOutputKind::Video,
            'mime_type' => $section->outputMediaKind() === MediaOutputKind::Audio ? 'audio/mpeg' : 'video/mp4',
            'asset_disk' => $this->storageDisk(),
            'duration' => $clipSeconds ?? $section->duration,
            'recorded_date' => $churchService?->date,
            'publication_state' => SermonPublicationState::Published,
        ];

        if ($processingLog->historic_import_operation_id !== null || MediaAssetPath::holdingDisk() !== null) {
            $attributes['publication_state'] = SermonPublicationState::Quarantined;
            $attributes['historic_import_operation_id'] = $processingLog->historic_import_operation_id;
        }

        return SongVideo::query()->updateOrCreate(['service_section_id' => $section->id], $attributes);
    }

    /**
     * Release a section's song videos that are not of the song it now holds; null releases them all.
     *
     * The binding goes and the single-copy published or quarantined file stays. A section that
     * changed song kept the old song's clip: 17 historic sections did, 1096's "Christ is risen"
     * showing "I Know That My Redeemer" (2026-10-24).
     */
    public function releaseFromSection(int $sectionId, ?int $keepSongId = null): int
    {
        return SongVideo::query()
            ->where('service_section_id', $sectionId)
            ->when($keepSongId !== null, static fn ($query) => $query->where('song_id', '!=', $keepSongId))
            ->update([
                'service_section_id' => null,
                'publication_state' => SermonPublicationState::Quarantined,
            ]);
    }

    private function resetLinkedSectionForReExtraction(int $sectionId): void
    {
        $section = ServiceSection::query()->find($sectionId);
        if (! $section instanceof ServiceSection) {
            return;
        }

        if ($section->publication_status !== ServiceSectionPublicationStatus::Published) {
            return;
        }

        $section->publication_status = ServiceSectionPublicationStatus::NotApplicable;
        $section->published_at = null;
        $section->published_sermon_id = null;
        $section->save();
    }

    /** New local song files must stay outside the web-served public disk. */
    public function storageDisk(): string
    {
        $disk = $this->sermonDisk();

        return $disk === 'public' ? 'local' : $disk;
    }

    private function sermonDisk(): string
    {
        return (string) config('media-processing.storage.sermon_disk', config('filesystems.default', 'local'));
    }

    public function assetDisk(SongVideo $video): string
    {
        return filled($video->asset_disk) ? (string) $video->asset_disk : $this->sermonDisk();
    }
}
