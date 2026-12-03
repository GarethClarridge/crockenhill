<?php

declare(strict_types=1);

namespace App\Services\ChurchService;

use App\Data\ChurchServiceProjection;
use App\Data\PortableChurchServiceSourceRevision;
use App\Enums\ChurchServiceCanonicalFinalization;
use App\Enums\ChurchServiceProposalStatus;
use App\Enums\ChurchServiceSource;
use App\Models\ChurchService;
use App\Models\ChurchServiceItemAssertion;
use App\Models\ChurchServiceMergeProposal;
use App\Models\ChurchServiceProposalDecisionRule;
use App\Models\ChurchServiceReviewDecision;
use App\Models\ChurchServiceReviewSession;
use App\Models\ChurchServiceSourceRecord;
use App\Models\LivestreamSegment;
use RuntimeException;

class ChurchServiceConvergenceBundleExporter
{
    public function __construct(
        private readonly ChurchServiceConvergenceBundle $bundles,
        private readonly ChurchServiceCanonicalManifest $manifests,
        private readonly ChurchServiceProjector $projector,
        private readonly ChurchServiceEvidenceSet $evidenceSet,
        private readonly ChurchServiceProposalIdentity $proposalIdentity,
    ) {}

    /**
     * @param  list<int>  $serviceIds
     * @param  array<string, mixed>  $fingerprint
     * @param  list<array<string, mixed>>  $mediaServices
     * @return array<string, mixed>
     */
    public function export(
        array $serviceIds,
        string $batchHash,
        string $mediaBundleHash,
        array $fingerprint,
        array $mediaServices = [],
    ): array {
        $services = ChurchService::query()
            ->with([
                'items.song',
                'sourceRecords.assertions.sourceRecord',
                'reviewSessions.decisions.selectedAssertion.sourceRecord',
                'reviewSessions.decisions.song',
                'reviewSessions.reviewedBy',
                'mergeProposals.triggerSourceRecord',
                'mergeProposals.decisionRule',
            ])
            ->whereIn('id', $serviceIds)
            ->get()
            ->keyBy('id');

        if ($serviceIds === [] || $services->count() !== count(array_unique($serviceIds))) {
            throw new RuntimeException('Every selected convergence service must exist exactly once.');
        }

        $payloads = [];

        foreach (array_values(array_unique($serviceIds)) as $serviceId) {
            $service = $services->get($serviceId);

            if (! $service instanceof ChurchService) {
                throw new RuntimeException("Convergence service {$serviceId} could not be loaded.");
            }

            $media = collect($mediaServices)->first(fn (array $candidate): bool => $candidate['date'] === $service->date->toDateString()
                && $candidate['service'] === $service->service->value);
            $payloads[] = $this->service($service, $media);
        }

        return $this->bundles->make($batchHash, $mediaBundleHash, $fingerprint, $payloads);
    }

    /**
     * @param  array<string, mixed>|null  $media
     * @return array<string, mixed>
     */
    private function service(ChurchService $service, ?array $media): array
    {
        $sourceRecords = $service->sourceRecords;
        $projection = $this->projector->project($sourceRecords);

        $common = [
            'date' => $service->date->toDateString(),
            'service' => $service->service->value,
            'evidence_set_hash' => $this->evidenceSet->hash($sourceRecords),
            'resulting_canonical_hash' => $service->canonical_hash,
            'projection_policy' => $projection->policyFingerprint,
            'canonical_manifest' => $this->manifests->build($service),
        ];

        if ($service->canonical_finalization === ChurchServiceCanonicalFinalization::Automatic) {
            return [
                ...$common,
                'finalization' => ChurchServiceCanonicalFinalization::Automatic->value,
                'pre_review_hash' => $this->automaticPreReviewHash($service, $projection),
                'manual_revision' => null,
                'review' => null,
            ];
        }

        if ($service->canonical_finalization === null) {
            throw new RuntimeException(
                "Service {$service->date->toDateString()} {$service->service->value} has no recorded finalisation. "
                .'Re-project it so its canonical state declares whether a machine or a person settled it.'
            );
        }

        $review = $service->reviewSessions
            ->whereNotNull('completed_at')
            ->sortByDesc('completed_at')
            ->first();
        $manual = $this->projector->activeManualSourceRecord($sourceRecords);

        if (
            ! $review instanceof ChurchServiceReviewSession
            || ! $manual instanceof ChurchServiceSourceRecord
            || $review->manual_source_record_id !== $manual->id
            || $service->reviewed_canonical_revision === null
            || $service->needs_review
            || $this->hasUnresolvedProposals($service)
            || blank($service->canonical_hash)
        ) {
            throw new RuntimeException("Service {$service->date->toDateString()} {$service->service->value} has no complete final review.");
        }

        $manualPayload = $this->manualRevision($manual);
        $portableResultHash = $this->portableManualProjectionHash($manual, $manualPayload);
        if ($portableResultHash !== $projection->hash) {
            if ($projection->hash !== $service->canonical_hash) {
                throw new RuntimeException('Stored Manual review has drifted from its source projection.');
            }
            $common['source_resulting_canonical_hash'] = $service->canonical_hash;
            $common['resulting_canonical_hash'] = $portableResultHash;
        }

        $reviewPayload = $this->review($service, $review);
        if ($media !== null) {
            $reviewPayload = $this->portableReview($service, $reviewPayload, $media);
        }

        return [
            ...$common,
            'finalization' => ChurchServiceCanonicalFinalization::Manual->value,
            'pre_review_hash' => $review->base_canonical_hash,
            'manual_revision' => $manualPayload,
            'review' => $reviewPayload,
        ];
    }

