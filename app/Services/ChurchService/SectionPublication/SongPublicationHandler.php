<?php

declare(strict_types=1);

namespace App\Services\ChurchService\SectionPublication;

use App\Actions\MarkPlayedRecordingSongs;
use App\Contracts\SectionPublicationHandler;
use App\Data\ServiceSectionMetadata;
use App\Enums\AudioProfile;
use App\Enums\MediaOutputKind;
use App\Enums\SermonPublicationState;
use App\Enums\ServiceSectionPublicationStatus;
use App\Models\ChurchServiceItem;
use App\Models\ServiceSection;
use App\Models\SongVideo;
use App\Services\ChurchService\ExtractedSectionMediaChecker;
use App\Services\ChurchService\ServiceSectionPublicationTransitionService;
use App\Services\HistoricMedia\HistoricAssetPromotion;
use App\Services\Media\Audio\SectionAudioTreatment;
use App\Services\Media\ExtractedMediaDurationProbe;
use App\Services\Media\RecordedVideoOutput;
use App\Services\Processing\StorageAdapterHelper;
use App\Services\Song\SongVideoService;
use App\Support\MediaProcessingVersion;
use App\Support\PublicationCandidate;
use App\Traits\SanitizesLogData;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Handler for publishing song segments extracted from livestreams.
 *
 * The candidate clip is cut with the music profile's sound (§6.3), so publishing
 * promotes it unchanged to private song storage, where it is linked to a
 * canonical Song model.
 */
class SongPublicationHandler implements SectionPublicationHandler
{
    use SanitizesLogData;

    /** The key under `song_video_extraction` naming the bytes a republication may put in quarantine. */
    public const string PROMOTION_REPLACEMENT = 'promotion_replacement';

    /**
     * @param  SongVideoService  $songVideoService  Service for managing song video records
     * @param  ServiceSectionPublicationTransitionService  $publicationTransitions  Service for managing section state transitions
     * @param  StorageAdapterHelper  $storageHelper  Service for cross-disk storage operations
     * @param  SongPublicationReviewPolicy  $reviewPolicy  Names the doubts that stop a clip publishing itself
     * @param  UnrecordedSong  $unrecordedSong  Finds a song the recording never captured, which makes no clip
     */
    public function __construct(
        private readonly SongVideoService $songVideoService,
        private readonly ServiceSectionPublicationTransitionService $publicationTransitions,
        private readonly StorageAdapterHelper $storageHelper,
        private readonly SongPublicationReviewPolicy $reviewPolicy,
        private readonly ExtractedMediaDurationProbe $durationProbe,
        private readonly UnrecordedSong $unrecordedSong,
    ) {}

    /**
     * {@inheritDoc}
     */
    public function requiresAudioExtraction(): bool
    {
        return false;
    }

    public function audioProfile(): AudioProfile
    {
        return AudioProfile::Music;
    }

    /**
     * {@inheritDoc}
     */
    public function hasReusableExtractedMedia(ServiceSection $section): bool
    {
        $report = $section->metadata?->raw['publication_candidate_extraction']['audio_treatment'] ?? null;
        if (is_array($report) && SectionAudioTreatment::musicPeakRetryGain($report) !== null) {
            return false;
        }

        return app(ExtractedSectionMediaChecker::class)->hasExtractedMedia($section, $this->requiresAudioExtraction())
            && ! $this->refusedAtTheBarePath($section);
    }

    /**
     * Whether the section's cut waits on staging at its bare path, where quarantine already keeps a different cut
     * and nothing authorises replacing it: promotion refuses it, so reusing it would refuse it again. The cut kept
     * there sits beside the song's own-path cuts (2026-12-14) or belongs to a publication since withdrawn (731 and
     * 3447, 2026-12-15).
     */
    private function refusedAtTheBarePath(ServiceSection $section): bool
    {
        $path = $section->extracted_video_path;
        $quarantine = config('media-processing.storage.historic_quarantine_disk');
        $item = $section->churchServiceItem;

        if (! is_string($path) || ! is_string($quarantine) || $quarantine === '' || $item === null
            || $section->extractedAssetDisk() === $quarantine) {
            return false;
        }

        $barePath = 'sermons/songs/'.$item->song_id.'/'.$section->id.'.'.pathinfo($path, PATHINFO_EXTENSION);

        return $path === $barePath
            && Storage::disk($quarantine)->exists($barePath)
            && ($this->keepsCutsBesideTheBarePath($section, $barePath) || ! $this->mayReplaceAtTheBarePath($section, $barePath));
    }

