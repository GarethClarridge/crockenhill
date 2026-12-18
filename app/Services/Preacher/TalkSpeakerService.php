<?php

declare(strict_types=1);

namespace App\Services\Preacher;

use App\Actions\EmbedSermonVoice;
use App\Actions\HoldSectionForContentReview;
use App\Data\ServiceSectionMetadata;
use App\Data\SpeakerNamingVerdict;
use App\Enums\PreacherSource;
use App\Enums\ServiceSectionType;
use App\Models\Preacher;
use App\Models\ServiceSection;
use App\Models\SpeakerEmbedding;
use App\Support\MediaAssetPath;
use App\Support\SectionReviewFlagPolicy;
use Illuminate\Support\Facades\Log;

/**
 * Service for automating speaker identification for short-talk service sections.
 *
 * This service leverages voice fingerprinting (via SpeakerIdentificationInterface)
 * to predict the speaker of a short talk. It handles automatic acceptance
 * of high-confidence matches and manages the lifecycle of manual review flags
 * when identification is ambiguous or fails.
 */
class TalkSpeakerService
{
    /**
     * The prediction outcomes that leave a question open for a person.
     *
     * A review flag earns its cost when the pipeline *made a choice* it is not sure of, not
     * when it *noticed a fact* about its inputs. `ambiguous` and `no_match` are choices —
     * the model had candidates and could not separate them, or scored everyone low, and
     * either way a person can still answer. `error` is neither, but it is kept here
     * deliberately: dispositioning a failed extraction would make the failure invisible.
     *
     * Every other outcome — `missing_audio`, `short_audio`, `no_profiles`, `skipped` —
     * records something about the inputs that no amount of review can change, so it is
     * dispositioned: the flag is withdrawn and the reason survives in the stored
     * prediction. Decided 2026-09-03,
     * `docs/plans/CHILDRENS-TALK-SPEAKER-DECISIONS-2026-09-03.md` §4 Q3.
     *
     * @var list<string>
     */
    private const REVIEW_OPENING_OUTCOMES = ['ambiguous', 'no_match', 'error'];

    public function __construct(
        private readonly EmbedSermonVoice $embedder,
        private readonly SpeakerNaming $naming,
    ) {}

    /**
     * Predict the speaker for a short-talk section and store results in metadata.
     *
     * Performs speaker identification on the section's extracted audio. If a high-confidence
     * match is found, it is automatically accepted and the section is marked as resolved.
     * Otherwise, the section is flagged for manual administrative review with a
     * descriptive reason (e.g., ambiguous, no match, or short audio).
     *
     * @param  ServiceSection  $section  The short-talk section to analyze
     */
    public function detectAndStore(ServiceSection $section): void
    {
        if ($section->section_type !== ServiceSectionType::ShortTalk) {
            return;
        }

        if ($section->reviewedTalkSpeaker() !== null) {
            return;
        }

        if ($section->isWithheldTalk()) {
            $this->settleForWithheldTalk($section);

            return;
        }

        $this->storePrediction($section, $this->predictionPayload($section));
    }

    public function applyNamingVerdict(ServiceSection $section, SpeakerNamingVerdict $verdict): void
    {
        if ($section->section_type !== ServiceSectionType::ShortTalk || $section->reviewedTalkSpeaker() !== null || $section->isWithheldTalk()) {
            return;
        }

        $this->storePrediction($section, $this->predictionFromVerdict($verdict));
    }

