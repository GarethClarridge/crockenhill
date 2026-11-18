<?php

declare(strict_types=1);

namespace App\Actions;

use App\Data\ServiceSectionMetadata;
use App\Enums\ServiceSectionType;
use App\Enums\TalkType;
use App\Models\MediaProcessingLog;
use App\Models\Sermon;
use App\Models\ServiceSection;
use App\Services\Media\ExtractedMediaDurationProbe;
use App\Services\Sermon\SermonStorageService;
use App\Support\SectionReviewFlagPolicy;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Hold a re-cut that is much shorter than the recording already published for its sermon.
 *
 * Audio-only plan §4.10 (Q3b): re-cutting a whole service can rightly remove a closing hymn or
 * the chatter before the service, but a cut that comes out much shorter than the file visitors
 * already hear may have lost sermon. "Much shorter" is measured against the old playable file
 * itself, never its recorded duration column, and needs both thresholds: a few minutes and a
 * share of the whole (calibrated on ruled examples; see `replacement.shortening`). An old file
 * that cannot be measured holds the re-cut too, as unassessable, rather than passing it.
 *
 * The old file is measured on disk when this machine has it; a historic run whose intake
 * measured the incumbent's bytes carries that measurement, bound to their sha256, in
 * `processing_metadata.incumbent_recording`. Weekly and historic runs share the rule.
 *
 * A dropped last point or prayer can pass this check; the sermon-end checks (K16) hold those
 * independently. The operator decides; nothing is dropped automatically.
 */
class FlagSermonRecutShortening
{
    public const FLAG = 'sermon_recut_much_shorter';

    /** Where the last old duration came from: the file itself, or the intake's measurement of it. */
    private string $basis = 'measured_file';

    public function __construct(
        private readonly SermonStorageService $storage,
        private readonly ExtractedMediaDurationProbe $durations,
    ) {}

    /**
     * @return array<string, mixed>|null the assessment, or null when there is no incumbent recording
     */
    public function __invoke(MediaProcessingLog $run, float $newDuration): ?array
    {
        $incumbent = $this->incumbent($run);

        if (! $incumbent instanceof Sermon || blank($incumbent->audio_file_path)) {
            return null;
        }

        $oldDuration = $this->measuredOldDuration($run, $incumbent);
        $seconds = (float) config('media-processing.replacement.shortening.seconds', 120.0);
        $fraction = (float) config('media-processing.replacement.shortening.fraction', 0.10);
        $lost = $oldDuration === null ? null : $oldDuration - $newDuration;
        $held = $oldDuration === null || ($lost >= $seconds && $lost >= $fraction * $oldDuration);

        $assessment = [
            'incumbent_sermon_id' => $incumbent->id,
            'old_duration_seconds' => $oldDuration,
            'old_duration_basis' => $oldDuration === null ? 'unassessable' : $this->basis,
            'new_duration_seconds' => $newDuration,
            'lost_seconds' => $lost,
            'lost_fraction' => $lost === null || $oldDuration <= 0 ? null : $lost / $oldDuration,
            'thresholds' => ['seconds' => $seconds, 'fraction' => $fraction],
            'held' => $held,
        ];

        $run->writeProcessingMetadata(static function (array $metadata) use ($assessment): array {
            $metadata['recut_shortening'] = $assessment;

            return $metadata;
        });

        foreach ($run->serviceSections()->where('section_type', ServiceSectionType::Sermon->value)->get() as $section) {
            $this->apply($section, $held);
        }

        return $assessment;
    }

    /**
     * The sermon this run re-cuts: the one it is bound to, or the single sermon recorded for its
     * date and service. More than one candidate is not guessed between.
     */
    private function incumbent(MediaProcessingLog $run): ?Sermon
    {
        if ($run->sermon instanceof Sermon) {
            return $run->sermon;
        }

        if ($run->extracted_date === null || $run->extracted_service === null) {
            return null;
        }

        $candidates = Sermon::query()
            ->whereDate('date', $run->extracted_date->toDateString())
            ->where('service', $run->extracted_service)
            ->where('content_type', TalkType::Sermon)
            ->limit(2)
            ->get();

        return $candidates->count() === 1 ? $candidates->first() : null;
    }

    private function measuredOldDuration(MediaProcessingLog $run, Sermon $incumbent): ?float
    {
        $info = $this->storage->getSermonFileInfo($incumbent);

        try {
            $disk = Storage::disk($info['disk']);

            if ($disk->exists($info['path'])) {
                $this->basis = 'measured_file';

                return $this->durations->durationOf($disk->path($info['path']));
            }
        } catch (Throwable) {
            // Fall through to the intake's measurement of the same bytes, or hold as unassessable.
        }

        $recorded = data_get($run->processing_metadata?->toArray(), 'incumbent_recording');

        if (is_array($recorded)
            && ($recorded['sermon_id'] ?? null) === $incumbent->id
            && is_numeric($recorded['duration_seconds'] ?? null)
            && is_string($recorded['sha256'] ?? null)) {
            $this->basis = 'intake_measurement:'.$recorded['sha256'];

            return (float) $recorded['duration_seconds'];
        }

        return null;
    }

    private function apply(ServiceSection $section, bool $owed): void
    {
        $metadata = $section->metadata?->toArray() ?? [];
        $flags = array_values(array_filter(
            is_array($metadata['review_flags'] ?? null) ? $metadata['review_flags'] : [],
            'is_string',
        ));

        if (in_array(self::FLAG, $flags, true) === $owed) {
            return;
        }

        $without = array_values(array_filter($flags, static fn (string $flag): bool => $flag !== self::FLAG));
        $metadata['review_flags'] = $owed ? [...$without, self::FLAG] : $without;

        $section->metadata = ServiceSectionMetadata::fromArray($metadata);
        $section->needs_manual_review = SectionReviewFlagPolicy::requiresManualReview(
            $section->section_type,
            $metadata['review_flags'],
            is_string($metadata['sermon_reference'] ?? null) ? $metadata['sermon_reference'] : null,
        );
        $section->save();
    }
}