    /** Whether this section's own publication recorded the authority to replace the cut quarantine keeps at its bare path. */
    private function mayReplaceAtTheBarePath(ServiceSection $section, string $barePath): bool
    {
        $authority = $section->metadata?->raw['song_video_extraction'][self::PROMOTION_REPLACEMENT] ?? null;

        return is_array($authority) && ($authority['path'] ?? null) === $barePath;
    }

    /**
     * Whether quarantine keeps a cut at the bare path that no live publication of this song stands on: the song's
     * video is not the promoted file there, because it was withdrawn or its publication was refused at promotion
     * (731 and 3447, published in September, withdrawn, re-cut 2026-12-15). Republishing there would replace a
     * kept cut, so the re-cut publishes beside it.
     */
    private function barePathKeepsAnotherCut(ServiceSection $section, string $barePath): bool
    {
        $quarantine = config('media-processing.storage.historic_quarantine_disk');
        if (! is_string($quarantine) || $quarantine === '' || ! Storage::disk($quarantine)->exists($barePath)) {
            return false;
        }
        $video = SongVideo::query()->where('service_section_id', $section->id)->first(['video_file_path', 'asset_disk']);

        return $video === null || $video->video_file_path !== $barePath || $video->asset_disk !== $quarantine;
    }

    /**
     * Determine if a song section can enter publication preparation.
     *
     * Confirmed and inferred matches with a linked canonical Song record can be
     * prepared. The review policy keeps inferred matches from being published
     * automatically. A song the recording never captured keeps its place in the
     * order of service but makes no clip (operator 11-04, {@see UnrecordedSong}), and
     * so does a played recording (register S18, {@see MarkPlayedRecordingSongs}).
     *
     * @param  ServiceSection  $section  The section to evaluate
     * @return bool True if the section is linked to a valid song
     */
    public function isEligible(ServiceSection $section): bool
    {
        if (! $section->hasConfirmedSongMatch() && ! $section->hasInferredSongMatch()) {
            return false;
        }

        if ($section->isPlayedRecording()) {
            return false;
        }

        $item = $section->churchServiceItem;

        return $item !== null && $item->song_id !== null && $this->unrecordedSong->observe($section) === null;
    }

    /**
     * {@inheritDoc}
     */
    public function afterExtraction(ServiceSection $section): void
    {
        // No post-extraction enrichment needed for songs.
    }

    /**
     * A whole, singular, corroborated song clip publishes itself; anything the
     * review policy can name a doubt about reaches a person first, with the
     * doubt recorded on the section so they can see what it was.
     */
    public function requiresApproval(ServiceSection $section): bool
    {
        $assessment = $this->reviewPolicy->assess($section);
        $reasons = $assessment['reasons'];
        $existingMetadata = $section->metadata?->toArray() ?? [];
        $metadata = $existingMetadata;
        $metadata[SongPublicationBoundaryEvidenceService::METADATA_KEY] = $assessment['boundary_evidence'];

        if ($reasons !== []) {
            $existingReview = $metadata['song_publication_review'] ?? null;
            $decidedAt = is_array($existingReview)
                && ($existingReview['reasons'] ?? null) === $reasons
                && is_string($existingReview['decided_at'] ?? null)
                ? $existingReview['decided_at']
                : now()->toISOString();

            $metadata['song_publication_review'] = [
                'reasons' => $reasons,
                'decided_at' => $decidedAt,
            ];
        } else {
            unset($metadata['song_publication_review']);
        }

        $boundaryChanged = ($existingMetadata[SongPublicationBoundaryEvidenceService::METADATA_KEY] ?? null)
            != $metadata[SongPublicationBoundaryEvidenceService::METADATA_KEY];
        $reviewChanged = ($existingMetadata['song_publication_review'] ?? null)
            != ($metadata['song_publication_review'] ?? null);

        if ($boundaryChanged || $reviewChanged) {
            $section->metadata = ServiceSectionMetadata::fromArray($metadata);
        }

        if ($reasons === []) {
            return false;
        }

        Log::info('Holding a song clip for review before publication', $this->sanitizeArrayForLog([
            'service_section_id' => $section->id,
            'reasons' => array_column($reasons, 'kind'),
        ]));

        return true;
    }

