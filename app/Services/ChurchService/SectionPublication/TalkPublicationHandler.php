<?php

declare(strict_types=1);

namespace App\Services\ChurchService\SectionPublication;

use App\Actions\Publication\ReplacePublishedTalk;
use App\Contracts\SectionPublicationHandler;
use App\Data\SermonCreationOptions;
use App\Data\ServiceSectionMetadata;
use App\Enums\AudioProfile;
use App\Enums\MediaOutputKind;
use App\Enums\SermonPublicationState;
use App\Enums\SermonService;
use App\Enums\ServiceSectionPublicationStatus;
use App\Enums\ServiceSectionType;
use App\Enums\TalkType;
use App\Exceptions\MediaCustodyMismatch;
use App\Models\MediaProcessingLog;
use App\Models\Sermon;
use App\Models\ServiceSection;
use App\Services\ChurchService\ExtractedSectionMediaChecker;
use App\Services\ChurchService\ServiceSectionPublicationTransitionService;
use App\Services\ChurchService\TalkReadingPairing;
use App\Services\Media\RecordedVideoOutput;
use App\Services\Preacher\TalkSpeakerService;
use App\Services\Processing\MediaProcessingIdentityResolver;
use App\Services\Sermon\SermonCreationService;
use App\Support\MediaAssetPath;
use App\Support\PublicationCandidate;
use App\Support\ServiceSectionConfidence;
use App\Traits\SanitizesLogData;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Handler for promoting and publishing sermon segments extracted from livestreams.
 *
 * This handler manages the "livestream-to-sermon" pipeline, ensuring that extracted
 * audio and video clips are correctly promoted to public storage, sermon metadata
 * is resolved from the processing identity, and a canonical Sermon record is
 * created or enriched via the SermonCreationService.
 */
class TalkPublicationHandler implements SectionPublicationHandler
{
    use SanitizesLogData;

    /**
     * @param  TalkSpeakerService  $talkSpeakerService  Service for detecting speakers in short talks
     * @param  SermonCreationService  $sermonCreationService  Service for richness-aware sermon upserts
     * @param  MediaProcessingIdentityResolver  $identityResolver  Service for resolving date/service from processing logs
     * @param  ServiceSectionPublicationTransitionService  $publicationTransitions  Service for managing section state transitions
     * @param  ExtractedSectionMediaChecker  $mediaChecker  Service for verifying existence of extracted assets
     * @param  ShortTalkBoundaryEvidenceService  $shortTalkBoundaryEvidence  Service for recording inclusive candidate tail evidence
     * @param  TalkReadingPairing  $readingPairing  The reading a talk is cut with, whose hold holds the talk
     */
    public function __construct(
        private readonly TalkSpeakerService $talkSpeakerService,
        private readonly SermonCreationService $sermonCreationService,
        private readonly MediaProcessingIdentityResolver $identityResolver,
        private readonly ServiceSectionPublicationTransitionService $publicationTransitions,
        private readonly ExtractedSectionMediaChecker $mediaChecker,
        private readonly ShortTalkBoundaryEvidenceService $shortTalkBoundaryEvidence,
        private readonly TalkReadingPairing $readingPairing,
    ) {}

    /**
     * {@inheritDoc}
     */
    public function requiresAudioExtraction(): bool
    {
        return true;
    }

    public function audioProfile(): AudioProfile
    {
        return AudioProfile::Speech;
    }

    /**
     * {@inheritDoc}
     */
    public function hasReusableExtractedMedia(ServiceSection $section): bool
    {
        return $this->mediaChecker->hasExtractedMedia($section, $this->requiresAudioExtraction());
    }

    /**
     * Determine if a sermon section is eligible for automated publication.
     *
     * Enforces the high-confidence requirement for automated sermon publication
     * to prevent low-confidence segments from being published without administrative
     * review.
     *
     * @param  ServiceSection  $section  The section to evaluate
     * @return bool True if the section meets the confidence threshold
     */
    public function isEligible(ServiceSection $section): bool
    {
        if ($section->isWithheldTalk()) {
            return false;
        }

        return ($section->confidence ?? 0.0) >= ServiceSectionConfidence::HIGH_THRESHOLD;
    }

    /**
     * {@inheritDoc}
     */
    public function afterExtraction(ServiceSection $section): void
    {
        if ($section->section_type !== ServiceSectionType::ShortTalk) {
            return;
        }

        $this->talkSpeakerService->detectAndStore($section);

        $metadata = $section->metadata?->toArray() ?? [];
        $metadata[ShortTalkBoundaryEvidenceService::METADATA_KEY] = $this->shortTalkBoundaryEvidence->assess($section);
        $section->metadata = ServiceSectionMetadata::fromArray($metadata);
    }

