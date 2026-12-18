<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Enums\AudioProfile;
use App\Jobs\PrepareSectionPublicationCandidates;
use App\Models\ServiceSection;
use App\Services\Media\Audio\AudioTreatmentSettings;
use App\Support\MediaProcessingVersion;
use App\Support\PublicationCandidate;
use Illuminate\Support\Str;

/**
 * What {@see PrepareSectionPublicationCandidates} records for a candidate cut under
 * the current processing: a candidate publishes only when this still matches (§6.3).
 */
final class PublicationCandidateFixture
{
    /**
     * @param  array<string, mixed>  $overrides  the run's own settings for the profile at cut time
     * @param  array<string, mixed>  $report  further audio report fields (parts, loudness_misses)
     * @return array<string, mixed>
     */
    public static function current(AudioProfile $profile, array $overrides = [], array $report = []): array
    {
        return [
            'candidate_id' => (string) Str::uuid(),
            'media_processing' => MediaProcessingVersion::signature(),
            'audio_treatment' => self::audioReport($profile, $overrides, $report),
        ];
    }

    /**
     * Record, as preparation does, the bytes of the files the section's candidate names now.
     * Call it once the files are in place: reuse and publication check them (review finding 9).
     */
    public static function recordDigests(ServiceSection $section): ServiceSection
    {
        $section->refresh();
        $metadata = $section->metadata?->toArray() ?? [];
        $metadata['publication_candidate_extraction'] = [
            ...($metadata['publication_candidate_extraction'] ?? []),
            PublicationCandidate::DIGESTS_KEY => PublicationCandidate::digests($section, $section->extractedAssetDisk()),
        ];
        $section->update(['metadata' => $metadata]);

        return $section->fresh() ?? $section;
    }

    /**
     * The audio report a treated cut returns with its media.
     *
     * @param  array<string, mixed>  $overrides
     * @param  array<string, mixed>  $report
     * @return array<string, mixed>
     */
    public static function audioReport(AudioProfile $profile, array $overrides = [], array $report = []): array
    {
        return [
            'settings' => AudioTreatmentSettings::for($profile, $overrides)->toArray(),
            'loudness_misses' => [],
            'parts' => [],
            ...$report,
        ];
    }
}