    /**
     * Publish a song section by promoting its candidate clip.
     *
     * Measures the clip's length, promotes the MP4 to private song storage
     * and creates the SongVideo record.
     *
     * @param  ServiceSection  $section  The section to publish
     *
     * @throws \RuntimeException If assets are missing, song links are broken,
     *                           or storage promotion fails.
     */
    public function publish(ServiceSection $section): void
    {
        // Idempotent: skip when this section's song video was published from this very candidate.
        if (SongVideo::query()->where('service_section_id', $section->id)->exists() && $this->isPublishedFromCurrentCandidate($section)) {
            Log::info('SongPublicationHandler: SongVideo already exists for section, skipping', $this->sanitizeArrayForLog([
                'service_section_id' => $section->id,
            ]));

            return;
        }

        // Asked before any byte moves: a refusal after the move left run 1223's three
        // candidates at the song path while their rows still named the old one (2026-10-10).
        if ($section->publication_status !== ServiceSectionPublicationStatus::Published
            && ! $this->publicationTransitions->canTransition($section, ServiceSectionPublicationStatus::Published)) {
            throw new \RuntimeException(sprintf(
                'Song section %d may not become published from %s',
                $section->id,
                $section->publication_status->value,
            ));
        }

        // The clip's one file: its video, or the MP3 of a service recorded as sound only.
        $videoPath = $section->songClipPath();
        $audioOnly = $section->outputMediaKind() === MediaOutputKind::Audio;

        if (! is_string($videoPath) || $videoPath === '') {
            throw new \RuntimeException('Section clip path missing for song publication');
        }

        if (! Storage::disk($section->extractedAssetDisk())->exists($videoPath)) {
            throw new \RuntimeException('Section clip file is missing for song publication');
        }

        $item = $section->churchServiceItem;
        if ($item === null || $item->song_id === null) {
            throw new \RuntimeException('Section has no linked song for publication');
        }

        // The candidate already carries the published sound (§6.3): treating it again here
        // undid song fades and was what listening never heard. One cut under other processing,
        // or before the recording's own audio settings changed, does not.
        $staleReason = PublicationCandidate::staleReason($section, $this->audioProfile());
        if ($staleReason !== null) {
            throw new \RuntimeException('Song candidate '.$staleReason.'; prepare the candidate again before publishing');
        }

        $localTempDownload = null;
        $previousPath = SongVideo::query()->where('service_section_id', $section->id)->value('video_file_path');

        try {
            $sourceDiskName = $section->extractedAssetDisk();
            $localInputPath = $this->storageHelper->downloadToTemp(
                $videoPath,
                $sourceDiskName,
                'local',
                'temp/song-publication'
            );

            // Only track the download temp file if the disk is remote (downloadToTemp created it).
            if ($this->storageHelper->isS3CompatibleDisk(Storage::disk($sourceDiskName))) {
                $localTempDownload = $localInputPath;
            }

            $clipSeconds = $this->measuredClipSeconds($localInputPath, $section);
            $publishedBytes = $this->publishedBytes($localInputPath);

            // Only the reviewed candidate's bytes publish under its id; nothing has moved yet.
            if (! PublicationCandidate::isReviewedClip($section, $publishedBytes)) {
                throw new \RuntimeException('Song candidate file is not the one prepared for review; prepare the candidate again before publishing');
            }

            $promotedPath = $this->promoteExtractedVideo($section, $videoPath);
            // The video's record follows the file it describes; the MP3 of a sound-only service has none.
            $targetDisk = $this->songVideoService->storageDisk();
            $key = 'section_'.$section->id;
            $relocation = $audioOnly || ($sourceDiskName === $targetDisk && $videoPath === $promotedPath)
                ? null
                : app(RecordedVideoOutput::class)->prepareRelocation(
                    $section->processingLog,
                    $key,
                    app(RecordedVideoOutput::class)->candidateDiskFor($section->processingLog, $key, $sourceDiskName),
                    $targetDisk,
                    $videoPath,
                    $promotedPath,
                );
        } finally {
            if ($localTempDownload !== null && file_exists($localTempDownload)) {
                @unlink($localTempDownload);
            }
        }

        DB::transaction(function () use ($section, $audioOnly, $promotedPath, $previousPath, $publishedBytes, $clipSeconds, $relocation): void {
            app(RecordedVideoOutput::class)->commitRelocation($relocation);

            if ($audioOnly) {
                $section->extracted_audio_path = $promotedPath;
            } else {
                $section->extracted_video_path = $promotedPath;
            }
            $section->asset_disk = $this->songVideoService->storageDisk();
            $metadata = $section->metadata?->toArray() ?? [];
            $metadata['song_video_extraction'] = [
                'candidate_id' => PublicationCandidate::id($section),
                'media_signature' => $section->mediaSignature(),
                'media_processing' => MediaProcessingVersion::signature(),
                'generated_at' => now()->toIso8601String(),
            ];

            /**
             * Republishing over the section's own song file replaces a clip an earlier promotion may
             * already hold in quarantine, and promotion refuses a differing destination unless told the
             * replacement was meant. This tells it, for this cut's bytes only: run 1306's recut was
             * refused for want of it, because the only other authority is the run-wide one a sermon
             * re-extraction issues. Read by {@see HistoricAssetPromotion}, which spends it.
             */
            if ($previousPath === $promotedPath) {
                $metadata['song_video_extraction'][self::PROMOTION_REPLACEMENT] = [
                    'path' => $promotedPath,
                    ...$publishedBytes,
                    'authorised_at' => now()->toIso8601String(),
                ];
            }
            $section->metadata = ServiceSectionMetadata::fromArray($metadata);

            $this->songVideoService->createFromExtraction($section, $promotedPath, $clipSeconds);

            if ($section->publication_status !== ServiceSectionPublicationStatus::Published
                && ! $this->publicationTransitions->transition($section, ServiceSectionPublicationStatus::Published)) {
                throw new \RuntimeException('Invalid state transition when publishing song section');
            }

            $section->published_at = now();
            $section->unpublished_expires_at = null;
            $section->save();
        });

        if ($sourceDiskName !== $this->songVideoService->storageDisk() || $videoPath !== $promotedPath) {
            DB::afterCommit(static fn () => Storage::disk($sourceDiskName)->delete($videoPath));
        }
    }

