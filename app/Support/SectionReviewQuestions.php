<?php

declare(strict_types=1);

namespace App\Support;

use App\Actions\FlagSermonTextPredatesEvidence;
use App\Enums\SectionReviewQuestion;
use App\Enums\ServiceSectionPublicationStatus;
use App\Enums\ServiceSectionType;
use App\Models\ServiceSection;
use App\Services\ChurchService\Structure\EnsembleQuestionFocus;
use App\Services\ChurchService\Structure\ServiceStructureValidator;

/**
 * The questions still open on a section, in the order the review page asks them.
 *
 * The page shows the first and nothing else, and each answer settles only that question
 * ({@see SectionReviewQuestion}). A flag the policy no longer holds a section for asks nothing.
 */
final class SectionReviewQuestions
{
    /**
     * Left on a section in place of {@see ServiceStructureValidator::FLAG_ENSEMBLE_DISAGREES} once
     * its start is answered, so the end is asked as a question of its own.
     */
    public const ENSEMBLE_END_UNCONFIRMED = 'structure_ensemble_end_unconfirmed';

    public const ENSEMBLE_START_UNCONFIRMED = 'structure_ensemble_start_unconfirmed';

    /** @return list<string> Repairs must leave the underlying hold intact. */
    public static function repairs(ServiceSection $section): array
    {
        $repairs = [];
        if (in_array(FlagSermonTextPredatesEvidence::FLAG, $section->metadata->reviewFlags ?? [], true)) {
            $repairs[] = 'Rebuild the sermon transcript from the latest recording evidence.';
        }
        if ((PublicationCandidate::blockedCut($section)['reason'] ?? null) === 'edge_word_timings_missing') {
            $repairs[] = 'Regenerate word timings before cutting this clip again.';
        }

        return $repairs;
    }

    public static function talkWindow(ServiceSection $section): ?string
    {
        if ($section->section_type !== ServiceSectionType::ShortTalk || ! $section->hasResolvedTalkType()) {
            return null;
        }

        return implode(':', [ServiceStructureValidator::FLAG_LOW_CONFIDENCE, $section->section_type->value,
            (float) $section->start_time, (float) $section->end_time]);
    }

    /**
     * @param  list<string>  $reasonKeys  The section's review reasons from the dashboard query
     * @param  bool  $edgeRefused  Whether the section's cut was refused at an unresolved edge
     * @return list<SectionReviewQuestion>
     */
    public static function open(ServiceSection $section, array $reasonKeys, bool $edgeRefused = false): array
    {
        $metadata = $section->metadata?->toArray() ?? [];
        $flags = is_array($metadata['review_flags'] ?? null) ? array_values(array_filter($metadata['review_flags'], 'is_string')) : [];
        $reference = is_string($metadata['sermon_reference'] ?? null) ? $metadata['sermon_reference'] : null;
        $open = [];
        $window = self::talkWindow($section);
        $checkingEdges = $window !== null && in_array(ServiceStructureValidator::FLAG_LOW_CONFIDENCE, $flags, true);

        $repairs = self::repairs($section);
        foreach ($flags as $flag) {
            if ($flag === FlagSermonTextPredatesEvidence::FLAG) {
                continue;
            }
            if (! SectionReviewFlagPolicy::requiresManualReview($section->section_type, [$flag], $reference)) {
                continue;
            }
            if ($checkingEdges && $flag === ServiceStructureValidator::FLAG_LOW_CONFIDENCE) {
                if (($metadata['manual_review']['answers']['start_point']['window'] ?? null) !== $window) {
                    $open[] = SectionReviewQuestion::StartPoint;
                }
                $open[] = SectionReviewQuestion::EndPoint;

                continue;
            }
            if (in_array($flag, [ServiceStructureValidator::FLAG_ENSEMBLE_DISAGREES, self::ENSEMBLE_END_UNCONFIRMED, self::ENSEMBLE_START_UNCONFIRMED], true)) {
                $covered = self::ensembleEdges($section);
                if ($flag !== self::ENSEMBLE_END_UNCONFIRMED && ! in_array('start', $covered, true)) {
                    $open[] = SectionReviewQuestion::StartPoint;
                }
                if ($flag !== self::ENSEMBLE_START_UNCONFIRMED && ! in_array('end', $covered, true)) {
                    $open[] = SectionReviewQuestion::EndPoint;
                }

                continue;
            }
            $open[] = SectionReviewQuestion::forFlag($flag);
        }

        $has = static fn (string $key): bool => in_array($key, $reasonKeys, true);
        $songChecked = $has('song_publication_review')
            || (is_array($metadata['song_publication_review']['reasons'] ?? null) && $metadata['song_publication_review']['reasons'] !== []
                && $section->section_type === ServiceSectionType::Song);

        if ($has('low_confidence') && ! $checkingEdges) {
            $open[] = SectionReviewQuestion::ItemType;
        }
        if ($has('inferred_song_label') || $has('unmatched_song')) {
            $open[] = SectionReviewQuestion::SongIdentity;
        }
        if ($has('sermon_boundary_review')) {
            $open[] = SectionReviewQuestion::SermonParts;
        }
        if ($edgeRefused) {
            $open[] = SectionReviewQuestion::Edge;
        }
        if ($section->section_type === ServiceSectionType::ShortTalk && ! $section->isWithheldTalk()) {
            if ($has('talk_type_review')) {
                $open[] = SectionReviewQuestion::TalkType;
            }
            if ($has('speaker_review') || ! $section->hasResolvedTalkSpeaker()) {
                $open[] = SectionReviewQuestion::Speaker;
            }
        }
        if ($repairs === [] && $songChecked && $section->publication_status === ServiceSectionPublicationStatus::PendingApproval) {
            $open[] = SectionReviewQuestion::SongCheck;
        }
        // A hold no flag explains asks what its recorded reason names; with no reason, the general
        // question, unless another question is already being asked.
        $bareHold = self::bareHoldReason($section);
        if ($bareHold !== false) {
            if ($bareHold !== null) {
                $open[] = SectionReviewQuestion::forReason($bareHold);
            } elseif ($open === [] && ! $songChecked && $repairs === []) {
                $open[] = SectionReviewQuestion::Placement;
            }
        }
        if ($has('talk_replacement')) {
            $open[] = SectionReviewQuestion::Replacement;
        }
        if ($repairs === [] && $has('pending_approval')) {
            $open[] = SectionReviewQuestion::Publication;
        }

        $order = array_flip(array_map(static fn (SectionReviewQuestion $question): string => $question->value, SectionReviewQuestion::cases()));
        $open = array_values(array_unique($open, SORT_REGULAR));
        usort($open, static fn (SectionReviewQuestion $a, SectionReviewQuestion $b): int => $order[$a->value] <=> $order[$b->value]);

        return $open;
    }

