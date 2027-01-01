<?php

declare(strict_types=1);

namespace App\Actions;

use App\Data\ServiceSectionMetadata;
use App\Enums\ServiceSectionType;
use App\Models\MediaProcessingLog;
use App\Models\ServiceSection;
use App\Services\ChurchService\OutputEdgeWordTimings;
use App\Services\Media\Audio\RecordingTailAssessment;
use App\Services\Media\Audio\RmsAnalysisService;
use App\Support\SectionReviewFlagPolicy;
use App\Support\ServiceArtifactDisk;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * R1 at the cut (audio-only plan §4.7): measure how the recording ends, trim a sermon span that
 * runs into digital padding back to the last sound, and hold an ambiguous ending for review.
 *
 * The decision is recorded on the run (`recording_tail`); sermon creation applies its
 * `partial_recording` to the sermon, unless the flag was set by hand. Weekly and historic alike:
 * on the 475 stored weekly runs measured on 2026-11-19 no sermon ran into a padded tail, and the
 * 48 gated tails after the service were left alone.
 *
 * @phpstan-import-type Tail from RecordingTailAssessment
 */
class FlagSermonRunsIntoRecordingEnd
{
    public function __construct(
        private readonly RecordingTailAssessment $assessment,
        private readonly RmsAnalysisService $levels,
        private readonly OutputEdgeWordTimings $transcript,
    ) {}

    /**
     * @param  list<array{start_time: float, end_time: float}>  $segments  the sermon's planned spans
     * @return float|null where the last span must end instead, when it runs into padding
     */
    public function __invoke(MediaProcessingLog $run, array $segments): ?float
    {
        $assessment = $this->assess($run, $segments);

        if ($assessment === null) {
            return null;
        }

        $run->writeProcessingMetadata(static function (array $metadata) use ($assessment): array {
            $metadata['recording_tail'] = $assessment;

            return $metadata;
        });

        foreach ($run->serviceSections()->where('section_type', ServiceSectionType::Sermon->value)->get() as $section) {
            $this->apply($section, $assessment['decision'] === 'ambiguous_ending');
        }

        return isset($assessment['trimmed_from_seconds']) ? $assessment['trim_to_seconds'] : null;
    }

    /**
     * What the ending is judged to be, recording nothing. `trimmed_from_seconds` is there only when the end must move to
     * `trim_to_seconds`.
     *
     * @param  list<array{start_time: float, end_time: float}>  $segments  the sermon's planned spans
     * @return Tail|null Null when the run has no sermon spans or no readable levels
     */
    public function assess(MediaProcessingLog $run, array $segments): ?array
    {
        $last = array_key_last($segments);
        $rms = $this->rms($run);

        if ($last === null || $rms === null) {
            return null;
        }

        $sermonEnd = $segments[$last]['end_time'];
        $assessment = $this->assessment->assess($rms, $sermonEnd, $this->cues($run), (float) $segments[$last]['start_time']);
        $trimTo = $assessment['trim_to_seconds'];

        return $trimTo !== null && $sermonEnd > $trimTo && $trimTo > $segments[$last]['start_time']
            ? [...$assessment, 'trimmed_from_seconds' => $sermonEnd] : $assessment;
    }

    /** @return list<array{time: float, rms: float}>|null */
    private function rms(MediaProcessingLog $run): ?array
    {
        $path = $run->rms_log_path;

        if (! is_string($path) || $path === '') {
            return null;
        }

        try {
            $content = Storage::disk(ServiceArtifactDisk::for($path))->get($path);
        } catch (Throwable) {
            return null;
        }

        return is_string($content) ? $this->levels->extractRmsData($content) : null;
    }

    /** @return list<array{start: float, end: float, text: string}> */
    private function cues(MediaProcessingLog $run): array
    {
        try {
            return $this->transcript->cues($run);
        } catch (Throwable) {
            // No readable words leaves an ending that runs into silence ambiguous, never lost.
            return [];
        }
    }

    private function apply(ServiceSection $section, bool $owed): void
    {
        $metadata = $section->metadata?->toArray() ?? [];
        $flags = array_values(array_filter(
            is_array($metadata['review_flags'] ?? null) ? $metadata['review_flags'] : [],
            'is_string',
        ));

        if (in_array(RecordingTailAssessment::FLAG, $flags, true) === $owed) {
            return;
        }

        $without = array_values(array_filter($flags, static fn (string $flag): bool => $flag !== RecordingTailAssessment::FLAG));
        $metadata['review_flags'] = $owed ? [...$without, RecordingTailAssessment::FLAG] : $without;

        $section->metadata = ServiceSectionMetadata::fromArray($metadata);
        $section->needs_manual_review = SectionReviewFlagPolicy::requiresManualReview(
            $section->section_type,
            $metadata['review_flags'],
            is_string($metadata['sermon_reference'] ?? null) ? $metadata['sermon_reference'] : null,
        );
        $section->save();
    }
}