    /**
     * Whether the published song video was promoted from the candidate the section
     * holds now. A re-cut — new bounds, edges, processing or the recording's own
     * audio settings — gives the candidate a new identity, so the published clip
     * is stale until it is promoted.
     */
    public function isPublishedFromCurrentCandidate(ServiceSection $section): bool
    {
        $published = $section->metadata?->raw['song_video_extraction'] ?? null;
        $candidateId = PublicationCandidate::id($section);

        return is_array($published)
            && ($published['media_signature'] ?? null) === $section->mediaSignature()
            && $candidateId !== null
            && ($published['candidate_id'] ?? null) === $candidateId;
    }

    /**
     * Bring a published song up to date with a re-cut candidate.
     *
     * Its sound replaces what is public only when nothing about it needs hearing
     * first. A re-cut that is untreated, off target, too short to be a whole song,
     * or in any other way doubtful keeps the published clip, and the doubt is
     * recorded on the section for review.
     */
    public function refreshPublished(ServiceSection $section): void
    {
        if ($this->isPublishedFromCurrentCandidate($section)) {
            return;
        }

        if ($this->requiresApproval($section)) {
            Log::warning('Keeping a published song clip: its re-cut needs review first', $this->sanitizeArrayForLog([
                'service_section_id' => $section->id,
                'reasons' => array_column($section->metadata?->raw['song_publication_review']['reasons'] ?? [], 'kind'),
            ]));

            return;
        }

        $this->publish($section);
    }

    /**
     * The exact bytes about to be published, read from the local copy already made for measuring.
     *
     * @return array{size: int, sha256: string}
     */
    private function publishedBytes(string $localClipPath): array
    {
        $size = filesize($localClipPath);
        $sha256 = hash_file('sha256', $localClipPath);

        if ($size === false || $sha256 === false) {
            throw new \RuntimeException('Unable to read the song clip about to be published');
        }

        return ['size' => $size, 'sha256' => $sha256];
    }

