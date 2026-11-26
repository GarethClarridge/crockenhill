<?php

declare(strict_types=1);

namespace App\Services\ChurchService\SectionPublication;

use App\Data\ServiceSectionMetadata;
use App\Enums\ServiceSectionType;
use App\Models\ServiceSection;
use App\Services\ChurchService\Structure\ServiceStructureValidator;
use App\Support\SectionReviewFlagPolicy;

/**
 * What a song the recording never captured ({@see UnrecordedSong}) does not ask (E26).
 *
 * - **Its section typed as a song** makes no clip, so nothing about a clip is a question:
 *   its length, its boundaries, the silence over it, its publication review. Which song it was
 *   still counts in the service record, so identity doubts and content holds stay.
 * - **Its announcement typed as filler** over the song's order-of-service item is flagged
 *   because it may really be the song; where the song was never recorded, it is not.
 *
 * Measured 2026-11-26: 14 song sections in review and 21 closing announcements.
 */
class UnrecordedSongReview
{
    /** @var list<string> */
    private const CLIP_FLAGS = [
        ServiceStructureValidator::FLAG_MICRO_SECTION,
        ServiceStructureValidator::FLAG_LOW_CONFIDENCE,
        ServiceStructureValidator::FLAG_SONG_OVER_DEAD_FEED,
    ];

    public function __construct(private readonly UnrecordedSong $unrecordedSong) {}

    /**
     * The column changes that settle the section; empty when there is nothing to settle.
     *
     * @return array<string, mixed>
     */
    public function updatesFor(ServiceSection $section): array
    {
        $metadata = $section->metadata?->toArray() ?? [];
        $flags = is_array($metadata['review_flags'] ?? null)
            ? array_values(array_filter($metadata['review_flags'], 'is_string'))
            : [];

        $moot = match (true) {
            $section->section_type === ServiceSectionType::Song => self::CLIP_FLAGS,
            $section->section_type === ServiceSectionType::Other
                && $section->churchServiceItem?->semanticSectionType() === ServiceSectionType::Song => [ServiceStructureValidator::FLAG_OOS_TYPE_UNRESOLVED],
            default => [],
        };
        $remaining = array_values(array_diff($flags, $moot));
        $clipReview = $section->section_type === ServiceSectionType::Song && isset($metadata['song_publication_review']);

        // Cheapest first: reading the audio evidence only for a section that asks something.
        if (($remaining === $flags && ! $clipReview) || $this->unrecordedSong->observe($section) === null) {
            return [];
        }

        $metadata['review_flags'] = $remaining;

        if ($clipReview) {
            unset($metadata['song_publication_review']);
        }

        if (in_array($metadata['review_reason'] ?? null, $moot, true)) {
            unset($metadata['review_reason']);
        }

        return [
            'needs_manual_review' => SectionReviewFlagPolicy::requiresManualReview($section->section_type, $remaining),
            'metadata' => ServiceSectionMetadata::fromArray($metadata),
        ];
    }
}