    public function automaticPreReviewHash(ChurchService $service, ?ChurchServiceProjection $projection = null): string
    {
        $sourceRecords = $service->sourceRecords;
        $projection ??= $this->projector->project($sourceRecords);
        if (
            $service->canonical_finalization !== ChurchServiceCanonicalFinalization::Automatic
            || $this->projector->activeManualSourceRecord($sourceRecords) instanceof ChurchServiceSourceRecord
            || $service->needs_review
            || $this->hasUnresolvedProposals($service)
            || $service->canonical_hash !== $projection->hash
            || $service->projection_policy_version !== $projection->policyFingerprint['version']
            || ! $this->projector->hasCompleteAudit($sourceRecords, $projection)
        ) {
            throw new RuntimeException("Service {$service->date->toDateString()} {$service->service->value} is not conflict-free and machine-final.");
        }

        return $projection->hash;
    }

    /**
     * Reproduce the original reviewed proposal from its exact evidence before
     * deriving the identity the same evidence will have on the destination.
     *
     * @param  array<string, mixed>  $review
     * @param  array<string, mixed>  $media
     * @return array<string, mixed>
     */
    private function portableReview(ChurchService $service, array $review, array $media): array
    {
        $revision = $media['livestream_source_revision'];
        if (PortableChurchServiceSourceRevision::verify(ChurchServiceSource::Livestream, $revision) === null) {
            return $review;
        }

        $identities = [];
        foreach ($service->mergeProposals as $proposal) {
            $trigger = $proposal->triggerSourceRecord;
            if ($proposal->status === ChurchServiceProposalStatus::Stale || $trigger?->source !== ChurchServiceSource::Livestream
                || $trigger->source_key !== $revision['source_key'] || $trigger->revision_hash !== $revision['revision_hash']) {
                continue;
            }

            $hashes = $proposal->included_source_hashes;
            $records = $service->sourceRecords->whereIn('revision_hash', $hashes)->values();
            if ($records->pluck('revision_hash')->sort()->values()->all() !== collect($hashes)->sort()->values()->all()
                || $this->projector->project($records)->hash !== $proposal->proposed_hash) {
                throw new RuntimeException('The original reviewed proposal cannot be reproduced from its included evidence.');
            }

            $portableRecord = clone $records->firstOrFail(fn (ChurchServiceSourceRecord $record): bool => $record->id === $trigger->id);
            $revisionAssertions = $revision['assertions'] ?? null;
            if (! is_array($revisionAssertions)) {
                throw new RuntimeException('The portable livestream revision in Bundle A carries no assertions.');
            }
            $assertions = collect($revisionAssertions)->keyBy('assertion_key');
            $portableRecord->setRelation('assertions', $portableRecord->assertions->map(function (ChurchServiceItemAssertion $assertion) use ($assertions, $media, $portableRecord): ChurchServiceItemAssertion {
                $payload = $assertions->get($assertion->assertion_key);
                if (! is_array($payload)) {
                    throw new RuntimeException('A reviewed proposal assertion is missing from Bundle A.');
                }

                return (clone $assertion)->forceFill([
                    'metadata' => PortableChurchServiceSourceRevision::restoreProcessingIdentity($payload['metadata'] ?? null, $media['media_graph']['processing_key']),
                ])->setRelation('sourceRecord', $portableRecord);
            }));
            $portable = $this->projector->project($records->map(
                fn (ChurchServiceSourceRecord $record): ChurchServiceSourceRecord => $record->id === $portableRecord->id ? $portableRecord : $record,
            ));
            if ($portable->hash !== $proposal->proposed_hash) {
                $identity = $this->proposalIdentity->for($proposal);
                $identities[$identity] = substr($identity, 0, -64).$portable->hash;
            }
        }

        foreach ($review['proposal_dispositions'] as &$disposition) {
            $identity = $disposition['proposal_identity'];
            if (isset($identities[$identity])) {
                $disposition['source_proposal_identity'] = $identity;
                $disposition['proposal_identity'] = $identities[$identity];
            }
        }
        unset($disposition);

        foreach ($review['decision_rules'] as &$rule) {
            $rule['proposal_identities'] = array_map(fn (string $identity): string => $identities[$identity] ?? $identity, $rule['proposal_identities']);
        }

        return $review;
    }