    /**
     * The length of the clip about to be published, or null when it cannot be
     * measured, in which case the song video falls back to the section span.
     */
    private function measuredClipSeconds(string $localClipPath, ServiceSection $section): ?float
    {
        try {
            return $this->durationProbe->durationOf($localClipPath);
        } catch (\RuntimeException $exception) {
            Log::warning('Song clip length could not be measured; recording the section span instead', [
                'service_section_id' => $section->id,
                'clip_path' => $localClipPath,
                'error' => $exception->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * Take a removed section's SongVideo out of public view, keeping its row and file.
     *
     * Re-detection removes sections whose clip may be the only copy, and a replacement may still
     * be waiting on review, so removal is demotion, never deletion (canary 15 lost three clips).
     * The row outlives the section: its foreign key nulls on delete.
     *
     * @param  ServiceSection  $section  The removed section
     */
    public function onSectionRemoved(ServiceSection $section): void
    {
        $songVideo = SongVideo::query()
            ->where('service_section_id', $section->id)
            ->first();

        if (! $songVideo instanceof SongVideo) {
            return;
        }

        $wasPublished = $songVideo->publication_state === SermonPublicationState::Published;

        if ($wasPublished) {
            $songVideo->publication_state = SermonPublicationState::Quarantined;
            $songVideo->save();
        }

        Log::warning('SongPublicationHandler: quarantined SongVideo for removed section', $this->sanitizeArrayForLog([
            'service_section_id' => $section->id,
            'song_video_id' => $songVideo->id,
            'was_published' => $wasPublished,
            'video_file_path' => $songVideo->video_file_path,
        ]));
    }

    /**
     * Whether quarantine keeps a cut of this section at a path of its own, so the song has left its bare path even
     * where its song video no longer says so: a publish refused at promotion rewrites the row to the bare path first
     * (the eight songs of 2026-12-14).
     */
    private function keepsCutsBesideTheBarePath(ServiceSection $section, string $barePath): bool
    {
        $quarantine = config('media-processing.storage.historic_quarantine_disk');
        if (! is_string($quarantine) || $quarantine === '') {
            return false;
        }

        $kept = '#/'.$section->id.'-[0-9a-f-]{36}\\.'.pathinfo($barePath, PATHINFO_EXTENSION).'$#';

        return collect(Storage::disk($quarantine)->files(dirname($barePath)))
            ->contains(static fn (string $path): bool => preg_match($kept, $path) === 1);
    }

    private function promoteExtractedVideo(ServiceSection $section, string $sourcePath): string
    {
        /** @var ChurchServiceItem $item validated in publish() */
        $item = $section->churchServiceItem;
        // A corpus re-run keeps every earlier cut, so each of its candidates publishes to a path of its own.
        // A song that has left its bare path keeps doing so: the bare path holds a kept earlier cut, which
        // a later re-cut would collide with (journey 4 re-cut, 2026-12-14: eight songs refused at promotion).
        $candidate = $section->metadata?->raw['publication_candidate_extraction'] ?? [];
        $candidateId = $candidate['candidate_id'] ?? null;
        $extension = '.'.($section->outputMediaKind() === MediaOutputKind::Audio ? 'mp3' : 'mp4');
        $barePath = 'sermons/songs/'.$item->song_id.'/'.$section->id.$extension;
        $published = SongVideo::query()->where('service_section_id', $section->id)->value('video_file_path');
        $ownPath = is_string($candidateId) && Str::isUuid($candidateId)
            && (isset($candidate['corpus_generation'])
                || ($published !== null && isset($candidate['audio_treatment']['video_encoding']['peak_retry_gain_db']))
                || (is_string($published) && $published !== $barePath)
                || $this->keepsCutsBesideTheBarePath($section, $barePath) || $this->barePathKeepsAnotherCut($section, $barePath));
        $targetPath = $ownPath ? 'sermons/songs/'.$item->song_id.'/'.$section->id.'-'.$candidateId.$extension : $barePath;

        $sourceDisk = $section->extractedAssetDisk();
        $targetDisk = $this->songVideoService->storageDisk();

        if ($sourceDisk === $targetDisk && $sourcePath === $targetPath) {
            if (! Storage::disk($targetDisk)->setVisibility($targetPath, 'private')) {
                throw new \RuntimeException('Unable to make song video private');
            }

            return $sourcePath;
        }

        $sourceStream = Storage::disk($sourceDisk)->readStream($sourcePath);
        if (! is_resource($sourceStream)) {
            throw new \RuntimeException('Unable to read extracted song video for publication');
        }

        try {
            $written = Storage::disk($targetDisk)->put($targetPath, $sourceStream, ['visibility' => 'private']);
        } finally {
            fclose($sourceStream);
        }

        if ($written !== true || ! Storage::disk($targetDisk)->exists($targetPath)) {
            throw new \RuntimeException('Unable to publish song video to the sermon disk');
        }

        return $targetPath;
    }
}