    /** @param array<string, mixed> $prediction */
    private function storePrediction(ServiceSection $section, array $prediction): void
    {
        $metadata = $section->metadata?->toArray() ?? [];
        $speakerMetadata = $section->metadata?->talkSpeaker?->toArray() ?? [];

        $speakerMetadata['predicted'] = $prediction;

        if (! $this->verdictMayChangeReview((string) $prediction['outcome'])) {
            $metadata['talk_speaker'] = $speakerMetadata;
            $section->metadata = ServiceSectionMetadata::fromArray($metadata);

            Log::info('Children\'s talk speaker proposal stored (shadow mode, not applied)', [
                'service_section_id' => $section->id,
                'outcome' => $prediction['outcome'],
            ]);

            return;
        }

        if ($prediction['outcome'] === 'matched') {
            $speakerMetadata['reviewed'] = [
                'preacher_id' => $prediction['preacher_id'],
                'preacher_name' => $prediction['preacher_name'],
                'source' => (string) $prediction['source'],
                'confidence' => $prediction['confidence'],
                'review_mode' => 'auto_accepted',
                'reviewed_at' => now()->toIso8601String(),
                'reviewed_by_user_id' => null,
            ];

            if (str_starts_with((string) ($metadata['review_reason'] ?? ''), 'talk_speaker_')) {
                unset($metadata['review_reason']);
            }
            $metadata['review_flags'] = $this->removeReviewFlag($metadata['review_flags'] ?? [], 'talk_speaker_review');
            $section->needs_manual_review = $this->stillAsked($section, $metadata['review_flags']);
        } elseif (! in_array((string) $prediction['outcome'], self::REVIEW_OPENING_OUTCOMES, true)) {
            unset($speakerMetadata['reviewed']);
            $metadata['review_flags'] = $this->removeReviewFlag($metadata['review_flags'] ?? [], 'talk_speaker_review');

            if (str_starts_with((string) ($metadata['review_reason'] ?? ''), 'talk_speaker_')) {
                unset($metadata['review_reason']);
            }

            $section->needs_manual_review = SectionReviewFlagPolicy::requiresManualReview(
                $section->section_type,
                $metadata['review_flags'],
            );
        } else {
            unset($speakerMetadata['reviewed']);
            $metadata['review_reason'] = $this->reviewReasonForOutcome((string) $prediction['outcome']);
            $metadata['review_flags'] = $this->appendReviewFlag($metadata['review_flags'] ?? [], 'talk_speaker_review');
            $section->needs_manual_review = true;
        }

        $metadata['talk_speaker'] = $speakerMetadata;
        $section->metadata = ServiceSectionMetadata::fromArray($metadata);

        Log::info('Children\'s talk speaker identification completed', [
            'service_section_id' => $section->id,
            'processing_id' => $section->processingLog->processing_id,
            'outcome' => $prediction['outcome'],
            'auto_accepted' => $prediction['outcome'] === 'matched',
            'review_required' => in_array((string) $prediction['outcome'], self::REVIEW_OPENING_OUTCOMES, true),
            'candidate_count' => is_array($prediction['candidates'] ?? null) ? count($prediction['candidates']) : 0,
        ]);
    }

    /**
     * Whether a talk whose speaker is now named still has a question open: a content hold, or a
     * structure flag the review policy still asks, such as whether it is the whole item.
     *
     * @param  array<int, string>  $reviewFlags
     */
    private function stillAsked(ServiceSection $section, array $reviewFlags): bool
    {
        return HoldSectionForContentReview::isHeld($reviewFlags)
            || SectionReviewFlagPolicy::requiresManualReview($section->section_type, $reviewFlags);
    }

    /**
     * Withdraw the speaker question from a talk answered "not a talk".
     *
     * Attribution exists to publish the talk, and a withheld talk publishes nothing. Only the
     * speaker flag and its reason go: a named or predicted speaker stays on the record, and every
     * other flag keeps its hold. The caller saves the section.
     */
    public function settleForWithheldTalk(ServiceSection $section): void
    {
        if (! $section->isWithheldTalk()) {
            return;
        }

        $metadata = $section->metadata?->toArray() ?? [];
        $flagged = in_array('talk_speaker_review', (array) ($metadata['review_flags'] ?? []), true);
        $speakerReason = str_starts_with((string) ($metadata['review_reason'] ?? ''), 'talk_speaker_');
        if (! $flagged && ! $speakerReason) {
            return;
        }

        $flags = $this->removeReviewFlag($metadata['review_flags'] ?? [], 'talk_speaker_review');

        $metadata['review_flags'] = $flags;
        if ($speakerReason) {
            unset($metadata['review_reason']);
        }
        $section->metadata = ServiceSectionMetadata::fromArray($metadata);
        $section->needs_manual_review = SectionReviewFlagPolicy::requiresManualReview($section->section_type, $flags);
    }

