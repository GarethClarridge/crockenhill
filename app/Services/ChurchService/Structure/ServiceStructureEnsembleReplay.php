<?php

declare(strict_types=1);

namespace App\Services\ChurchService\Structure;

use App\Data\ChurchServiceTranscript;
use App\Data\ServiceStructure;
use App\Models\MediaProcessingLog;
use App\Support\ServiceArtifactDisk;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use JsonException;
use RuntimeException;

/** Re-evaluates immutable draw evidence with current deterministic rules and no detector call. */
class ServiceStructureEnsembleReplay
{
    public function __construct(
        private readonly ServiceStructureDrawExecutor $executor,
        private readonly CutAwareEnsembleComposer $composer,
        private readonly ServiceStructureValidator $validator,
        private readonly ServiceStructureEnsembleRulingApplier $rulings,
    ) {}

    /**
     * @param  array<string, mixed>  $evidence
     * @param  list<array<string, mixed>>  $rulings
     * @param  MediaProcessingLog|null  $log  The run the draws were made for; without it the cut
     *                                        cannot be planned, so no filler question is dropped
     * @param  bool  $gatherEvidence  Bank the evidence the cut probes wait on (detection only; see
     *                                {@see CutAwareEnsembleComposer::compose()})
     * @return array<string, mixed>
     */
    public function replay(array $evidence, array $rulings = [], ?MediaProcessingLog $log = null, bool $gatherEvidence = false): array
    {
        $input = ServiceStructureEnsembleInput::hydrate($this->snapshot($evidence));
        $inputHash = $evidence['input_hash'];
        $diskName = $evidence['artifact_disk'];
        $writtenTo = self::originDisk($evidence);
        $disk = Storage::disk($diskName);
        $slots = $evidence['slots'] ?? null;

        if (! is_array($slots) || count($slots) !== 4) {
            throw new RuntimeException('Ensemble replay requires four immutable slot records.');
        }

        $draws = [];
        $outcomes = [];

        foreach ($slots as $slot) {
            $number = $slot['slot'] ?? null;
            $path = $slot['path'] ?? null;
            $model = $slot['model'] ?? null;
            $slotHash = $slot['sha256'] ?? null;

            if (! is_int($number) || ! in_array($number, [0, 1, 2, 3], true)
                || isset($outcomes[$number]) || ! is_string($path)
                || ! str_starts_with($path, ServiceArtifactDisk::DURABLE_PREFIX)
                || ! is_string($model) || ! is_string($slotHash)) {
                throw new RuntimeException('Ensemble replay slot identity is invalid or duplicated.');
            }

            $raw = $disk->get($path);

            if (! is_string($raw) || hash('sha256', $raw) !== $slotHash) {
                throw new RuntimeException('Ensemble replay slot evidence is missing or changed.');
            }

            $record = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);

            if (! is_array($record) || ($record['input_hash'] ?? null) !== $inputHash
                || ($record['model'] ?? null) !== $model
                || ($record['artifact_disk'] ?? null) !== $writtenTo) {
                throw new RuntimeException('Ensemble replay slot evidence differs from its manifest.');
            }

            $status = $record['status'] ?? null;

            if (in_array($status, ['valid', 'invalid'], true)) {
                if (! is_array($record['raw'] ?? null)) {
                    throw new RuntimeException('Ensemble replay slot has no parsed raw structure.');
                }

                $replayed = $this->executor->refineAndValidate($input, ServiceStructure::fromArray($record['raw']));
                $vote = $replayed['validation'];
                $draws[$number] = new ValidationResult($vote->structure, $vote->hardFailures, $vote->unmatchedOosItemIds, $input['family_slot_id'] ?? null);
                $outcomes[$number] = [
                    'status_before' => $status,
                    'status_after' => $replayed['validation']->passed() ? 'valid' : 'invalid',
                    'failure_codes_after' => $replayed['validation']->failureCodes(),
                ];

                continue;
            }

            if (! in_array($status, ['unavailable', 'interrupted'], true)) {
                throw new RuntimeException('Ensemble replay slot has an unknown outcome.');
            }

            $outcomes[$number] = ['status_before' => $status, 'status_after' => $status];
        }

        ksort($outcomes);
        $composition = $this->composer->compose($draws, ChurchServiceTranscript::fromArray($input['transcript'] ?? null), $log, $gatherEvidence);
        $contextPayload = $input['validation_context'] ?? null;

        if (! is_array($contextPayload)) {
            throw new RuntimeException('Ensemble replay input is missing validation context.');
        }