    /** @param  array<string, mixed>  $payload */
    private function portableManualProjectionHash(ChurchServiceSourceRecord $record, array $payload): string
    {
        $assertionsByKey = array_column($payload['assertions'], null, 'assertion_key');
        $projectedRecord = clone $record;
        $projectedRecord->setRelation('assertions', $record->assertions->map(
            static function (ChurchServiceItemAssertion $assertion) use ($assertionsByKey, $projectedRecord): ChurchServiceItemAssertion {
                $copy = clone $assertion;
                $copy->metadata = PortableChurchServiceSourceRevision::restoreProcessingIdentity(
                    $assertionsByKey[$assertion->assertion_key]['metadata'],
                );
                $copy->setRelation('sourceRecord', $projectedRecord);

                return $copy;
            },
        ));

        return $this->projector->project(collect([$projectedRecord]))->hash;
    }

    private function hasUnresolvedProposals(ChurchService $service): bool
    {
        return $service->mergeProposals->contains(
            fn (ChurchServiceMergeProposal $proposal): bool => $proposal->status === ChurchServiceProposalStatus::Pending,
        );
    }

    /** @return array<string, mixed> */
    private function manualRevision(ChurchServiceSourceRecord $record): array
    {
        $assertions = $record->assertions->sortBy('assertion_key')->map(
            fn (ChurchServiceItemAssertion $assertion): array => [
                'assertion_key' => $assertion->assertion_key,
                'source_position' => $assertion->source_position,
                'evidence_kind' => $assertion->evidence_kind->value,
                'type' => $assertion->type,
                'section_type' => $assertion->section_type?->value,
                'title' => $assertion->title,
                'source_title' => $assertion->source_title,
                'normalized_title' => $assertion->normalized_title,
                'song_canonical_key' => $assertion->song_canonical_key,
                'scripture_reference' => $assertion->scripture_reference,
                'normalized_scripture_key' => $assertion->normalized_scripture_key,
                'start_seconds' => $assertion->start_seconds,
                'end_seconds' => $assertion->end_seconds,
                'confidence' => $assertion->confidence === null ? null : (float) $assertion->confidence,
                'metadata' => $this->portableAssertionMetadata($assertion->metadata),
            ],
        )->values()->all();

        return PortableChurchServiceSourceRevision::seal(ChurchServiceSource::Manual, [
            'source_key' => $record->source_key,
            'revision_hash' => $record->revision_hash,
            'input_hash' => $record->input_hash,
            'batch_hash' => $record->batch_hash,
            'processing_fingerprint' => $record->processing_fingerprint,
            'service_content' => $record->service_content,
            'payload_complete' => $record->payload_complete,
            'captured_at' => $record->captured_at?->toISOString(),
            'assertions' => $assertions,
        ]);
    }

    /**
     * @param  array<string, mixed>|null  $metadata
     * @return array<string, mixed>|null
     */
    private function portableAssertionMetadata(?array $metadata): ?array
    {
        if ($metadata === null) {
            return null;
        }

        $processingKey = $metadata['livestream_processing_id'] ?? null;
        unset($metadata['livestream_service_section_id'], $metadata['oos_item_id'], $metadata['livestream_processing_id']);
        if (is_string($processingKey)) {
            $metadata['livestream_processing_key'] = $processingKey;
        }

        /**
         * A finalised service's manual revision keeps the projection's segments by local row id (register
         * G19). They travel as the run's segment keys, as Bundle A writes them (stage C part 4, 12-02).
         */
        if (is_array($metadata['livestream_projection']['source_segment_ids'] ?? null)) {
            $ids = array_values($metadata['livestream_projection']['source_segment_ids']);
            $segments = LivestreamSegment::query()->with('processingLog:id,processing_id')->whereKey($ids)->get()->keyBy('id');
            $metadata['livestream_projection']['source_segment_keys'] = array_map(static function (mixed $id) use ($segments): string {
                $segment = is_numeric($id) ? $segments->get((int) $id) : null;

                if (! $segment instanceof LivestreamSegment || $segment->processingLog === null) {
                    throw new RuntimeException('A manual revision assertion names a segment that no longer exists.');
                }

                return "{$segment->processingLog->processing_id}:segment:{$segment->segment_index}";
            }, $ids);
            unset($metadata['livestream_projection']['source_segment_ids']);
        }

        return $metadata;
    }

