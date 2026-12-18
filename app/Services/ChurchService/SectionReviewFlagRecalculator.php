<?php

declare(strict_types=1);

namespace App\Services\ChurchService;

use App\Actions\HoldSectionForContentReview;
use App\Data\ServiceSectionMetadata;
use App\Enums\ServiceSectionSongMatchType;
use App\Enums\ServiceSectionType;
use App\Models\ServiceSection;
use App\Services\ChurchService\SectionPublication\UnrecordedSongReview;
use App\Services\ChurchService\Structure\ServiceStructureValidator;
use App\Support\BirthdaySong;
use App\Support\SectionReviewFlagPolicy;
use App\Support\SongCatalogueTitlePolicy;
use App\Support\SongPublicationReviewHold;

/**
 * Re-derives a section's review state from its own persisted metadata, so
 * services processed before a policy change stop carrying stale review flags.
 *
 * Reads stored review flags, current plan links and song-match confidence. Returns
 * the column changes needed to bring the row in line with current policy, or an
 * empty array when nothing changes (idempotent).
 */
class SectionReviewFlagRecalculator
{
    /**
     * Flags that ask about a section's alignment to a printed *song* item, and
     * so mean nothing once the section is retyped away from `song`.
     *
     * Only `unmatched_song_section` was stripped originally, which left
     * `song_alignment_inferred` behind on a section that is no longer a song.
     * That residue is not inert: the policy reads it as review-worthy, so the
     * two passes disagreed about rows a retype had deliberately cleared, and
     * {@see SectionStructureFlagRederiver} had to carry a note explaining why it
     * declined to act on them. The retype owns this, so it strips the whole set.
     *
     * @var list<string>
     */
    public const SONG_ALIGNMENT_FLAGS = [
        'unmatched_song_section',
        'song_alignment_inferred',
        'song_name_reference_only',
        'song_title_marker_mismatch',
        SongCatalogueTitlePolicy::FLAG_IDENTITY_UNVERIFIED_FROM_SUSPECT_TRANSCRIPT,
        SongCatalogueTitlePolicy::FLAG_IDENTITY_CONTRADICTED_BY_LYRICS,
        SongCatalogueTitlePolicy::FLAG_IDENTITY_SINGLE_SOURCE,
    ];