        $proposal = [
            'attempt_id' => $evidence['attempt_id'] ?? null,
            'input_hash' => $inputHash,
            'source_hash' => $fingerprint = EnsembleRecordingFingerprint::of($input),
            'equivalent_source_hashes' => array_keys($earlier = $this->sameRecordingInputs($fingerprint, $input, $log)),
            'items_by_source_hash' => $earlier,
            'oos_items_by_id' => ServiceStructureEnsembleRulingApplier::itemsOf($input),
            'rule_version' => 'ensemble-v1-er1',
            'slots' => $outcomes,
            'structure' => $composition->structure->toArray(),
            'degraded' => $composition->degraded,
            'disputes' => $composition->disputes,
            'majority_decisions' => $composition->majorityDecisions,
            'provenance' => $composition->provenance,
            'before' => $evidence['composition'] ?? null,
        ];

        $corrected = $this->rulings->apply($proposal, $rulings, ChurchServiceTranscript::fromArray($input['transcript'] ?? null));
        // Answers can keep a sermon on both sides of a hymn (1148: "one sermon in parts"), so the
        // answered whole is joined as each draft is (D21).
        $validated = $composition->refused
            ? null
            : $this->validator->validate(
                app(SplitSermonParts::class)->join(ServiceStructure::fromArray($corrected['structure'])),
                ServiceStructureDrawExecutor::contextFromSnapshot($contextPayload),
            );

        // The validator's structure carries the review flags only the corrected whole can earn
        // (a talk the answers put on both sides of a reading); detection projects that one too.
        return [
            ...$corrected,
            'structure' => $validated?->structure->toArray() ?? $corrected['structure'],
            'refused' => $composition->refused,
            'valid_votes' => $composition->validVotes,
            'validation_passed' => $validated?->passed() ?? false,
            'failure_codes' => $validated?->failureCodes() ?? ['insufficient_ensemble_votes'],
        ];
    }

    /**
     * The disk a bundle's files were written to, which their hashed bytes record: the current
     * disk unless the bundle has since been moved.
     *
     * @param  array<string, mixed>  $evidence
     */
    public static function originDisk(array $evidence): mixed
    {
        return $evidence['origin_disk'] ?? $evidence['artifact_disk'] ?? null;
    }

    /**
     * Fingerprints an answer on this recording may still carry, each with the order-of-service items
     * of the input it names: the whole-input hash every answer carried until 2026-12-06, recognised
     * through the run's own banked inputs. A banked input that cannot be read is logged with its
     * attempt, since an answer given on it now reads as stale.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, array<int, array<string, mixed>>>
     */
    private function sameRecordingInputs(string $fingerprint, array $input, ?MediaProcessingLog $log): array
    {
        $inputs = [EnsembleRecordingFingerprint::legacyOf($input) => ServiceStructureEnsembleRulingApplier::itemsOf($input)];

        foreach ((array) ($log?->processing_metadata?->toArray()['service_structure_ensemble'] ?? []) as $entry) {
            if (! is_array($entry) || ! is_string($entry['source_hash'] ?? null) || $entry['source_hash'] === $fingerprint) {
                continue;
            }

            try {
                $banked = $this->snapshot($entry);
            } catch (RuntimeException|JsonException $exception) {
                Log::warning('An earlier ensemble input could not be read, so answers given on it read as stale', [
                    'media_processing_log_id' => $log?->id,
                    'attempt_id' => $entry['attempt_id'] ?? null,
                    'error' => $exception->getMessage(),
                ]);

                continue;
            }

            if (EnsembleRecordingFingerprint::of($banked) === $fingerprint) {
                $inputs[$entry['source_hash']] = ServiceStructureEnsembleRulingApplier::itemsOf($banked);
                $inputs[EnsembleRecordingFingerprint::legacyOf($banked)] = ServiceStructureEnsembleRulingApplier::itemsOf($banked);
            }
        }

        return $inputs;
    }

    /**
     * @param  array<string, mixed>  $evidence
     * @return array<string, mixed>
     */
    public function snapshot(array $evidence): array
    {
        $diskName = $evidence['artifact_disk'] ?? null;
        $inputPath = $evidence['input_path'] ?? null;
        $inputHash = $evidence['input_hash'] ?? null;

        if (! is_string($diskName) || $diskName !== ServiceArtifactDisk::name()
            || ! is_string($inputPath) || ! str_starts_with($inputPath, ServiceArtifactDisk::DURABLE_PREFIX)
            || ! is_string($inputHash)) {
            throw new RuntimeException('Ensemble replay manifest has an invalid private artifact identity.');
        }

        $disk = Storage::disk($diskName);
        $rawInput = $disk->get($inputPath);

        if (! is_string($rawInput) || hash('sha256', $rawInput) !== $inputHash) {
            throw new RuntimeException('Ensemble replay input is missing or differs from its manifest.');
        }

        $input = json_decode($rawInput, true, flags: JSON_THROW_ON_ERROR);

        if (! is_array($input)) {
            throw new RuntimeException('Ensemble replay input must be an object.');
        }

        return $input;
    }
}