    /** @return array<string, mixed> */
    private function review(ChurchService $service, ChurchServiceReviewSession $review): array
    {
        $reviewerEmail = $review->reviewedBy?->email;

        if (! is_string($reviewerEmail)) {
            throw new RuntimeException('Completed convergence review has no reviewer email identity.');
        }

        return [
            'review_uuid' => $review->review_uuid,
            'reviewer_email_hash' => hash('sha256', mb_strtolower(trim($reviewerEmail))),
            'service_field_decisions' => $review->service_field_decisions,
            'proposal_dispositions' => $this->proposalDispositions($service, $review),
            'decision_rules' => $this->decisionRules($service),
            'decisions' => $review->decisions->sortBy('final_position')->map(fn (ChurchServiceReviewDecision $decision): array => [
                'selected_assertion_identity' => $decision->selectedAssertion === null
                    ? null
                    : $decision->selectedAssertion->sourceRecord->revision_hash.':'.$decision->selectedAssertion->assertion_key,
                'included' => $decision->included,
                'final_position' => $decision->final_position,
                'custom_value' => $decision->custom_value,
                'song_canonical_key' => $decision->song_canonical_key ?? $decision->song?->canonical_key,
                'scripture_reference' => $decision->scripture_reference,
                'occurrence_decision' => $decision->occurrence_decision,
                'rationale' => $decision->rationale,
            ])->values()->all(),
        ];
    }

    /** @return list<array{proposal_identity: string, disposition: string, rationale: string|null}> */
    private function proposalDispositions(
        ChurchService $service,
        ChurchServiceReviewSession $review,
    ): array {
        $recorded = [];
        $proposalDispositions = $review->getAttribute('proposal_dispositions');

        if (is_array($proposalDispositions)) {
            foreach ($proposalDispositions as $disposition) {
                if (is_array($disposition) && isset($disposition['proposal_id'])) {
                    $recorded[(string) $disposition['proposal_id']] = $disposition;
                }
            }
        }
        $activeProposals = $service->mergeProposals
            ->filter(fn (ChurchServiceMergeProposal $proposal): bool => $proposal->status !== ChurchServiceProposalStatus::Stale)
            ->values();
        $includedProposalIds = [];
        $included = $review->getAttribute('included_proposal_ids');

        if (is_array($included)) {
            foreach ($included as $proposalId) {
                $includedProposalIds[] = (int) $proposalId;
            }
        }

        sort($includedProposalIds);
        $activeProposalIds = [];

        foreach ($activeProposals as $proposal) {
            $activeProposalIds[] = (int) $proposal->id;
        }

        sort($activeProposalIds);

        if ($includedProposalIds !== $activeProposalIds) {
            throw new RuntimeException('Completed convergence review does not enumerate every active proposal exactly once.');
        }

        $result = [];

        foreach ($activeProposals as $proposal) {
            $disposition = $recorded[(string) $proposal->id] ?? null;
            $value = is_array($disposition) ? ($disposition['disposition'] ?? null) : null;

            if (! is_string($value) || ! in_array($value, ['accepted', 'rejected', 'replaced'], true)) {
                throw new RuntimeException('Completed convergence review has an unresolved proposal disposition.');
            }

            $result[] = [
                'proposal_identity' => $this->proposalIdentity->for($proposal),
                'disposition' => $value,
                'rationale' => is_string($disposition['rationale'] ?? null)
                    ? $disposition['rationale']
                    : null,
            ];
        }

        return $result;
    }

    /**
     * Every authoring act behind this service's dispositions, ordered by class key so
     * the bundle is stable. A service whose proposals fall into several classes has
     * several rules, and dropping any of them would lose the record of who authorised
     * what and why.
     *
     * @return list<array<string, mixed>>
     */
    private function decisionRules(ChurchService $service): array
    {
        $rules = [];

        foreach ($service->mergeProposals as $proposal) {
            $rule = $proposal->decisionRule;

            if ($rule instanceof ChurchServiceProposalDecisionRule) {
                $rules[(int) $rule->id] = [
                    'class_key' => $rule->class_key,
                    'match_tier' => $rule->match_tier,
                    'disposition' => $rule->disposition,
                    'proposal_identities' => $rule->proposal_identities,
                    'rationale' => $rule->rationale,
                ];
            }
        }

        usort($rules, static fn (array $left, array $right): int => strcmp(
            $left['class_key'].$left['disposition'],
            $right['class_key'].$right['disposition'],
        ));

        return $rules;
    }
}
