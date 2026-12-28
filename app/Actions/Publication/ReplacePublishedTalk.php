<?php

declare(strict_types=1);

namespace App\Actions\Publication;

use App\Data\ServiceSectionMetadata;
use App\Enums\MediaOutputKind;
use App\Enums\SermonPublicationState;
use App\Exceptions\OutputEdgeTimingsMissing;
use App\Exceptions\RecordedVideoOutputMismatch;
use App\Models\MediaProcessingLog;
use App\Models\Sermon;
use App\Models\ServiceSection;
use App\Services\ChurchService\CueSafeExtractionPlan;
use App\Services\ChurchService\PublicationPlanValidator;
use App\Services\ChurchService\SectionPublication\TalkPublicationHandler;
use App\Services\ChurchService\SectionPublication\TalkReplacementApproval;
use App\Services\ChurchService\TalkReadingPairing;
use App\Services\Media\RecordedVideoOutput;
use App\Services\Processing\RequiredMediaOutputs;
use App\Support\MediaAssetPath;
use App\Support\PublicationCandidate;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

final readonly class ReplacePublishedTalk
{
    public function __construct(
        private TalkReplacementApproval $approval,
        private CueSafeExtractionPlan $plans,
        private PublicationPlanValidator $validator,
        private TalkReadingPairing $readings,
        private RecordedVideoOutput $outputs,
        private TalkPublicationHandler $publisher,
    ) {}

    /** Return a reason for withholding, or null once the exact candidate has replaced its own release. */
    public function execute(int $runId, int $sectionId, string $candidateId): ?string
    {
        return $this->attempt($runId, $sectionId, $candidateId);
    }

    public function decide(int $runId, int $sectionId, string $candidateId, string $reviewId, bool $replace): ?string
    {
        $user = auth()->user();
        if ($user?->canAccessAdmin() !== true) {
            throw new AuthorizationException;
        }

        return $this->attempt($runId, $sectionId, $candidateId, $user->id, $reviewId, $replace);
    }

    private function attempt(int $runId, int $sectionId, string $candidateId, ?int $reviewer = null, ?string $reviewId = null, bool $replace = true): ?string
    {
        if (! config('media-processing.section_publishing.enabled', true) || MediaAssetPath::holdingDisk() !== null) {
            return 'publication_unavailable';
        }

        return DB::transaction(function () use ($runId, $sectionId, $candidateId, $reviewer, $reviewId, $replace): ?string {
            $run = MediaProcessingLog::query()->lockForUpdate()->find($runId);
            if ($run === null || ! $run->isWholeServiceRun() || $run->historic_import_operation_id !== null || $run->isRetired()
                || $run->isCancelled() || $run->isExcluded()) {
                return 'run_unavailable';
            }

            // A paired reading or a neighbouring hold can change the final plan.
            $talk = $run->serviceSections()->lockForUpdate()->get()->firstWhere('id', $sectionId);
            if (! $talk instanceof ServiceSection || $talk->published_sermon_id === null) {
                return 'release_unverified';
            }
            $sermon = Sermon::query()->lockForUpdate()->find($talk->published_sermon_id);
            $talk->setRelation('processingLog', $run)->setRelation('publishedSermon', $sermon);
            $metadata = $talk->metadata?->toArray() ?? [];
            $review = TalkReplacementApproval::pendingReview($talk);
            $sameReview = $review !== null && $review['candidate_id'] === $candidateId;
            if ($reviewer !== null) {
                if (! $sameReview || $review['id'] !== $reviewId) {
                    return 'review_changed';
                }
                if (! $replace) {
                    $metadata['kept_talk_release'] = [...$review, 'reviewed_by' => $reviewer, 'at' => now()->toIso8601String()];
                    unset($metadata['talk_replacement_review']);
                    $talk->metadata = ServiceSectionMetadata::fromArray($metadata);
                    $talk->save();

                    return null;
                }
                if (($blocker = $this->approval->candidateBlocker($talk, $candidateId)) !== null) {
                    return $blocker;
                }
            } else {
                if (($metadata['kept_talk_release']['candidate_id'] ?? null) === $candidateId) {
                    return 'release_kept';
                }
                if ($sameReview) {
                    return 'awaiting_decision';
                }
                if (($reason = $this->approval->reasonToWithhold($talk, $candidateId)) !== null) {
                    if (in_array($reason, ['approval_unverified', 'classification_changed', 'media_changed', 'speech_changed', 'uncertain_speech', 'invalid_segments', 'unverified_run'], true)) {
                        $metadata['talk_replacement_review'] = [
                            'id' => (string) Str::uuid(),
                            'reason' => $reason,
                            'published_sermon_id' => $talk->published_sermon_id,
                            'previous_candidate_id' => $metadata['moved_from']['extraction']['candidate_id'],
                            'candidate_id' => $candidateId,
                            'classification_signature' => $talk->classificationSignature(),
                            'media_signature' => $talk->mediaSignature(),
                        ];
                        $talk->metadata = ServiceSectionMetadata::fromArray($metadata);
                        $talk->save();
                    }

                    return $reason;
                }
            }

            return $this->publish($run, $talk, $sermon, $candidateId, $reviewer, $reviewId);
        });
    }

    private function publish(MediaProcessingLog $run, ServiceSection $talk, ?Sermon $sermon, string $candidateId, ?int $reviewer, ?string $reviewId): ?string
    {
        $metadata = $talk->metadata?->toArray() ?? [];
        $release = $metadata['moved_from'];
        $candidate = $metadata['publication_candidate_extraction'];
        if ($sermon === null || ! $this->ownsRelease($run, $talk, $sermon, $release)) {
            return 'release_changed';
        }

        try {
            $plan = $this->plans->forSection($talk);
            if (! PublicationCandidate::sameMediaPlan($candidate, $plan)
                || PublicationCandidate::canonicalSegments($candidate['segments']) !== PublicationCandidate::canonicalSegments($plan['segments'])
                || $this->validator->validate($run, $this->readings->sectionsCut($talk), $plan['segments'], $plan['cue_edge_widening'], $plan['unresolved_intervals'] ?? []) !== []) {
                return 'plan_changed';
            }
        } catch (OutputEdgeTimingsMissing|InvalidArgumentException) {
            return 'plan_unverified';
        }

        if ($talk->outputMediaKind() === MediaOutputKind::Video) {
            $key = 'talk_replacement_'.$talk->id;
            try {
                $record = $this->outputs->verified($run, $key);
            } catch (RecordedVideoOutputMismatch) {
                return 'video_changed';
            }
            if ($record['path'] !== $talk->extracted_video_path || $record['disk'] !== $talk->extractedAssetDisk()) {
                return 'video_changed';
            }
            // Publication relocates the section record. Rollback restores both original keys.
            $run->writeProcessingMetadata(static function (array $data) use ($key, $talk, $record): array {
                $data['media_outputs']['section_'.$talk->id] = $record;
                unset($data['media_outputs'][$key]);

                return $data;
            });
        }

        $now = now()->toIso8601String();
        if ($reviewer !== null) {
            $metadata['publication']['approved_at'] = $now;
            unset($metadata['publication']['carried_forward']);
        }
        $metadata['publication'][$reviewer === null ? 'carried_forward' : 'replacement_approval'] = [
            'at' => $now,
            'reason' => $reviewer === null ? 'unchanged_speech' : $metadata['talk_replacement_review']['reason'],
            'reviewed_by' => $reviewer,
            'review_id' => $reviewId,
            'previous_signature' => $release['publication']['approved_signature'] ?? null,
            'previous_candidate_id' => $release['extraction']['candidate_id'],
            'candidate_id' => $candidateId,
            'audio_path' => $sermon->audio_file_path,
            'video_path' => $sermon->video_file_path,
        ];
        $metadata['publication']['approved_signature'] = $talk->classificationSignature();
        $talk->metadata = ServiceSectionMetadata::fromArray($metadata);
        $this->publisher->publish($talk);

        $sermon->refresh();
        if ($talk->published_sermon_id !== $sermon->id || $sermon->publication_state !== SermonPublicationState::Published
            || $sermon->audio_file_path !== $talk->extracted_audio_path || $sermon->video_file_path !== $talk->extracted_video_path
            || ! PublicationCandidate::bytesMatch($talk)) {
            throw new RuntimeException('Replacement did not publish the verified cut to the original talk.');
        }

        $metadata = $talk->metadata?->toArray() ?? [];
        unset($metadata['moved_from'], $metadata['talk_replacement_review']);
        $talk->metadata = ServiceSectionMetadata::fromArray($metadata);
        $talk->save();

        return null;
    }

    /** @param array<string, mixed> $release */
    private function ownsRelease(MediaProcessingLog $run, ServiceSection $talk, Sermon $sermon, array $release): bool
    {
        if ($sermon->livestream_processing_id !== $run->processing_id || $sermon->id === $run->sermon_id
            || $sermon->content_type !== $talk->publicationTalkType()
            || $sermon->date->toDateString() !== $run->extracted_date?->toDateString() || $sermon->service !== $run->extracted_service
            || $sermon->assetDisk() !== MediaAssetPath::disk() || $talk->extractedAssetDisk() !== MediaAssetPath::disk()
            || ($release['audio_path'] ?? null) !== $sermon->audio_file_path || ($release['video_path'] ?? null) !== $sermon->video_file_path
            || $talk->outputMediaKind() !== app(RequiredMediaOutputs::class)->mainOutputKind($run)
            || $sermon->audio_file_path === $talk->extracted_audio_path
            || ($sermon->video_file_path !== null && $sermon->video_file_path === $talk->extracted_video_path)
            || ($sermon->video_file_path !== null) !== ($talk->outputMediaKind() === MediaOutputKind::Video)
            || ServiceSection::query()->where('published_sermon_id', $sermon->id)->whereKeyNot($talk->id)->exists()) {
            return false;
        }

        $original = clone $talk;
        $original->extracted_audio_path = $sermon->audio_file_path;
        $original->extracted_video_path = $sermon->video_file_path;
        $original->metadata = ServiceSectionMetadata::fromArray(['publication_candidate_extraction' => $release['extraction']]);
        $digests = $release['extraction'][PublicationCandidate::DIGESTS_KEY] ?? [];

        return isset($digests['extracted_audio_path'])
            && ($sermon->video_file_path === null || isset($digests['extracted_video_path']))
            && PublicationCandidate::bytesMatch($original);
    }
}