    /**
     * @return array<string, mixed>
     */
    public function updatesFor(ServiceSection $section): array
    {
        $metadata = $section->metadata?->toArray() ?? [];
        $reviewFlags = is_array($metadata['review_flags'] ?? null)
            ? array_values(array_filter($metadata['review_flags'], 'is_string'))
            : [];

        $birthdayUpdates = BirthdaySong::updatesFor($section);

        if ($birthdayUpdates !== []) {
            return $birthdayUpdates;
        }

        $unrecordedUpdates = app(UnrecordedSongReview::class)->updatesFor($section);

        if ($unrecordedUpdates !== []) {
            return $unrecordedUpdates;
        }

        // A `song` section the segmenter detected as speech that never matched a
        // song is a spoken announcement, not a sung item — retype it to `Other`
        // filler and drop the song-match review state so it stops asking to be
        // confirmed as a song. Stripping the stale flag is essential: left in
        // place, a later recompute would re-derive needs_manual_review from it.
        if ($this->isSpokenSongAnnouncement($section, $metadata, $reviewFlags)) {
            return $this->spokenAnnouncementUpdates($metadata, $reviewFlags);
        }

        // A section retyped away from `song` before the strip above covered the
        // whole set keeps flags that ask about song alignment, and the retype
        // cannot revisit it: isSpokenSongAnnouncement() requires `song`, so once
        // retyped nothing matches it again. Strip the residue where it sits.
        if ($section->section_type !== ServiceSectionType::Song
            && array_intersect($reviewFlags, self::SONG_ALIGNMENT_FLAGS) !== []) {
            return $this->songAlignmentResidueUpdates($section, $metadata, $reviewFlags);
        }

        $updates = [];
        if (in_array(ServiceStructureValidator::FLAG_OOS_SHARED_ITEM, $reviewFlags, true)
            && $this->noLongerSharesItem($section)) {
            $reviewFlags = array_values(array_diff($reviewFlags, [ServiceStructureValidator::FLAG_OOS_SHARED_ITEM]));
            $metadata['review_flags'] = $reviewFlags;
            if (($metadata['review_reason'] ?? null) === ServiceStructureValidator::FLAG_OOS_SHARED_ITEM) {
                unset($metadata['review_reason']);
            }
            $updates['metadata'] = ServiceSectionMetadata::fromArray($metadata);
        }
        $sources = is_array($metadata['identity_sources'] ?? null) ? $metadata['identity_sources'] : [];

        if (in_array(SongCatalogueTitlePolicy::FLAG_IDENTITY_UNVERIFIED_FROM_SUSPECT_TRANSCRIPT, $reviewFlags, true)
            && ! SongCatalogueTitlePolicy::suspectTranscriptVetoStands($sources)) {
            $reviewFlags = array_values(array_diff($reviewFlags, [SongCatalogueTitlePolicy::FLAG_IDENTITY_UNVERIFIED_FROM_SUSPECT_TRANSCRIPT]));
            $metadata['review_flags'] = $reviewFlags;

            if (($metadata['review_reason'] ?? null) === SongCatalogueTitlePolicy::FLAG_IDENTITY_UNVERIFIED_FROM_SUSPECT_TRANSCRIPT) {
                unset($metadata['review_reason']);
            }

            $updates['metadata'] = ServiceSectionMetadata::fromArray($metadata);
        }

        if ($section->section_type === ServiceSectionType::Song
            && $section->song_match_type === ServiceSectionSongMatchType::Confirmed
            && in_array(ServiceStructureValidator::FLAG_OOS_SAME_TYPE_INVERSION, $reviewFlags, true)
            && SongCatalogueTitlePolicy::performanceExplainsOrder($sources)) {
            $reviewFlags = array_values(array_diff($reviewFlags, [ServiceStructureValidator::FLAG_OOS_SAME_TYPE_INVERSION]));
            $metadata['review_flags'] = $reviewFlags;

            if (($metadata['review_reason'] ?? null) === ServiceStructureValidator::FLAG_OOS_SAME_TYPE_INVERSION) {
                unset($metadata['review_reason']);
            }

            $updates['metadata'] = ServiceSectionMetadata::fromArray($metadata);
        }

        // The flags are only one of the two sources of a song's hold; the
        // publication review's is not in them, and is not this pass's to clear.
        $needsManualReview = SectionReviewFlagPolicy::requiresManualReview(
            $section->section_type,
            $reviewFlags,
            is_string($metadata['sermon_reference'] ?? null) ? $metadata['sermon_reference'] : null,
        ) || SongPublicationReviewHold::keepsHold($section, $metadata);

        if ($section->needs_manual_review !== $needsManualReview) {
            $updates['needs_manual_review'] = $needsManualReview;
        }

        $matchConfidence = $metadata['transcript_song_match']['confidence'] ?? null;

        // Promotion asks the same question the matching job asked, so it must
        // ask it the same way: confidence alone would re-confirm the very
        // sections a marker mismatch holds back, which score 0.95–1.00 precisely
        // because confidence was never what demoted them.
        if (
            $section->section_type === ServiceSectionType::Song
            && $section->song_match_type === ServiceSectionSongMatchType::Inferred
            && is_numeric($matchConfidence)
            && SongCatalogueTitlePolicy::writesCatalogueTitle((float) $matchConfidence, $reviewFlags, $sources)
        ) {
            $updates['song_match_type'] = ServiceSectionSongMatchType::Confirmed;
        }

        return $updates;
    }

