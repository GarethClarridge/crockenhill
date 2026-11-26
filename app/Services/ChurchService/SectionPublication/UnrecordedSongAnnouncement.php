<?php

declare(strict_types=1);

namespace App\Services\ChurchService\SectionPublication;

use App\Data\ServiceSectionMetadata;
use App\Enums\ServiceSectionType;
use App\Models\ServiceSection;
use App\Services\ChurchService\Structure\ServiceStructureValidator;
use App\Support\SectionReviewFlagPolicy;

/**
 * The announcement of a song the recording never captured raises no question (E26).
 *
 * Structure detection types such an announcement as filler over the song's own order-of-service
 * item and flags it, because it may really be the song. Where {@see UnrecordedSong} shows the
 * song was never recorded, it is not: the item keeps its place and there is nothing to cut.
 * Measured 2026-11-26: all 23 such flags were a closing hymn announced as the recording ends;
 * 21 hold no music and are settled, 2 are heard starting and stay held.
 */
class UnrecordedSongAnnouncement
{
    public function __construct(private readonly UnrecordedSong $unrecordedSong) {}

    /**
     * The column changes that settle the section; empty when it is not such an announcement.
     *
     * @return array<string, mixed>
     */
    public function updatesFor(ServiceSection $section): array
    {
        $metadata = $section->metadata?->toArray() ?? [];
        $flags = is_array($metadata['review_flags'] ?? null)
            ? array_values(array_filter($metadata['review_flags'], 'is_string'))
            : [];
        $flag = ServiceStructureValidator::FLAG_OOS_TYPE_UNRESOLVED;

        if ($section->section_type !== ServiceSectionType::Other
            || ! in_array($flag, $flags, true)
            || $section->churchServiceItem?->semanticSectionType() !== ServiceSectionType::Song
            || $this->unrecordedSong->observe($section) === null) {
            return [];
        }

        $metadata['review_flags'] = array_values(array_diff($flags, [$flag]));

        if (($metadata['review_reason'] ?? null) === $flag) {
            unset($metadata['review_reason']);
        }

        return [
            'needs_manual_review' => SectionReviewFlagPolicy::requiresManualReview($section->section_type, $metadata['review_flags']),
            'metadata' => ServiceSectionMetadata::fromArray($metadata),
        ];
    }
}