    /** @return list<string> Edges explicitly disputed for this item, never an adjacent reading. */
    public static function ensembleEdges(ServiceSection $section): array
    {
        $bank = $section->processingLog?->processing_metadata?->raw['service_structure_ensemble'] ?? null;
        $evidence = is_array($bank) && $bank !== [] ? end($bank) : null;
        $disputes = is_array($evidence) ? ($evidence['composition']['disputes'] ?? null) : null;

        $covered = [];
        foreach (is_array($disputes) ? $disputes : [] as $dispute) {
            if (! is_array($dispute) || ($dispute['type'] ?? null) !== $section->section_type->value
                || ! is_numeric($dispute['start_time'] ?? null) || ! is_numeric($dispute['end_time'] ?? null)
                || ($dispute['absent_slots'] ?? []) !== []) {
                continue;
            }

            $versions = array_values(array_filter((array) ($dispute['alternatives'] ?? []),
                static fn (mixed $item): bool => is_array($item) && is_numeric($item['section']['start_time'] ?? null)
                    && is_numeric($item['section']['end_time'] ?? null)));
            $edges = $dispute['edges'] ?? EnsembleQuestionFocus::differences($versions);
            foreach ([$dispute, ...array_column($versions, 'section')] as $candidate) {
                if (abs((float) $candidate['start_time'] - $section->start_time) < EnsembleQuestionFocus::EDGE_TOLERANCE
                    && abs((float) $candidate['end_time'] - $section->end_time) < EnsembleQuestionFocus::EDGE_TOLERANCE) {
                    foreach (['start', 'end'] as $edge) {
                        if (is_array($edges) && in_array($edge, $edges, true)) {
                            $covered[] = $edge;
                        }
                    }
                    break;
                }
            }
        }

        return $covered;
    }

    /**
     * For a section held with no flag the policy holds it for, and no song check owning the hold,
     * its recorded reason (null when none was recorded); false when the hold is explained otherwise.
     */
    public static function bareHoldReason(ServiceSection $section): string|false|null
    {
        $metadata = $section->metadata?->toArray() ?? [];
        $flags = is_array($metadata['review_flags'] ?? null) ? array_values(array_filter($metadata['review_flags'], 'is_string')) : [];
        $reference = is_string($metadata['sermon_reference'] ?? null) ? $metadata['sermon_reference'] : null;
        $songChecked = $section->section_type === ServiceSectionType::Song
            && is_array($metadata['song_publication_review']['reasons'] ?? null) && $metadata['song_publication_review']['reasons'] !== [];

        if (! $section->needs_manual_review || $songChecked
            || SectionReviewFlagPolicy::requiresManualReview($section->section_type, $flags, $reference)) {
            return false;
        }

        return is_string($metadata['review_reason'] ?? null) && $metadata['review_reason'] !== '' ? $metadata['review_reason'] : null;
    }
}
