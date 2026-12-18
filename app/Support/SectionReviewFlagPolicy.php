<?php

declare(strict_types=1);

namespace App\Support;

use App\Enums\ServiceSectionType;
use App\Services\ChurchService\Structure\ServiceStructureValidator;

/**
 * Canonical rule for whether a section's structure review flags still warrant
 * manual review, given the section's type.
 *
 * Review flags fall into four buckets:
 *  - Always demoted: OoS cross-type inversion questions which OoS *item* a
 *    section aligns to, never the section's own quality.
 *  - Demoted on non-structural-uncertainty types (welcome/notices/prayer/other):
 *    low-confidence, micro-section, and — per OD-1 — OoS structure mismatch.
 *    For this filler the exact type has no downstream (publishing) effect, so a
 *    boundary/ordering doubt implies no operator action.
 *  - Demoted when the section already carries the fact the flag exists to
 *    obtain: a missing preached reading on a sermon that named its own passage.
 *  - Everything else forces review. A talk's source-audio dropout stays reviewable
 *    after E20 excision: removing dead media cannot recover the lost words.
 *
 * Shared by the detection path (ServiceStructure::toClassifiedSections) and the
 * backfill/cleanup commands so stored and freshly-detected sections agree.
 */
class SectionReviewFlagPolicy
{
    /**
     * Flags that never force manual review regardless of section type.
     *
     * Includes the suspected-closing-benediction flag: it only ever lands on a
     * short bible_reading at the very end of the service (a doxology/benediction
     * read verbatim), which is filler-by-position and already excluded from
     * sermon pairing — so it warrants no operator action even though
     * bible_reading is otherwise a structural-uncertainty type.
     *
     * @var array<int, string>
     */
    private const ALWAYS_DEMOTED_FLAGS = [
        ServiceStructureValidator::FLAG_OOS_CROSS_TYPE_INVERSION,
        ServiceStructureValidator::FLAG_BENEDICTION_SUSPECT,
    ];

    /**
     * Flags that force manual review only on section types whose structural
     * uncertainty has a downstream effect (song/sermon/reading/children's talk).
     *
     * @var array<int, string>
     */
    private const CONDITIONALLY_DEMOTED_FLAGS = [
        ServiceStructureValidator::FLAG_LOW_CONFIDENCE,
        ServiceStructureValidator::FLAG_MICRO_SECTION,
        ServiceStructureValidator::FLAG_MACRO_SECTION,
        ServiceStructureValidator::FLAG_OOS_STRUCTURE_MISMATCH,
    ];

    /**
     * @param  array<int, string>  $reviewFlags
     * @param  string|null  $sermonReference  The passage this section expounds, when the section
     *                                        is a sermon that named one. Decides
     *                                        {@see ServiceStructureValidator::FLAG_MISSING_PREACHED_READING}.
     */
    public static function requiresManualReview(
        ServiceSectionType $type,
        array $reviewFlags,
        ?string $sermonReference = null,
    ): bool {
        $requiresStructuralReview = $type->requiresStructuralUncertaintyReview();

        foreach ($reviewFlags as $reviewFlag) {
            if (in_array($reviewFlag, self::ALWAYS_DEMOTED_FLAGS, true)) {
                continue;
            }

            if (
                in_array($reviewFlag, self::CONDITIONALLY_DEMOTED_FLAGS, true)
                && ! $requiresStructuralReview
            ) {
                continue;
            }

            if ($reviewFlag === ServiceStructureValidator::FLAG_LOW_CONFIDENCE && ! self::lowConfidenceAsks($type)) {
                continue;
            }

            if (
                $reviewFlag === ServiceStructureValidator::FLAG_MISSING_PREACHED_READING
                && self::preachedPassageIsAlreadyKnown($sermonReference)
            ) {
                continue;
            }

            return true;
        }

        return false;
    }

    /**
     * Whether a section's low structural confidence is a question about the section itself.
     *
     * Not for a reading (operator 2026-11-27): it makes no clip of its own, so a doubt about its
     * bounds matters only where a sermon cuts it, and the sermon's composition asks it there
     * (`sermon_reading_bounds_unconfirmed`), holding the sermon until it is answered. Read by the
     * review dashboard too, so the flag and the dashboard reason agree.
     */
    public static function lowConfidenceAsks(ServiceSectionType $type): bool
    {
        return $type->requiresStructuralUncertaintyReview() && $type !== ServiceSectionType::BibleReading;
    }

    /**
     * A missing reading section is only actionable when the preached passage is
     * unknown.
     *
     * The flag fires on "no bible_reading section within the pairing window
     * before the sermon", which questions what surrounds the sermon rather than
     * the sermon's own boundaries — the span extracts correctly either way. What
     * a reviewer could actually supply is the Scripture reference, and a sermon
     * that stated its own passage has already supplied it. So the review is
     * raised only for a sermon about to publish with no reference at all.
     */
    private static function preachedPassageIsAlreadyKnown(?string $sermonReference): bool
    {
        return $sermonReference !== null && trim($sermonReference) !== '';
    }
}
