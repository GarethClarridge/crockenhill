<?php

declare(strict_types=1);

namespace App\Actions\ServiceReview;

use App\Actions\AcceptSermonRecutShortening;
use App\Actions\FlagSermonTextPredatesEvidence;
use App\Data\ServiceSectionMetadata;
use App\Enums\SectionReviewQuestion;
use App\Enums\ServiceSectionSongMatchType;
use App\Enums\ServiceSectionType;
use App\Models\ServiceSection;
use App\Services\ChurchService\Structure\ServiceStructureValidator;
use App\Support\SectionReviewFlagPolicy;
use App\Support\SectionReviewQuestions;
use App\Support\SongPublicationReviewHold;
use Illuminate\Validation\ValidationException;

class ConfirmServiceSection
{
    /**
     * Answer one review question about a section, leaving every other question open.
     *
     * Only the flags that ask this question are cleared, and the answer is recorded under
     * `manual_review.answers.{question}`; the section stays held while any other flag still holds it
     * (operator, 17 December 2026: one question at a time). Answering which song was sung promotes
     * an inferred match to confirmed, and records an unmatched one as reviewed without linking a song.
     */
    public function execute(ServiceSection $section, SectionReviewQuestion $question, int $userId): void
    {
        $answered = $this->apply($section, $question, $userId);

        $section->save();

        // Confirming a sermon held as a much shorter re-cut accepts the re-cut and resumes its run.
        app(AcceptSermonRecutShortening::class)->execute($section, $answered, $userId);
        // Any answer rechecks a run held for its sermon cut and releases it once the cut would pass (plan §4.8, F3; slice 2).
        app(ResumeAnsweredSermonComposition::class)->execute($section, $userId);
    }

    /**
     * Record the answer without saving the section.
     *
     * @return list<string> The flags the answer settled
     */
    public function apply(ServiceSection $section, SectionReviewQuestion $question, int $userId): array
    {
        $metadata = $section->metadata?->toArray() ?? [];

        if ($question === SectionReviewQuestion::SermonParts
            && $section->section_type === ServiceSectionType::Sermon
            && ($metadata['sermon_boundary']['method'] ?? null) === 'identified_sections'
            && ($metadata['sermon_boundary']['requires_review'] ?? false) === true) {
            throw ValidationException::withMessages(['sermon_section_ids' => 'Resolve the sermon membership and coverage using Save before confirming.']);
        }

        $flags = is_array($metadata['review_flags'] ?? null) ? array_values(array_filter($metadata['review_flags'], 'is_string')) : [];
        $answered = array_values(array_filter($flags, static fn (string $flag): bool => $flag !== FlagSermonTextPredatesEvidence::FLAG && SectionReviewQuestion::forFlag($flag) === $question));
        $window = SectionReviewQuestions::talkWindow($section);
        $checkingEdges = $window !== null && in_array(ServiceStructureValidator::FLAG_LOW_CONFIDENCE, $flags, true);
        if ($checkingEdges) {
            $answered = array_values(array_diff($answered, [ServiceStructureValidator::FLAG_LOW_CONFIDENCE]));
            if ($question === SectionReviewQuestion::EndPoint
                && ($metadata['manual_review']['answers']['start_point']['window'] ?? null) === $window) {
                $answered[] = ServiceStructureValidator::FLAG_LOW_CONFIDENCE;
            }
        }
        if ($question === SectionReviewQuestion::EndPoint && in_array(ServiceStructureValidator::FLAG_ENSEMBLE_DISAGREES, $flags, true)) {
            $answered[] = ServiceStructureValidator::FLAG_ENSEMBLE_DISAGREES;
        }
        $remaining = array_values(array_diff($flags, $answered));
        // When the run owns the start, the section can answer the end first.
        if (in_array(ServiceStructureValidator::FLAG_ENSEMBLE_DISAGREES, $answered, true)) {
            $otherEdge = $question === SectionReviewQuestion::StartPoint
                ? SectionReviewQuestions::ENSEMBLE_END_UNCONFIRMED
                : SectionReviewQuestions::ENSEMBLE_START_UNCONFIRMED;
            if (! in_array($otherEdge, $remaining, true)) {
                $remaining[] = $otherEdge;
            }
        }

        $reason = is_string($metadata['review_reason'] ?? null) ? $metadata['review_reason'] : null;
        // A hold no flag explains belongs to the question its recorded reason names, and only that
        // answer releases it; a hold with no recorded reason is released by whichever is answered.
        $bareHold = SectionReviewQuestions::bareHoldReason($section);
        $bareHoldAsksElsewhere = is_string($bareHold) && SectionReviewQuestion::forReason($bareHold) !== $question;

        if ($bareHoldAsksElsewhere) {
            // Left as it is.
        } elseif ($remaining === []) {
            unset($metadata['review_flags'], $metadata['review_reason']);
        } else {
            $metadata['review_flags'] = $remaining;
            if ($reason === null || ! in_array($reason, $remaining, true)) {
                $metadata['review_reason'] = $remaining[0];
            }
        }

        $now = now()->toIso8601String();
        $manualReview = is_array($metadata['manual_review'] ?? null) ? $metadata['manual_review'] : [];
        $manualReview['updated_at'] = $now;
        $manualReview['updated_by_user_id'] = $userId;
        $manualReview['answers'] = [
            ...(is_array($manualReview['answers'] ?? null) ? $manualReview['answers'] : []),
            $question->value => ['at' => $now, 'by_user_id' => $userId],
        ];

        if ($checkingEdges && in_array($question, [SectionReviewQuestion::StartPoint, SectionReviewQuestion::EndPoint], true)) {
            $manualReview['answers'][$question->value]['window'] = $window;
        }

        if ($question === SectionReviewQuestion::SongIdentity && $section->section_type === ServiceSectionType::Song) {
            $manualReview['song_match_reviewed_at'] = $now;
            $manualReview['song_match_reviewed_by_user_id'] = $userId;

            if ($section->song_match_type === ServiceSectionSongMatchType::Inferred) {
                $section->song_match_type = ServiceSectionSongMatchType::Confirmed;
            }
        }

        $metadata['manual_review'] = $manualReview;

        $stillHeld = SectionReviewFlagPolicy::requiresManualReview(
            $section->section_type,
            $remaining,
            is_string($metadata['sermon_reference'] ?? null) ? $metadata['sermon_reference'] : null,
        ) || $bareHoldAsksElsewhere
            || ($question !== SectionReviewQuestion::SongCheck && SongPublicationReviewHold::keepsHold($section, $metadata));

        $section->needs_manual_review = $stillHeld;
        $section->metadata = ServiceSectionMetadata::fromArray($metadata);

        return $answered;
    }
}