    /**
     * A talk publishes without approval only when nothing needs the operator's judgement (G14):
     * its type is resolved, it is not a testimony (G10 withholds standalone testimonies by
     * default), and a named speaker is resolved (P8: an unnamed speaker waits for the operator).
     */
    public function requiresApproval(ServiceSection $section): bool
    {
        $type = $section->publicationTalkType();

        return $type === null
            || $type === TalkType::Testimony
            || ! $section->hasResolvedTalkSpeaker();
    }

    /**
     * Publish an approved sermon section to the public sermon repository.
     *
     * Promotes extracted audio and video assets to permanent storage, resolves the
     * sermon's identity (date/service) from the parent processing log, and
     * initiates a richness-aware upsert of the Sermon record.
     *
     * @param  ServiceSection  $section  The approved section to publish
     *
     * @throws \RuntimeException If assets are missing, identity cannot be resolved,
     *                           or state transitions fail.
     */
    public function publish(ServiceSection $section): void
    {
        $processingLog = $section->processingLog;

        // Asked before any byte moves, as for songs: a refusal after the move strands the
        // files at the published paths while the row still names the candidates (2026-10-10).
        if (! $this->publicationTransitions->canTransition($section, ServiceSectionPublicationStatus::Published)) {
            throw new \RuntimeException(sprintf(
                'Section %d may not become published from %s',
                $section->id,
                $section->publication_status->value,
            ));
        }

        if (($reading = $this->readingPairing->heldReading($section)) !== null) {
            throw new \RuntimeException("The reading cut with this talk (section {$reading->id}) is held for content review");
        }

        // A talk cut from a service recorded as sound only publishes its MP3 alone.
        $audioOnly = $section->outputMediaKind() === MediaOutputKind::Audio;
        $videoPath = $audioOnly ? null : $section->extracted_video_path;
        $audioPath = $section->extracted_audio_path;

        if (! $audioOnly && (! is_string($videoPath) || $videoPath === '')) {
            throw new \RuntimeException('Section video path missing for approved publication');
        }
        if (! is_string($audioPath) || $audioPath === '') {
            throw new \RuntimeException('Section audio path missing for approved publication');
        }

        if ($videoPath !== null && ! Storage::disk($section->extractedAssetDisk())->exists($videoPath)) {
            throw new \RuntimeException('Section video file is missing for approved publication');
        }
        if (! Storage::disk($section->extractedAssetDisk())->exists($audioPath)) {
            throw new \RuntimeException('Section audio file is missing for approved publication');
        }

        $identity = $this->identityResolver->resolve($processingLog);
        if ($identity === null) {
            throw new \RuntimeException('Unable to resolve processing identity for section publication');
        }

        $sectionMetadata = $section->metadata?->toArray() ?? [];
        $publicationMetadata = is_array($sectionMetadata['publication'] ?? null)
            ? $sectionMetadata['publication']
            : [];
        $approvedSignature = $publicationMetadata['approved_signature'] ?? null;
        if (! is_string($approvedSignature) || $approvedSignature === '') {
            throw new \RuntimeException('Section approval signature is missing; re-approve before publishing');
        }

        $currentSignature = $section->classificationSignature();
        if (! hash_equals($approvedSignature, $currentSignature)) {
            throw new \RuntimeException('Section classification changed since approval; re-approve before publishing');
        }

        if (! $section->hasResolvedTalkSpeaker()) {
            throw new \RuntimeException('Short talk speaker must be reviewed before publication');
        }

        if (! $section->hasResolvedTalkType()) {
            throw new \RuntimeException('Short talk type must be reviewed before publication');
        }

        // The candidate is what publishes (§6.3): one cut under other processing, or before
        // the recording's own audio settings changed, is not what the reviewer meant to release.
        $staleReason = PublicationCandidate::staleReason($section, $this->audioProfile());
        if ($staleReason !== null) {
            throw new \RuntimeException('Talk candidate '.$staleReason.'; prepare the candidate again before publishing');
        }

        // Keep the candidate until the new files, their ownership and the output record commit.
        $sourceDisk = $section->extractedAssetDisk();
        $targetDisk = (string) config('media-processing.storage.sermon_disk', config('filesystems.default', 'local'));
        DB::transaction(function () use ($section, $processingLog, $identity, $sourceDisk, $targetDisk, $videoPath, $audioPath, $sectionMetadata): void {
            // A corpus re-run keeps every earlier cut, so each of its candidates publishes to paths of its own,
            // and so does every later cut of a talk the round left at paths of its own.
            $keptTalkId = $section->published_sermon_id ?? ($section->metadata?->raw['superseded']['previous_published_sermon_id'] ?? null);
            $keptTalk = is_int($keptTalkId) ? Sermon::query()->find($keptTalkId) : null;
            $recovered = $keptTalkId === null ? $this->recoverDetachedTalk($section, $identity['date'], $identity['service']) : null;
            if ($recovered !== null) {
                $keptTalk = $recovered;
                $section->published_sermon_id = $recovered->id;
            }
            $ownId = PublicationCandidate::talkPublishesToOwnPaths($section, $keptTalk) ? PublicationCandidate::id($section) : null;
            $replacement = $recovered === null && $section->published_sermon_id !== null && isset($sectionMetadata['moved_from']);
            if ($replacement) {
                $ownId = PublicationCandidate::id($section);
                if (! $keptTalk instanceof Sermon || $ownId === null || ! Str::isUuid($ownId)) {
                    throw new \RuntimeException('A replacement needs its original talk and its own candidate paths.');
                }
            }
            $publishedVideoPath = $videoPath === null ? null : 'sermons/sections/'.$section->id
                .($ownId === null ? '' : '/'.$ownId)
                .'/video.'.pathinfo($videoPath, PATHINFO_EXTENSION);
            $publishedAudioPath = 'sermons/audio/'.($ownId === null ? '' : $ownId.'_').basename($audioPath);

            if ($recovered !== null && ($ownId === null || $publishedAudioPath === $recovered->audio_file_path
                || ($publishedVideoPath !== null && $publishedVideoPath === $recovered->video_file_path))) {
                throw new MediaCustodyMismatch('A recovered talk must keep its previous files.');
            }

            if ($replacement && ($publishedAudioPath === $keptTalk->audio_file_path
                || ($publishedVideoPath !== null && $publishedVideoPath === $keptTalk->video_file_path))) {
                throw new \RuntimeException('The replacement would overwrite a released file.');
            }

            $section->extracted_video_path = $publishedVideoPath;
            $section->extracted_audio_path = $publishedAudioPath;

            if (! $this->publicationTransitions->transition($section, ServiceSectionPublicationStatus::Published)) {
                throw new \RuntimeException('Invalid state transition when publishing approved section');
            }

            $options = SermonCreationOptions::fromServiceSection(
                $section,
                $processingLog,
                $identity['date'],
                $identity['service']
            );

            $sermon = $this->sermonCreationService->createSermon($processingLog, $options);

            // Resolve custody before writing either destination, even when the section lost its link.
            if ($videoPath !== null) {
                $this->copyAsset($sourceDisk, $videoPath, $targetDisk, (string) $publishedVideoPath);
            }
            $this->copyAsset($sourceDisk, $audioPath, $targetDisk, $publishedAudioPath);

            $key = 'section_'.$section->id;
            $relocation = $videoPath === null || ($sourceDisk === $targetDisk && $videoPath === $publishedVideoPath)
                ? null
                : app(RecordedVideoOutput::class)->prepareRelocation(
                    $processingLog,
                    $key,
                    app(RecordedVideoOutput::class)->candidateDiskFor($processingLog, $key, $sourceDisk),
                    $targetDisk,
                    $videoPath,
                    $publishedVideoPath,
                );
            app(RecordedVideoOutput::class)->commitRelocation($relocation);

            $section->published_sermon_id = $sermon->id;
            $section->published_at = now();
            $section->unpublished_expires_at = null;
            $section->save();

            foreach ([[$videoPath, $publishedVideoPath], [$audioPath, $publishedAudioPath]] as [$from, $to]) {
                if ($from !== null && ($sourceDisk !== $targetDisk || $from !== $to)) {
                    DB::afterCommit(static fn () => Storage::disk($sourceDisk)->delete($from));
                }
            }
        });
    }

