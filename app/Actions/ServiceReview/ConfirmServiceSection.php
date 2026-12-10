<?php

declare(strict_types=1);

namespace App\Actions\ServiceReview;

use App\Actions\AcceptSermonRecutShortening;
use App\Data\ServiceSectionMetadata;
use App\Enums\ServiceSectionSongMatchType;
use App\Enums\ServiceSectionType;
use App\Models\ServiceSection;
use Illuminate\Validation\ValidationException;

class ConfirmServiceSection
{
    /**
     * Confirm a section's current classification and clear its manual-review state.
     *
     * Song matches that were inferred are promoted to confirmed. Unmatched song
     * sections remain unmatched, but the operator's decision that the match has
     * been reviewed is recorded so the section does not re-enter the queue.
     */
    public function execute(ServiceSection $section, int $userId): void
    {
        $flags = $section->metadata?->toArray()['review_flags'] ?? [];
        $flags = is_array($flags) ? array_values(array_filter($flags, 'is_string')) : [];

        $this->apply($section, $userId);

        $section->save();

        // Confirming a sermon held as a much shorter re-cut accepts the re-cut and resumes its run.
        app(AcceptSermonRecutShortening::class)->execute($section, $flags, $userId);

        // Any confirmation rechecks a run held for its sermon cut and releases it once the cut would pass (plan §4.8, F3; slice 2).
        app(ResumeAnsweredSermonComposition::class)->execute($section, $userId);
    }

    /**
     * Apply the shared review-clearing state without saving the section.
     *
     * SaveServiceSection uses this before it handles publication transitions,
     * so both review paths write the same audit metadata.
     */
    public function apply(ServiceSection $section, int $userId): void
    {
        $metadata = $section->metadata?->toArray() ?? [];
        if ($section->section_type === ServiceSectionType::Sermon
            && ($metadata['sermon_boundary']['method'] ?? null) === 'identified_sections'
            && ($metadata['sermon_boundary']['requires_review'] ?? false) === true) {
            throw ValidationException::withMessages(['sermon_section_ids' => 'Resolve the sermon membership and coverage using Save before confirming.']);
        }

        $now = now()->toIso8601String();
        $manualReview = is_array($metadata['manual_review'] ?? null)
            ? $metadata['manual_review']
            : [];

        unset($metadata['review_reason'], $metadata['review_flags']);

        $manualReview['updated_at'] = $now;
        $manualReview['updated_by_user_id'] = $userId;
        $manualReview['confirmed_at'] = $now;
        $manualReview['confirmed_by_user_id'] = $userId;

        if ($section->section_type === ServiceSectionType::Song) {
            $manualReview['song_match_reviewed_at'] = $now;
            $manualReview['song_match_reviewed_by_user_id'] = $userId;

            if ($section->song_match_type === ServiceSectionSongMatchType::Inferred) {
                $section->song_match_type = ServiceSectionSongMatchType::Confirmed;
            }
        }

        $metadata['manual_review'] = $manualReview;
        $section->needs_manual_review = false;
        $section->metadata = ServiceSectionMetadata::fromArray($metadata);
    }
}
