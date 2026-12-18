<?php

declare(strict_types=1);

namespace App\Support;

use App\Actions\HoldSectionForContentReview;
use App\Data\ServiceSectionMetadata;
use App\Enums\ServiceSectionType;
use App\Models\ServiceSection;

/**
 * Register S13: a birthday song keeps its place in the order of service, but is never a song
 * output or a question. Its section stays a song, carries no catalogue match and is marked
 * with {@see self::METADATA_KEY}, which the review queries read.
 *
 * Shared by song matching and the stored-row re-derivation so both answer the same way.
 */
class BirthdaySong
{
    public const METADATA_KEY = 'birthday_song';

    public static function named(?string $title): bool
    {
        if ($title === null) {
            return false;
        }

        $words = trim((string) preg_replace('/[^a-z]+/', ' ', mb_strtolower($title)));

        return $words === 'happy birthday' || $words === 'happy birthday to you';
    }

    /**
     * The column changes that settle a birthday song section; empty when it is not one or is
     * already settled. A hold or flag unrelated to naming the song stays.
     *
     * @return array<string, mixed>
     */
    public static function updatesFor(ServiceSection $section): array
    {
        $metadata = $section->metadata?->toArray() ?? [];
        $hint = $metadata['song_title_hint'] ?? null;

        if ($section->section_type !== ServiceSectionType::Song
            || $section->isBirthdaySong()
            || (! self::named($section->title) && ! self::named(is_string($hint) ? $hint : null))) {
            return [];
        }

        $reviewFlags = is_array($metadata['review_flags'] ?? null) ? $metadata['review_flags'] : [];
        $reviewFlags = array_values(array_filter(
            $reviewFlags,
            static fn (mixed $flag): bool => is_string($flag) && $flag !== 'unmatched_song_section',
        ));
        $metadata['review_flags'] = $reviewFlags;
        $metadata[self::METADATA_KEY] = true;

        if (($metadata['review_reason'] ?? null) === 'unmatched_song_section') {
            unset($metadata['review_reason']);
        }

        return [
            'song_match_type' => null,
            'needs_manual_review' => HoldSectionForContentReview::isHeld($reviewFlags)
                || SectionReviewFlagPolicy::requiresManualReview($section->section_type, $reviewFlags, null)
                || SongPublicationReviewHold::keepsHold($section, $metadata),
            'metadata' => ServiceSectionMetadata::fromArray($metadata),
        ];
    }
}