    /**
     * @param  array<string, mixed>  $metadata
     * @param  array<int, string>  $reviewFlags
     */
    private function isSpokenSongAnnouncement(ServiceSection $section, array $metadata, array $reviewFlags): bool
    {
        if ($section->section_type !== ServiceSectionType::Song) {
            return false;
        }

        if (($metadata['detected_segment_class'] ?? null) !== 'speech') {
            return false;
        }

        return $section->song_match_type === ServiceSectionSongMatchType::Unmatched
            || in_array('unmatched_song_section', $reviewFlags, true);
    }

    /**
     * Drop song-alignment flags from a section that is no longer a song, and
     * re-derive its review state from whatever genuinely remains.
     *
     * Deliberately re-derives rather than forcing `false`: a section may hold
     * other flags that still warrant review on their own terms, and this pass
     * has no standing to withdraw those.
     *
     * @param  array<string, mixed>  $metadata
     * @param  array<int, string>  $reviewFlags
     * @return array<string, mixed>
     */
    private function songAlignmentResidueUpdates(
        ServiceSection $section,
        array $metadata,
        array $reviewFlags,
    ): array {
        $remaining = array_values(array_filter(
            $reviewFlags,
            static fn (string $flag): bool => ! in_array($flag, self::SONG_ALIGNMENT_FLAGS, true),
        ));

        $metadata['review_flags'] = $remaining;

        if (in_array($metadata['review_reason'] ?? null, self::SONG_ALIGNMENT_FLAGS, true)) {
            unset($metadata['review_reason']);
        }

        $needsManualReview = SectionReviewFlagPolicy::requiresManualReview(
            $section->section_type,
            $remaining,
            is_string($metadata['sermon_reference'] ?? null) ? $metadata['sermon_reference'] : null,
        );

        return [
            'needs_manual_review' => $needsManualReview,
            'metadata' => ServiceSectionMetadata::fromArray($metadata),
        ];
    }

    /**
     * @param  array<string, mixed>  $metadata
     * @param  array<int, string>  $reviewFlags
     * @return array<string, mixed>
     */
    private function spokenAnnouncementUpdates(array $metadata, array $reviewFlags): array
    {
        $metadata['review_flags'] = array_values(array_filter(
            $reviewFlags,
            static fn (string $flag): bool => ! in_array($flag, self::SONG_ALIGNMENT_FLAGS, true),
        ));

        if (in_array($metadata['review_reason'] ?? null, self::SONG_ALIGNMENT_FLAGS, true)) {
            unset($metadata['review_reason']);
        }

        // The retype settles whether this is a song. It says nothing about an
        // operator's content hold, so it must not withdraw one.
        return [
            'section_type' => ServiceSectionType::Other,
            'song_match_type' => null,
            'needs_manual_review' => HoldSectionForContentReview::isHeld($metadata['review_flags']),
            'metadata' => ServiceSectionMetadata::fromArray($metadata),
        ];
    }

    /** A missing link cannot prove that the two claims have separated. */
    private function noLongerSharesItem(ServiceSection $section): bool
    {
        $serviceId = $section->processingLog->church_service_id;
        if ($serviceId === null || $section->church_service_item_id === null
            || $section->churchServiceItem?->church_service_id !== $serviceId) {
            return false;
        }

        $others = ServiceSection::query()
            ->where('media_processing_log_id', $section->media_processing_log_id)
            ->whereKeyNot($section->id)
            ->with('churchServiceItem')
            ->get();
        $distinctLink = false;
        foreach ($others as $other) {
            if ($other->church_service_item_id === $section->church_service_item_id) {
                return false;
            }
            if ($other->churchServiceItem?->church_service_id === $serviceId) {
                $distinctLink = true;
            } elseif (in_array(ServiceStructureValidator::FLAG_OOS_SHARED_ITEM, $other->metadata->reviewFlags ?? [], true)) {
                return false;
            }
        }

        return $distinctLink;
    }
}
