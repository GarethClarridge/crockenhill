<?php

declare(strict_types=1);

namespace App\Services\ChurchService\SectionPublication;

use App\Enums\AudioProfile;
use App\Enums\MediaOutputKind;
use App\Enums\SermonPublicationState;
use App\Enums\ServiceSectionPublicationStatus;
use App\Enums\ServiceSectionType;
use App\Models\ServiceSection;
use App\Services\Media\Audio\ServiceTranscriptReader;
use App\Support\PublicationCandidate;
use Illuminate\Support\Str;

/**
 * Whether the released talk's approval covers this candidate. The caller still owns
 * locking, current cut-plan validation, custody checks and the publication transaction.
 */
final readonly class TalkReplacementApproval
{
    public function __construct(
        private AutomaticPublicationJudgement $judgement,
        private SectionPublicationHandlerFactory $handlers,
        private TalkSpeechChange $speech,
        private ServiceTranscriptReader $transcripts,
    ) {}

    public function reasonToWithhold(ServiceSection $talk, string $candidateId): ?string
    {
        $metadata = $talk->metadata?->toArray() ?? [];
        $release = $metadata['moved_from'] ?? null;
        if ($talk->section_type !== ServiceSectionType::ShortTalk
            || $talk->publication_status !== ServiceSectionPublicationStatus::Published
            || $talk->published_sermon_id === null
            || ($release['published_sermon_id'] ?? null) !== $talk->published_sermon_id
            || $talk->publishedSermon?->publication_state !== SermonPublicationState::Published) {
            return 'release_unverified';
        }

        $before = $release['extraction'] ?? null;
        $after = $metadata['publication_candidate_extraction'] ?? null;
        if (! is_array($before) || ! is_array($after)
            || ! Str::isUuid($candidateId) || PublicationCandidate::id($talk) !== $candidateId
            || ! is_string($before['candidate_id'] ?? null) || ! Str::isUuid($before['candidate_id'])
            || $before['candidate_id'] === $candidateId) {
            return 'candidate_unverified';
        }

        $approved = $release['publication']['approved_signature'] ?? null;
        if (! is_string($approved) || $approved !== $talk->metadata?->publication?->approvedSignature
            || ! is_numeric($release['start_time'] ?? null) || ! is_numeric($release['end_time'] ?? null)) {
            return 'approval_unverified';
        }

        // Rebuild in the model's canonical key order. MySQL can reorder nested JSON objects.
        $original = clone $talk;
        $original->start_time = (float) $release['start_time'];
        $original->end_time = (float) $release['end_time'];
        if (! hash_equals($approved, $original->classificationSignature())
            || ($release['classification'] ?? null) != $original->classificationSignaturePayload()) {
            return 'classification_changed';
        }

        $run = $talk->processingLog;
        $source = $run->stagedSourceFileHash();
        if (! filled($source) || ($before['source_file_hash'] ?? null) !== $source || ($after['source_file_hash'] ?? null) !== $source
            || ($before['media_signature'] ?? null) !== $original->mediaSignature()
            || ($after['media_signature'] ?? null) !== $talk->mediaSignature()
            || ! PublicationCandidate::settingsMatch($before['audio_treatment']['settings'] ?? null, $run, AudioProfile::Speech)
            || ($before['audio_fade_out'] ?? null) !== ($after['audio_fade_out'] ?? null)
            || isset($before['audio_voice_removal']) || isset($after['audio_voice_removal'])) {
            return 'media_changed';
        }

        $handler = $this->handlers->forSection($talk);
        if (! $handler instanceof TalkPublicationHandler) {
            return 'handler_unavailable';
        }
        if (($reason = $this->judgement->reasonToWithhold($talk, $handler)) !== null) {
            return $reason;
        }

        $digests = $after[PublicationCandidate::DIGESTS_KEY] ?? [];
        if (! isset($digests['extracted_audio_path'])
            || ($talk->outputMediaKind() === MediaOutputKind::Video && ! isset($digests['extracted_video_path']))
            || ! PublicationCandidate::bytesMatch($talk)) {
            return 'candidate_bytes_unverified';
        }

        return $this->speech->assess($run, $before, $after, $this->transcripts->tryRead($run))['reason'];
    }
}
