<?php

declare(strict_types=1);

namespace App\Actions;

use App\Data\ServiceSectionMetadata;
use App\Enums\ServiceSectionType;
use App\Enums\TalkType;
use App\Models\MediaProcessingLog;
use App\Models\Sermon;
use App\Models\ServiceSection;
use App\Services\HistoricMedia\HistoricAssetPromotion;
use App\Services\Media\ExtractedMediaDurationProbe;
use App\Services\Sermon\PublicSermonProtection;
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
 * The incumbent is measured, and its bytes hashed, *before* the re-cut is written
 * ({@see self::measureIncumbent()}), and a held re-cut never reaches the sermon: extraction stages
 * it at its own key and parks the run before submission, so the published file keeps serving its
 * original bytes throughout review. The operator's acceptance ({@see AcceptSermonRecutShortening})
 * is bound to the incumbent's hash and the re-cut's length, so the resumed run passes this check
 * for that comparison and no other.
 *
 * A dropped last point or prayer can pass this check; the sermon-end checks (K16) hold those
 * independently. The operator decides; nothing is dropped automatically.
 */
class FlagSermonRecutShortening
{
    public const FLAG = 'sermon_recut_much_shorter';

    /** Run metadata holding the operator's acceptance of one held comparison. */
    public const ACCEPTANCE_KEY = 'recut_shortening_acceptance';

    /** The `sermon_binding.source` of a run the operator's identity bindings tied to an archive row. */
    private const ARCHIVE_BINDING_SOURCE = 'audio_only_identity_bindings';

    /** What `waived` records when the archive binding stood in for the operator's confirmation. */
    public const WAIVED_BY_ARCHIVE_BINDING = 'archive_binding';

    /** How far the resumed re-cut may differ in length from the one the operator accepted. */
    private const ACCEPTED_LENGTH_TOLERANCE_SECONDS = 1.0;

    public function __construct(
        private readonly SermonStorageService $storage,
        private readonly ExtractedMediaDurationProbe $durations,
    ) {}

    /**
     * The published recording this run would replace, measured and hashed as it stands now.
     *
     * Call it before anything is written for the re-cut: a re-extraction of the same run used to
     * overwrite the published key first, and then measured the new bytes as the old.
     *
     * @return array{sermon_id: int, audio_file_path: string, duration_seconds: float|null, basis: string, sha256: string|null}|null
     */
    public function measureIncumbent(MediaProcessingLog $run): ?array
    {
        $incumbent = $this->incumbent($run);

        if (! $incumbent instanceof Sermon || blank($incumbent->audio_file_path)) {
            return null;
        }

        $info = $this->storage->getSermonFileInfo($incumbent);

        try {
            $measured = $this->measureBytes($info['disk'], $info['path'])
                ?? $this->measureAwaitingPromotion($incumbent, $info['path']);

            if ($measured !== null) {
                return [
                    'sermon_id' => $incumbent->id,
                    'audio_file_path' => (string) $incumbent->audio_file_path,
                    'duration_seconds' => $measured['duration_seconds'],
                    'basis' => 'measured_file',
                    'sha256' => $measured['sha256'],
                ];
            }
        } catch (Throwable) {
            // Fall through to the intake's measurement of the same bytes, or hold as unassessable.
        }

        $recorded = data_get($run->processing_metadata?->toArray(), 'incumbent_recording');

        // The intake measured the file the sermon played at dispatch; a sermon that plays another since is not it.
        if (is_array($recorded)
            && ($recorded['sermon_id'] ?? null) === $incumbent->id
            && (! is_string($recorded['audio_file_path'] ?? null) || $recorded['audio_file_path'] === $incumbent->audio_file_path)
            && is_numeric($recorded['duration_seconds'] ?? null)
            && is_string($recorded['sha256'] ?? null)) {
            return [
                'sermon_id' => $incumbent->id,
                'audio_file_path' => (string) $incumbent->audio_file_path,
                'duration_seconds' => (float) $recorded['duration_seconds'],
                'basis' => 'intake_measurement:'.$recorded['sha256'],
                'sha256' => $recorded['sha256'],
            ];
        }

        return [
            'sermon_id' => $incumbent->id,
            'audio_file_path' => (string) $incumbent->audio_file_path,
            'duration_seconds' => null,
            'basis' => 'unassessable',
            'sha256' => null,
        ];
    }

