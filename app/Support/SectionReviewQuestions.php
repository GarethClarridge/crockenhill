<?php

declare(strict_types=1);

namespace App\Support;

use App\Enums\SectionReviewQuestion;
use App\Enums\ServiceSectionType;
use App\Models\ServiceSection;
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

        foreach ($flags as $flag) {
            if (! SectionReviewFlagPolicy::requiresManualReview($section->section_type, [$flag], $reference)) {
                continue;
            }
            if ($flag === ServiceStructureValidator::FLAG_ENSEMBLE_DISAGREES) {
                // The run's own question already asks exactly what the drafts disagree about.
                if (self::askedByEnsembleQuestion($section)) {
                    continue;
                }
                // Nothing records which edge was doubted, so each is asked on its own.
                $open[] = SectionReviewQuestion::StartPoint;
                $open[] = SectionReviewQuestion::EndPoint;

                continue;
            }
            $open[] = SectionReviewQuestion::forFlag($flag);
        }

        $has = static fn (string $key): bool => in_array($key, $reasonKeys, true);
        $songChecked = $has('song_publication_review')
            || (is_array($metadata['song_publication_review']['reasons'] ?? null) && $metadata['song_publication_review']['reasons'] !== []
                && $section->section_type === ServiceSectionType::Song);

        if ($has('low_confidence')) {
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
        if ($songChecked) {
            $open[] = SectionReviewQuestion::SongCheck;
        }
        // A hold no flag explains asks what its recorded reason names; with no reason, the general
        // question, unless another question is already being asked.
        $bareHold = self::bareHoldReason($section);
        if ($bareHold !== false) {
            if ($bareHold !== null) {
                $open[] = SectionReviewQuestion::forReason($bareHold);
            } elseif ($open === [] && ! $songChecked) {
                $open[] = SectionReviewQuestion::Placement;
            }
        }
        if ($has('pending_approval')) {
            $open[] = SectionReviewQuestion::Publication;
        }

        $order = array_flip(array_map(static fn (SectionReviewQuestion $question): string => $question->value, SectionReviewQuestion::cases()));
        $open = array_values(array_unique($open, SORT_REGULAR));
        usort($open, static fn (SectionReviewQuestion $a, SectionReviewQuestion $b): int => $order[$a->value] <=> $order[$b->value]);

        return $open;
    }

    /**
     * Whether an open question on the run's latest structure ensemble covers this section, so the
     * run's check asks the start, end or existence the drafts disagree about and the section
     * check does not ask it again.
     */
    public static function askedByEnsembleQuestion(ServiceSection $section): bool
    {
        $bank = $section->processingLog?->processing_metadata?->raw['service_structure_ensemble'] ?? null;
        $evidence = is_array($bank) && $bank !== [] ? end($bank) : null;
        $disputes = is_array($evidence) ? ($evidence['composition']['disputes'] ?? null) : null;

        if (! is_array($disputes)) {
            return false;
        }

        foreach ($disputes as $dispute) {
            if (is_array($dispute) && is_numeric($dispute['start_time'] ?? null) && is_numeric($dispute['end_time'] ?? null)
                && (float) $dispute['start_time'] < (float) $section->end_time
                && (float) $dispute['end_time'] > (float) $section->start_time) {
                return true;
            }
        }

        return false;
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