    /**
     * Whether this outcome may name the speaker or open/withdraw the speaker question.
     *
     * The model's verdicts — a match, an ambiguous pair, a decline — act only in `enforce`
     * mode. In any other mode they are proposals: stored, but the speaker stays unnamed and
     * the review state stays exactly as it was. Naming matters most, because a reviewed
     * speaker is what lets a typed talk publish without approval (G14, P8). Outcomes that
     * describe the inputs (missing or short audio, no profiles, disabled, error) keep their
     * 09-03 disposition in every mode; no reading of the model is involved in them.
     */
    private function verdictMayChangeReview(string $outcome): bool
    {
        if (! in_array($outcome, ['matched', 'ambiguous', 'no_match'], true)) {
            return true;
        }

        return config('media-processing.speaker_identification.mode', 'shadow') === 'enforce';
    }

    /**
     * Record a manual speaker identification for a short-talk section.
     *
     * Updates the section metadata with the confirmed speaker (either a canonical
     * Preacher ID or a free-text name) and clears any pending manual review flags.
     *
     * @param  ServiceSection  $section  The section being reviewed
     * @param  int|null  $preacherId  Canonical Preacher ID (preferred)
     * @param  string|null  $speakerName  Free-text speaker name (fallback)
     * @param  int|null  $reviewedByUserId  ID of the admin user performing the review
     */
    public function storeManualReview(
        ServiceSection $section,
        ?int $preacherId,
        ?string $speakerName,
        ?int $reviewedByUserId
    ): void {
        if ($section->section_type !== ServiceSectionType::ShortTalk) {
            return;
        }

        $metadata = $section->metadata?->toArray() ?? [];
        $speakerMetadata = $section->metadata?->talkSpeaker?->toArray() ?? [];
        $normalizedName = is_string($speakerName) ? trim($speakerName) : '';

        $reviewed = null;

        if ($preacherId !== null) {
            $preacher = Preacher::query()->find($preacherId);

            if ($preacher instanceof Preacher) {
                $proposalRank = $this->proposalRankFor($speakerMetadata, $preacher->id);

                $reviewed = [
                    'preacher_id' => $preacher->id,
                    'preacher_name' => $preacher->name,
                    'source' => PreacherSource::Manual->value,
                    'confidence' => $speakerMetadata['predicted']['confidence'] ?? null,
                    'review_mode' => $proposalRank === null ? 'manual_override' : 'proposal_confirmed',
                    'proposal_rank' => $proposalRank,
                    'reviewed_at' => now()->toIso8601String(),
                    'reviewed_by_user_id' => $reviewedByUserId,
                ];
            }
        } elseif ($normalizedName !== '') {
            $reviewed = [
                'preacher_id' => null,
                'preacher_name' => $normalizedName,
                'source' => PreacherSource::Manual->value,
                'confidence' => null,
                'review_mode' => 'manual_free_text',
                'reviewed_at' => now()->toIso8601String(),
                'reviewed_by_user_id' => $reviewedByUserId,
            ];
        }

        if ($reviewed === null) {
            return;
        }

        $speakerMetadata['reviewed'] = $reviewed;
        $metadata['talk_speaker'] = $speakerMetadata;
        unset($metadata['review_reason']);
        $metadata['review_flags'] = $this->removeReviewFlag($metadata['review_flags'] ?? [], 'talk_speaker_review');

        // Naming the speaker answers the speaker question only; an operator's content hold
        // or a structure question on the talk itself stays until it is answered.
        $section->metadata = ServiceSectionMetadata::fromArray($metadata);
        $section->needs_manual_review = $this->stillAsked($section, $metadata['review_flags']);
    }

    /**
     * Whether the speaker for this section has been resolved.
     *
     * Resolution occurs via either successful auto-identification or manual
     * administrative confirmation.
     *
     * @param  ServiceSection  $section  The section to check
     * @return bool True if a speaker identity is permanently associated
     */
    public function hasResolvedSpeaker(ServiceSection $section): bool
    {
        return $section->hasResolvedTalkSpeaker();
    }