    /**
     * `$measured` is the incumbent as {@see self::measureIncumbent()} found it before the cut; it is
     * measured now when omitted, which is only right when nothing has been written for the re-cut.
     *
     * `$spans` are the re-cut's spans, which an operator's acceptance is bound to as well as its length.
     *
     * @param  array{sermon_id: int, audio_file_path: string, duration_seconds: float|null, basis: string, sha256: string|null}|null  $measured
     * @param  list<array{start_time: float, end_time: float}>|null  $spans
     * @return array{held: bool, old_duration_seconds: float|null, lost_seconds: float|null, incumbent_sermon_id: int, incumbent_audio_file_path: string, incumbent_sha256: string|null, old_duration_basis: string, new_duration_seconds: float, new_spans_sha256: string|null, lost_fraction: float|null, thresholds: array{seconds: float, fraction: float}, accepted: mixed, waived: string|null}|null the assessment, or null when there is no incumbent recording
     */
    public function __invoke(MediaProcessingLog $run, float $newDuration, ?array $measured = null, ?array $spans = null): ?array
    {
        $measured ??= $this->measureIncumbent($run);

        if ($measured === null) {
            return null;
        }

        $oldDuration = $measured['duration_seconds'];
        $seconds = (float) config('media-processing.replacement.shortening.seconds', 120.0);
        $fraction = (float) config('media-processing.replacement.shortening.fraction', 0.10);
        $lost = $oldDuration === null ? null : $oldDuration - $newDuration;
        $held = $oldDuration === null || ($lost >= $seconds && $lost >= $fraction * $oldDuration);
        $spansDigest = $spans === null ? null : self::spansDigest($spans);
        $acceptance = $held ? $this->acceptanceCovering($run, $measured, $newDuration, $spansDigest) : null;
        $waived = $held && $acceptance === null && $this->isApprovedWholeSide($run, $measured);

        $assessment = [
            'incumbent_sermon_id' => $measured['sermon_id'],
            'incumbent_audio_file_path' => $measured['audio_file_path'],
            'incumbent_sha256' => $measured['sha256'],
            'old_duration_seconds' => $oldDuration,
            'old_duration_basis' => $measured['basis'],
            'new_duration_seconds' => $newDuration,
            'new_spans_sha256' => $spansDigest,
            'lost_seconds' => $lost,
            'lost_fraction' => $lost === null || $oldDuration <= 0 ? null : $lost / $oldDuration,
            'thresholds' => ['seconds' => $seconds, 'fraction' => $fraction],
            'held' => $held && $acceptance === null && ! $waived,
            'accepted' => $acceptance,
            'waived' => $waived ? self::WAIVED_BY_ARCHIVE_BINDING : null,
        ];
        $held = $assessment['held'];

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
     * The re-cut's spans as one digest, rounded to the millisecond the plan places them at.
     *
     * @param  list<array{start_time: float, end_time: float}>  $spans
     */
    public static function spansDigest(array $spans): string
    {
        return hash('sha256', json_encode(array_map(static fn (array $span): array => [
            round((float) $span['start_time'], 3), round((float) $span['end_time'], 3),
        ], $spans), JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
    }

    /**
     * Whether the incumbent is still the whole side the operator's identity bindings declared this run replaces.
     *
     * Such a row holds a whole side nobody hears, and the ruling (11-20) is that the pipeline's
     * cut replaces it, so a much shorter cut is the expected outcome and not a reason to hold. The
     * loss is still measured and recorded on the assessment.
     *
     * The source label alone is not enough (review finding 13, 2026-11-23): it also waived an incumbent nobody could
     * measure and a sermon an earlier round had already cut. The waiver holds only for the bound sermon, measured,
     * with the bytes the intake hashed and the stored path it saw.
     *
     * @param  array{sermon_id: int, audio_file_path: string, duration_seconds: float|null, basis: string, sha256: string|null}  $measured
     */
    private function isApprovedWholeSide(MediaProcessingLog $run, array $measured): bool
    {
        $metadata = $run->processing_metadata?->toArray() ?? [];
        $recorded = $metadata['incumbent_recording'] ?? null;

        return data_get($metadata, 'sermon_binding.source') === self::ARCHIVE_BINDING_SOURCE
            && data_get($metadata, 'sermon_binding.main_sermon_id') === $measured['sermon_id']
            && $measured['duration_seconds'] !== null
            && is_array($recorded)
            && ($recorded['sermon_id'] ?? null) === $measured['sermon_id']
            && is_string($recorded['sha256'] ?? null) && $recorded['sha256'] === $measured['sha256']
            && is_string($recorded['audio_file_path'] ?? null) && $recorded['audio_file_path'] === $measured['audio_file_path'];
    }

    /**
     * The sermon this run re-cuts: the one it is linked to, the survivor its identity binding names
     * (a paired tape's first cut, before submission links it), the one a person chose to replace, or the single sermon recorded for
     * its date and service. More than one candidate is not guessed between.
     */
    private function incumbent(MediaProcessingLog $run): ?Sermon
    {
        if ($run->sermon instanceof Sermon) {
            return $run->sermon;
        }

        $metadata = $run->processing_metadata?->toArray();
        $boundId = data_get($metadata, 'sermon_binding.main_sermon_id') ?? data_get($metadata, PublicSermonProtection::KEY.'.sermon_id');

        if (is_int($boundId)) {
            return Sermon::query()->find($boundId);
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

    /**
     * A historic sermon bound to quarantine whose promotion is still owed: its bytes are on staging
     * at the same path, where {@see HistoricAssetPromotion::promoteSermon()} looks first and from
     * which promotion will move them, unchanged, to the path the sermon names.
     *
     * @return array{duration_seconds: float, sha256: string}|null
     */
    private function measureAwaitingPromotion(Sermon $sermon, string $path): ?array
    {
        $quarantine = config('media-processing.storage.historic_quarantine_disk');
        $staging = config('media-processing.storage.historic_staging_disk');

        if (! is_string($quarantine) || ! is_string($staging) || $quarantine === '' || $staging === ''
            || $sermon->asset_disk !== $quarantine) {
            return null;
        }

        return $this->measureBytes($staging, $path);
    }

    /**
     * The file's length and hash, measured from a local copy of its bytes.
     *
     * Every disk is read the same way: on an S3-compatible disk `path()` is the object key, and FFprobe read that as a
     * local filename, so a measurable weekly recording was held as unassessable (review finding 13, 2026-11-23).
     *
     * @return array{duration_seconds: float, sha256: string}|null null when the file is not there
     */
    private function measureBytes(string $disk, string $path): ?array
    {
        $stream = Storage::disk($disk)->exists($path) ? Storage::disk($disk)->readStream($path) : null;

        if (! is_resource($stream)) {
            return null;
        }

        $local = tempnam(sys_get_temp_dir(), 'incumbent-');

        if ($local === false) {
            fclose($stream);

            throw new \RuntimeException('No temporary file to measure the incumbent recording in.');
        }

        try {
            $copy = fopen($local, 'wb');

            if ($copy === false) {
                throw new \RuntimeException('The temporary copy of the incumbent recording could not be opened.');
            }

            $context = hash_init('sha256');

            try {
                while (! feof($stream)) {
                    $chunk = fread($stream, 1 << 20);

                    if ($chunk === false) {
                        throw new \RuntimeException("The incumbent recording could not be read: {$path}");
                    }

                    hash_update($context, $chunk);
                    fwrite($copy, $chunk);
                }
            } finally {
                fclose($copy);
            }

            return ['duration_seconds' => $this->durations->durationOf($local), 'sha256' => hash_final($context)];
        } finally {
            fclose($stream);
            @unlink($local);
        }
    }

    /**
     * The operator's acceptance, when it was given for this incumbent's bytes and a re-cut of these spans and this
     * length. An equal-length re-cut can hold different words (review finding 13), so the spans must match too.
     *
     * @param  array{sermon_id: int, audio_file_path: string, duration_seconds: float|null, basis: string, sha256: string|null}  $measured
     * @return array<string, mixed>|null
     */
    private function acceptanceCovering(MediaProcessingLog $run, array $measured, float $newDuration, ?string $spansDigest): ?array
    {
        $acceptance = data_get($run->processing_metadata?->toArray(), self::ACCEPTANCE_KEY);

        if (! is_array($acceptance)
            || $spansDigest === null
            || ($acceptance['new_spans_sha256'] ?? null) !== $spansDigest
            || ($acceptance['incumbent_sermon_id'] ?? null) !== $measured['sermon_id']
            || ($acceptance['incumbent_sha256'] ?? null) !== $measured['sha256']
            || ! is_numeric($acceptance['new_duration_seconds'] ?? null)
            || abs((float) $acceptance['new_duration_seconds'] - $newDuration) > self::ACCEPTED_LENGTH_TOLERANCE_SECONDS) {
            return null;
        }

        return $acceptance;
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