    /**
     * Give a talk its new cut when no one outside can hear it yet, as a song's clip is refreshed. The
     * judgement that would publish it for the first time decides. A public talk is replaced only by
     * {@see ReplacePublishedTalk}, which also asks about any change to what is said.
     */
    public function refreshPublished(ServiceSection $section): void
    {
        $talk = $section->publishedSermon;
        // An imported talk goes out in a signed release, never from a re-cut on the live site.
        if (! PublicationCandidate::replacesUnpublishedTalk($section, $talk)
            || (MediaAssetPath::holdingDisk() === null && $section->processingLog->isImportedFromHistoricBundle())) {
            return;
        }

        $withheld = app(AutomaticPublicationJudgement::class)->reasonToWithhold($section, $this);
        if ($withheld !== null) {
            Log::warning('Keeping an unpublished talk\'s earlier cut', $this->sanitizeArrayForLog([
                'service_section_id' => $section->id,
                'reason' => $withheld,
            ]));

            return;
        }

        DB::transaction(function () use ($section, $talk): void {
            $metadata = $section->metadata?->toArray() ?? [];
            $metadata['publication']['carried_forward'] = [
                'at' => now()->toIso8601String(),
                'reason' => 'unpublished_talk_cut_again',
                'previous_signature' => $metadata['publication']['approved_signature'] ?? null,
                'candidate_id' => PublicationCandidate::id($section),
                'audio_path' => $talk?->audio_file_path,
                'video_path' => $talk?->video_file_path,
            ];
            $metadata['publication']['approved_signature'] = $section->classificationSignature();
            unset($metadata['moved_from']);
            $section->metadata = ServiceSectionMetadata::fromArray($metadata);
            app(RecordedVideoOutput::class)->adoptTalkReplacement($section->processingLog, $section->id);
            $this->publish($section);
        });
    }