    /**
     * Where the confirmed preacher sat in the shortlist the model offered, if at all.
     *
     * Separating "the operator took a name we proposed" from "the operator supplied one we
     * never offered" is the only way to measure the shortlist's rank-1 accuracy after the
     * fact, and it is the evidence the sub-0.10 margin band still needs before any of it
     * could be auto-accepted. Recording the rank rather than a boolean means the answer to
     * *"how often was our top candidate right?"* is a query over stored reviews, not a
     * fresh eval.
     *
     * @param  array<string, mixed>  $speakerMetadata
     * @return int|null 1-based rank, or null when the preacher was not among the candidates
     */
    private function proposalRankFor(array $speakerMetadata, int $preacherId): ?int
    {
        $candidates = $speakerMetadata['predicted']['candidates'] ?? null;

        if (! is_array($candidates)) {
            return null;
        }

        $rank = 0;

        foreach ($candidates as $candidate) {
            $rank++;

            if (is_array($candidate) && ($candidate['preacher_id'] ?? null) === $preacherId) {
                return $rank;
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    private function predictionPayload(ServiceSection $section): array
    {
        $audioPath = trim((string) ($section->extracted_audio_path ?? ''));

        if (! (bool) config('media-processing.speaker_identification.enabled', false)) {
            return $audioPath === ''
                ? $this->basePrediction(outcome: 'missing_audio', reason: 'Extracted section audio is not available yet.')
                : $this->basePrediction(outcome: 'skipped', reason: 'Speaker identification is disabled.');
        }

        // The extractor resolves exactly this disk and no other, so an absent file here is
        // the same absence it would hit. Checking first reports `missing_audio` — a fact
        // about the input, and dispositioned — rather than letting the subprocess fail and
        // surface as `error`, which would open a review nobody can answer. Section audio is
        // routinely reaped after publication while the run's full audio is retained.
        $mediaDisk = MediaAssetPath::disk();

        // Ask whether the disk is there before asking about the file. A detached volume and
        // a reaped file are indistinguishable once you are down to exists() — it answers
        // false for both, and on a missing root it throws instead. Reading either as
        // `missing_audio` would disposition the section and withdraw its review flag, so a
        // dropped media volume would quietly retire open questions in bulk. That is exactly
        // what a detached CBC drive did on 2026-09-03. `error` keeps the question open and
        // a rerun once the mount is back gives the real answer.
        if ($audioPath !== '' && ! $this->mediaDiskIsReachable($mediaDisk)) {
            return $this->basePrediction(
                outcome: 'error',
                reason: "Media disk '{$mediaDisk}' is not reachable; speaker identification was not attempted."
            );
        }

        $minDuration = (int) config('media-processing.speaker_identification.min_duration', 30);
        if ((float) $section->duration < $minDuration) {
            return $this->basePrediction(
                outcome: 'short_audio',
                reason: "Audio is shorter than the {$minDuration}s identification threshold."
            );
        }

        // The section's own cut is made for publication and reaped after it; the run's whole-service
        // audio is the durable copy, so a talk with no cut of its own is heard in its time window there.
        $located = ($audioPath !== '' ? $this->embedder->locateSection($section) : null)
            ?? $this->embedder->locateInRunAudio($section);

        if ($located === null) {
            return $this->basePrediction(
                outcome: 'missing_audio',
                reason: 'Neither the extracted section audio nor its run\'s service audio is present.'
            );
        }

        $hash = $this->embedder->hashLocated($located);
        $status = $this->embedder->isCurrent($section, $hash)
            ? SpeakerEmbedding::STATUS_EMBEDDED
            : $this->embedder->embed($section, $located, $hash);

        if ($status === SpeakerEmbedding::STATUS_INSUFFICIENT_AUDIO) {
            return $this->basePrediction(
                outcome: 'short_audio',
                reason: 'The section holds too little sound to measure a voice.'
            );
        }

        if ($status === SpeakerEmbedding::STATUS_FAILED) {
            return $this->basePrediction(
                outcome: 'error',
                reason: 'The voice encoder failed on this audio.'
            );
        }

        return $this->predictionFromVerdict($this->naming->verdictForSection($section));
    }

    /**
     * Express the naming rule's verdict in the stored prediction shape the review screen reads.
     *
     * A named speaker is `matched`. A proposal or a conflict leaves a question with its shortlist,
     * so it is `ambiguous`; with nothing to propose it is `no_match`. Either opens a review.
     *
     * @return array<string, mixed>
     */
    private function predictionFromVerdict(SpeakerNamingVerdict $verdict): array
    {
        $names = Preacher::query()->whereIn('id', $verdict->proposals)->pluck('name', 'id');
        $candidates = array_map(fn (int $id): array => [
            'preacher_id' => $id,
            'preacher_name' => $names[$id] ?? null,
            'score' => $id === $verdict->proposals[0] ? $verdict->voiceSimilarity : null,
        ], $verdict->proposals);

        $outcome = match (true) {
            $verdict->outcome === SpeakerNamingVerdict::NAMED => 'matched',
            $verdict->proposals !== [] => 'ambiguous',
            default => 'no_match',
        };

        $prediction = array_merge($this->basePrediction($outcome, $outcome === 'matched' ? null : $verdict->reason), [
            'confidence' => $verdict->voiceSimilarity,
            'candidates' => $candidates,
            'naming' => $verdict->toArray(),
        ]);

        if ($outcome === 'matched') {
            $prediction['preacher_id'] = $verdict->preacherId;
            $prediction['preacher_name'] = $names[$verdict->preacherId] ?? Preacher::query()->whereKey($verdict->preacherId)->value('name');
        }

        return $prediction;
    }

    /**
     * Whether the disk itself is answering, as opposed to being absent.
     *
     * Only local-driver disks can go missing this way, and for those the configured root is
     * the mount point: if it is not a directory, the volume is detached and every `exists()`
     * against it is a false negative rather than a fact about any one file. Remote drivers
     * surface their own failures, so `exists()` is taken as authoritative there.
     */
    private function mediaDiskIsReachable(string $disk): bool
    {
        $root = config("filesystems.disks.{$disk}.root");

        if (! is_string($root) || $root === '') {
            return true;
        }

        return is_dir($root);
    }

    /**
     * @param  array<int, mixed>|mixed  $flags
     * @return array<int, string>
     */
    private function appendReviewFlag(mixed $flags, string $flag): array
    {
        $normalized = collect(is_array($flags) ? $flags : [])
            ->filter(fn (mixed $value): bool => is_string($value) && $value !== '')
            ->values()
            ->all();

        $normalized[] = $flag;

        return array_values(array_unique($normalized));
    }

    /**
     * @param  array<int, mixed>|mixed  $flags
     * @return array<int, string>
     */
    private function removeReviewFlag(mixed $flags, string $flag): array
    {
        return collect(is_array($flags) ? $flags : [])
            ->filter(fn (mixed $value): bool => is_string($value) && $value !== '' && $value !== $flag)
            ->values()
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function basePrediction(string $outcome, ?string $reason): array
    {
        return [
            'outcome' => $outcome,
            'reason' => $reason,
            'preacher_id' => null,
            'preacher_name' => null,
            'confidence' => null,
            'second_confidence' => null,
            'margin' => null,
            'matched_profile_id' => null,
            'source' => PreacherSource::SpeakerModel->value,
            'candidates' => [],
            'decided_at' => now()->toIso8601String(),
        ];
    }

    private function reviewReasonForOutcome(string $outcome): string
    {
        return match ($outcome) {
            'ambiguous' => 'talk_speaker_ambiguous',
            'no_match' => 'talk_speaker_no_match',
            'no_profiles' => 'talk_speaker_unconfigured',
            'short_audio' => 'talk_speaker_short_audio',
            'missing_audio' => 'talk_speaker_missing_audio',
            default => 'talk_speaker_review_required',
        };
    }
}