    /** Reclassification may have deleted the old section. Never infer identity from title or position. */
    private function recoverDetachedTalk(ServiceSection $section, string $date, SermonService $service): ?Sermon
    {
        $run = $section->processingLog;
        if ($section->section_type !== ServiceSectionType::ShortTalk) {
            return null;
        }

        $run = MediaProcessingLog::query()->lockForUpdate()->findOrFail($run->id);
        $historic = $run->historic_import_operation_id !== null;
        $disk = config('media-processing.storage.sermon_disk');
        $staging = config('media-processing.storage.historic_staging_disk');
        if (($historic && $disk !== $staging) || isset($run->processing_metadata?->raw['sermon_binding'])) {
            return null;
        }

        $matches = Sermon::query()
            ->where('livestream_processing_id', $run->processing_id)
            ->where('historic_import_operation_id', $run->historic_import_operation_id)
            ->where('date', $date)
            ->where('service', $service)
            ->where('content_type', $section->publicationTalkType())
            ->whereDoesntHave('publishedServiceSection')
            ->lockForUpdate()
            ->limit(2)
            ->get();

        if ($matches->isEmpty()) {
            return null;
        }

        $talk = $matches->firstOrFail();
        $claimed = $run->serviceSections()
            ->whereKeyNot($section->id)
            ->where('section_type', ServiceSectionType::ShortTalk)
            ->where('metadata->superseded->previous_published_sermon_id', $talk->id)
            ->exists();
        $allowedDisks = $historic ? [$staging, config('media-processing.storage.historic_quarantine_disk')] : [$disk];
        if ($claimed || $matches->count() !== 1
            || $talk->publication_state !== ($historic ? SermonPublicationState::Quarantined : SermonPublicationState::Published)
            || ! in_array($historic ? $talk->asset_disk : $talk->assetDisk(), $allowedDisks, true)
            || ! PublicationCandidate::matchesTalkAudio($section, $talk)) {
            throw new MediaCustodyMismatch("Section {$section->id} has no unique matching talk recording.");
        }

        return $talk;
    }

    /**
     * Handle the removal of a section by logging a warning if it was already published.
     *
     * @param  ServiceSection  $section  The removed section
     */
    public function onSectionRemoved(ServiceSection $section): void
    {
        if ($section->published_sermon_id === null) {
            return;
        }

        Log::warning('Published service section removed during sync', $this->sanitizeArrayForLog([
            'service_section_id' => $section->id,
            'processing_log_id' => $section->media_processing_log_id,
            'published_sermon_id' => $section->published_sermon_id,
        ]));
    }

    private function copyAsset(string $sourceDisk, string $sourcePath, string $targetDisk, string $targetPath): void
    {
        if ($sourceDisk === $targetDisk && $sourcePath === $targetPath) {
            return;
        }

        $sourceStream = Storage::disk($sourceDisk)->readStream($sourcePath);
        if (! is_resource($sourceStream)) {
            throw new \RuntimeException('Unable to read approved section asset for publication');
        }

        try {
            $written = Storage::disk($targetDisk)->put($targetPath, $sourceStream);
        } finally {
            fclose($sourceStream);
        }

        if ($written !== true || ! Storage::disk($targetDisk)->exists($targetPath)) {
            throw new \RuntimeException('Unable to publish approved section asset to the public sermon disk');
        }
    }
}
