<?php

declare(strict_types=1);

namespace App\Actions;

use App\Data\ChurchServiceProjection;
use App\Data\ChurchServiceSourceIngestionResult;
use App\Data\ChurchServiceSourceRevision;
use App\Data\PortableChurchServiceSourceRevision;
use App\Enums\ChurchServiceCanonicalFinalization;
use App\Enums\ChurchServiceItemSource;
use App\Enums\ChurchServiceProposalStatus;
use App\Enums\ChurchServiceSource;
use App\Models\ChurchService;
use App\Models\ChurchServiceItem;
use App\Models\ChurchServiceMergeProposal;
use App\Models\ChurchServiceSourceRecord;
use App\Services\ChurchService\ChurchServiceProjectionPersister;
use App\Services\ChurchService\ChurchServiceProjector;
use App\Services\ChurchService\ChurchServiceSourceRevisionLineageInspector;
use App\Services\ChurchService\ProjectionRowChanges;
use App\Support\CanonicalJson;
use App\Support\ChurchServiceSourceKey;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class IngestChurchServiceSourceRevision
{
    public function __construct(
        private readonly ChurchServiceProjector $projector,
        private readonly ChurchServiceProjectionPersister $persister,
        private readonly ChurchServiceSourceRevisionLineageInspector $lineageInspector,
        private readonly ProjectionRowChanges $rowChanges,
    ) {}

    public function execute(
        ChurchService $churchService,
        ChurchServiceSourceRevision $revision,
        bool $project = true,
        bool $dispatchEvents = true,
        ?PortableChurchServiceSourceRevision $portableRevision = null,
    ): ChurchServiceSourceIngestionResult {
        $revisionHash = $portableRevision?->hashFor($revision) ?? CanonicalJson::hash([
            'assertions' => $this->portableAssertions($revision->assertions),
            'service_content' => $revision->serviceContent,
            // Content equality does not make a source authority replay-safe. A
            // changed archive, batch or parser can yield identical assertions;
            // retain that immutable provenance as a new linked revision without
            // requiring the canonical projection itself to change.
            'input_hash' => $revision->inputHash,
            'batch_hash' => $revision->batchHash,
            'processing_fingerprint' => $revision->processingFingerprint,
            'payload_complete' => $revision->payloadComplete,
        ]);

        try {
            return DB::transaction(function () use ($churchService, $revision, $revisionHash, $project, $dispatchEvents): ChurchServiceSourceIngestionResult {
                $lockedService = ChurchService::query()
                    ->whereKey($churchService->getKey())
                    ->lockForUpdate()
                    ->firstOrFail();

                // A key belongs to one service at a time. A lineage withdrawn from another
                // service ({@see TransferChurchServiceSource}) no longer claims it.
                $claimedElsewhere = ChurchServiceSourceRecord::query()
                    ->where('source', $revision->source->value)
                    ->where('source_key_hash', ChurchServiceSourceKey::identity($revision->sourceKey))
                    ->where('church_service_id', '!=', $lockedService->getKey())
                    ->get()
                    ->groupBy('church_service_id')
                    ->contains(fn (Collection $lineage): bool => $this->lineageInspector->activeLeaf($lineage, $lineage)?->isWithdrawal() !== true);

                if ($claimedElsewhere) {
                    throw new RuntimeException('A source revision key is already attached to a different church service.');
                }

                $serviceRevisions = $lockedService->sourceRecords()->lockForUpdate()->get();
                $this->lineageInspector->assertNoCrossLineageSupersession($serviceRevisions);

                $revisions = $serviceRevisions
                    ->filter(fn (ChurchServiceSourceRecord $record): bool => $record->source === $revision->source
                        && $record->source_key === $revision->sourceKey)
                    ->values();
                // A manifest-authorised Email correction explicitly supersedes a record under a
                // different source key. The service-wide assertion above validates that edge;
                // within this key it is already-pruned ancestry, so a replay must resolve to its
                // current leaf rather than mistake the predecessor for foreign corruption.
                $superseded = $this->lineageInspector->activeLeaf($revisions, $revisions);

                if ($superseded?->revision_hash === $revisionHash) {
                    return new ChurchServiceSourceIngestionResult($superseded, false);
                }

                // A key whose leaf a manifest correction has replaced under another key is retired:
                // replaying the archive must not revive it beside its successor.
                if ($superseded !== null && $serviceRevisions->contains('supersedes_id', $superseded->id)) {
                    return new ChurchServiceSourceIngestionResult($superseded, false);
                }

                $this->assertPayloadIsNotSuperseded($revisions, $revisionHash);

                $manifestPredecessor = $this->resolveManifestPredecessor(
                    $lockedService,
                    $serviceRevisions,
                    $revision,
                );

                $sourceRecord = $lockedService->sourceRecords()->create([
                    'source' => $revision->source,
                    'source_key' => ChurchServiceSourceKey::canonical($revision->sourceKey),
                    'source_key_hash' => ChurchServiceSourceKey::identity($revision->sourceKey),
                    'revision_hash' => $revisionHash,
                    'input_hash' => $revision->inputHash,
                    'supersedes_id' => $manifestPredecessor === null ? $superseded?->id : $manifestPredecessor->id,
                    'batch_hash' => $revision->batchHash,
                    'processing_fingerprint' => $revision->processingFingerprint,
                    'service_content' => $revision->serviceContent,
                    'payload_complete' => $revision->payloadComplete,
                    'captured_at' => $revision->capturedAt ?? now(),
                    'created_by_user_id' => $revision->createdByUserId,
                ]);

                $sourceRecord->assertions()->createMany($revision->assertions);

                if (! $project) {
                    return new ChurchServiceSourceIngestionResult(
                        $sourceRecord->load('assertions'),
                        true,
                    );
                }

                $records = $lockedService->sourceRecords()
                    ->with(['assertions', 'assertions.sourceRecord'])
                    ->get();
                $projection = $this->projector->project($records);
                $hasUnnormalizedLegacyItems = $this->hasUnexplainedLegacyItems($lockedService, $projection);
                $stagingReasons = $this->stagingReasons(
                    $lockedService,
                    $revision,
                    $records,
                    $projection,
                    $hasUnnormalizedLegacyItems,
                );

                if ($stagingReasons !== []) {
                    $this->stageProposal($lockedService, $sourceRecord, $records, $stagingReasons);
                } else {
                    /*
                     * A machine revision that projects directly has superseded whatever was
                     * staged, so those proposals are stale. A Manual revision has not:
                     * {@see \App\Actions\ServiceReview\ReviewChurchServiceEvidence} rules on
                     * exactly the proposals the reviewer chose and leaves the rest pending on
                     * purpose, so retiring them here would silently close a partial review.
                     */
                    if ($revision->source !== ChurchServiceSource::Manual) {
                        $lockedService->mergeProposals()
                            ->where('status', ChurchServiceProposalStatus::Pending)
                            ->update(['status' => ChurchServiceProposalStatus::Stale->value]);
                    }

                    $this->persister->apply(
                        $lockedService,
                        $projection,
                        $revision->source->value,
                        $dispatchEvents,
                    );
                }

                return new ChurchServiceSourceIngestionResult(
                    $sourceRecord->load('assertions'),
                    true,
                    $stagingReasons !== [],
                );
            });
        } catch (UniqueConstraintViolationException $exception) {
            // A concurrent writer committed this exact payload between our read and
            // insert. Re-resolve the lineage so the outcome matches the in-transaction
            // path: the current leaf is an idempotent no-op, anything else is a revert.
            $revisions = ChurchServiceSourceRecord::query()
                ->where('source', $revision->source->value)
                ->where('source_key_hash', ChurchServiceSourceKey::identity($revision->sourceKey))
                ->get();
            $existing = $revisions->firstWhere('revision_hash', $revisionHash);

            if (! $existing instanceof ChurchServiceSourceRecord) {
                throw $exception;
            }

            if ($existing->church_service_id !== $churchService->id) {
                throw new RuntimeException('A source revision key is already attached to a different church service.', previous: $exception);
            }

            $leaf = $this->lineageInspector->activeLeaf($revisions, $revisions);

            if (! $existing->is($leaf)) {
                $this->assertPayloadIsNotSuperseded($revisions, $revisionHash);
            }

            return new ChurchServiceSourceIngestionResult($existing, false);
        }
    }

    /**
     * A curated Email correction names its predecessor by the portable source
     * key for one service plan. It never relies on a local database id or on
     * arrival order. Resolve it while the service is locked so a correction
     * cannot retire absent, ambiguous, or already-replaced evidence.
     *
     * @param  Collection<int, ChurchServiceSourceRecord>  $serviceRevisions
     */
    private function resolveManifestPredecessor(
        ChurchService $churchService,
        Collection $serviceRevisions,
        ChurchServiceSourceRevision $revision,
    ): ?ChurchServiceSourceRecord {
        if ($revision->supersedesSourceKey === null) {
            return null;
        }

        $elsewhere = ChurchServiceSourceRecord::query()
            ->where('source', $revision->source->value)
            ->where('source_key_hash', ChurchServiceSourceKey::identity($revision->supersedesSourceKey))
            ->where('church_service_id', '!=', $churchService->getKey())
            ->exists();

        if ($elsewhere) {
            throw new RuntimeException('The declared Email predecessor belongs to a different church service.');
        }

        $predecessors = $serviceRevisions
            ->filter(fn (ChurchServiceSourceRecord $record): bool => $record->source === $revision->source
                && $record->source_key === $revision->supersedesSourceKey)
            ->values();

        if ($predecessors->isEmpty()) {
            throw new RuntimeException('The declared Email predecessor is absent from this church service.');
        }

        if ($predecessors->count() !== 1) {
            throw new RuntimeException('The declared Email predecessor is ambiguous because its source identity has multiple revisions.');
        }

        $predecessor = $predecessors->firstOrFail();
        $successor = $serviceRevisions->first(
            fn (ChurchServiceSourceRecord $record): bool => $record->supersedes_id === $predecessor->id,
        );

        // The archive declares the replaced plan on every import. Once this key has replaced it, a
        // replay continues the key's own lineage instead.
        if ($successor instanceof ChurchServiceSourceRecord
            && $successor->source === $revision->source
            && $successor->source_key === $revision->sourceKey) {
            return null;
        }

        if ($successor instanceof ChurchServiceSourceRecord) {
            throw new RuntimeException('The declared Email predecessor has already been superseded incompatibly.');
        }

        return $predecessor;
    }

    /**
     * Revision identity within a lineage is the payload hash, so a lineage cannot
     * express a revert to a payload it has already superseded. Refusing loudly
     * keeps the operator's options open; silently returning the superseded record
     * would drop the incoming evidence and leave canonical state on the
     * correction the source has just withdrawn.
     *
     * @param  Collection<int, ChurchServiceSourceRecord>  $revisions
     */
    private function assertPayloadIsNotSuperseded(Collection $revisions, string $revisionHash): void
    {
        $superseded = $revisions->firstWhere('revision_hash', $revisionHash);

        if (! $superseded instanceof ChurchServiceSourceRecord) {
            return;
        }

        throw new RuntimeException(
            "This payload is identical to source revision {$superseded->id}, which has already been superseded in "
            .'this lineage. Record the intended content through a manual revision instead of replaying a withdrawn one.',
        );
    }

    /**
     * Database IDs are persisted for live relationships but cannot participate
     * in immutable source identity because bundles cross databases.
     *
     * @param  list<array<string, mixed>>  $assertions
     * @return list<array<string, mixed>>
     */
    private function portableAssertions(array $assertions): array
    {
        return array_map(function (array $assertion): array {
            unset($assertion['song_id']);

            if (is_array($assertion['metadata'] ?? null)) {
                unset(
                    $assertion['metadata']['livestream_service_section_id'],
                    $assertion['metadata']['oos_item_id'],
                );
            }

            return $assertion;
        }, $assertions);
    }

    /**
     * Every reason a machine revision must not write canonical rows on its own. An
     * empty list is the only licence to project directly; anything else has to reach a
     * reviewer, so no ingress may end without either applying or staging.
     *
     * @param  Collection<int, ChurchServiceSourceRecord>  $records
     * @return list<array<string, mixed>>
     */
    private function stagingReasons(
        ChurchService $churchService,
        ChurchServiceSourceRevision $revision,
        Collection $records,
        ChurchServiceProjection $projection,
        bool $hasUnnormalizedLegacyItems,
    ): array {
        if ($revision->source === ChurchServiceSource::Manual) {
            return [];
        }

        $reasons = $this->standingReasons($churchService, $records, $projection, $hasUnnormalizedLegacyItems);

        // New evidence can explain every legacy row while still changing the order awaiting review.
        // Explicit settlement checks the same changes separately and can accept them.
        if ($reasons === [] && $churchService->mergeProposals()->where('status', ChurchServiceProposalStatus::Pending)->exists()) {
            $items = $churchService->items()->get();
            if ($items->contains(fn (ChurchServiceItem $item): bool => ! $item->hasNormalizedEvidence())
                && ProjectionRowChanges::changesAnything($this->rowChanges->describe($churchService, $items, $projection))) {
                $reasons[] = [
                    'kind' => 'pending_order_changes',
                    'reason' => 'New evidence changes the order already awaiting review. Check the proposed changes before replacing it.',
                ];
            }
        }

        return $reasons;
    }

    /**
     * Why machine evidence on this service would stage rather than apply, judged on the evidence
     * now on record. Empty means a new machine revision would apply directly.
     *
     * @param  Collection<int, ChurchServiceSourceRecord>  $records
     * @return list<array<string, mixed>>
     */
    public function standingReasons(
        ChurchService $churchService,
        Collection $records,
        ChurchServiceProjection $projection,
        ?bool $hasUnnormalizedLegacyItems = null,
    ): array {
        $hasUnnormalizedLegacyItems ??= $this->hasUnexplainedLegacyItems($churchService, $projection);
        $reasons = [];

        if ($churchService->reviewed_canonical_revision !== null) {
            $reasons[] = [
                'kind' => 'reviewed_service',
                'reason' => 'A person has reviewed this service, so later machine evidence stages for review instead of writing canonical items.',
            ];
        }

        if ($churchService->pending_structure_merge_source !== null) {
            $reasons[] = [
                'kind' => 'pending_structure_merge',
                'reason' => 'An earlier structure merge is still awaiting resolution.',
            ];
        }

        if ($hasUnnormalizedLegacyItems) {
            $reasons[] = [
                'kind' => 'unnormalized_legacy_items',
                'reason' => 'This service still holds legacy items from a source with no normalized evidence, so projecting would delete items no source can account for.',
            ];
        }

        /*
         * The field-decision half only. Conflicts are appended below in their own
         * right, so asking the combined question here reported every conflicted
         * projection twice — once truthfully and once as an audit failure that
         * named nothing an operator could act on.
         */
        if (! $this->projector->hasCompleteFieldDecisionAudit($records, $projection)) {
            $reasons[] = [
                'kind' => 'incomplete_projection_audit',
                'reason' => 'The active evidence set does not have a complete portable projection audit, so canonical finalisation must wait for review.',
            ];
        }

        return [...$reasons, ...$projection->conflicts];
    }

    /**
     * Whether the service holds items no source can account for.
     *
     * Every item the projector writes records the evidence it came from, and since the old item
     * sync was removed (2026-12-10) nothing else writes items, so an item without evidence
     * predates the evidence store: an early import, a hand entry, or a row the sync rewrote.
     *
     * Such an item is still explained once its own source's evidence is on record and the
     * projection would rebuild that very row from it: an OpenLP or email row claimed by a
     * projected item carrying that source's evidence keeps its plan reference and catalogue
     * identity through the rebuild, and a livestream row is rebuilt from its own observation
     * (the same section). Claimed only by another source's evidence, the row would take that
     * source's values, so it still stages; a manual row is never machine-explained. Which run a
     * service follows is retirement's decision, which withdraws a run's evidence, so a retired
     * run's row is rebuilt from nothing and still stages (service review backlog plan, slice 3).
     *
     * Any other unevidenced item stages, which is the case this guard exists for.
     */
    public function hasUnexplainedLegacyItems(
        ChurchService $churchService,
        ?ChurchServiceProjection $projection = null,
    ): bool {
        return $this->unexplainedLegacyItems($churchService, $projection)->isNotEmpty();
    }

    /**
     * The unevidenced items {@see self::hasUnexplainedLegacyItems()} cannot explain. Without a
     * projection one is made from the service's active source records.
     *
     * @return Collection<int, ChurchServiceItem>
     */
    public function unexplainedLegacyItems(
        ChurchService $churchService,
        ?ChurchServiceProjection $projection = null,
    ): Collection {
        $items = $churchService->items()->get();
        $unevidenced = $items
            ->reject(fn (ChurchServiceItem $item): bool => $item->hasNormalizedEvidence())
            ->values();

        if ($unevidenced->isEmpty()) {
            return $unevidenced;
        }

        $projection ??= $this->projector->project(
            $churchService->sourceRecords()->with(['assertions', 'assertions.sourceRecord'])->get(),
        );
        $explainedIds = [];
        $claims = $this->persister->claims($items, $projection->items);

        foreach ($claims as $index => $claimed) {
            $projected = $projection->items[$index];
            $sources = $projected['metadata']['source_assertion_sources'] ?? [];

            if (in_array($claimed->source, [ChurchServiceItemSource::OpenLp, ChurchServiceItemSource::Email], true)
                && in_array($claimed->source->value, $sources, true)) {
                $explainedIds[] = $claimed->id;
            }

            if ($claimed->source === ChurchServiceItemSource::Livestream
                && $claimed->livestream_service_section_id !== null
                && $claimed->livestream_service_section_id === ($projected['livestream_service_section_id'] ?? null)) {
                $explainedIds[] = $claimed->id;
            }
        }

        return $unevidenced
            ->reject(fn (ChurchServiceItem $item): bool => in_array($item->id, $explainedIds, true)
                || $this->isCollapsedPlannedCopy($item, $claims, $projection->items))
            ->values();
    }

    /**
     * Whether a planned row is the second copy of an item the projection builds from its own source
     * and another row takes. The July import wrote the plan's "He Is Exalted #485" and the run wrote
     * the heard "He is exalted"; the projection joins plan and observation into one item, and the
     * heard row keeps it by its section (service 415 and five others, journey 2, 2026-12-10). The
     * planned row is rebuilt from its own evidence into that row, so removing it loses nothing.
     *
     * @param  array<int, ChurchServiceItem>  $claims
     * @param  array<int, array<string, mixed>>  $projectedItems
     */
    private function isCollapsedPlannedCopy(ChurchServiceItem $row, array $claims, array $projectedItems): bool
    {
        if (! in_array($row->source, [ChurchServiceItemSource::OpenLp, ChurchServiceItemSource::Email], true)) {
            return false;
        }

        foreach ($claims as $index => $claimed) {
            $item = $projectedItems[$index];

            if ($claimed->is($row) || ! in_array($row->source->value, $item['metadata']['source_assertion_sources'] ?? [], true)) {
                continue;
            }

            if ($row->song_id !== null && $row->song_id === ($item['song_id'] ?? null)) {
                return true;
            }

            if ($row->type === $item['type']
                && array_intersect(array_filter([$row->title, $row->source_title]), array_filter([$item['title'], $item['source_title'] ?? null])) !== []) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  Collection<int, ChurchServiceSourceRecord>  $records
     * @param  list<array<string, mixed>>  $stagingReasons
     */
    private function stageProposal(
        ChurchService $churchService,
        ChurchServiceSourceRecord $triggerSourceRecord,
        Collection $records,
        array $stagingReasons,
    ): void {
        $machineRecords = $records
            ->reject(fn (ChurchServiceSourceRecord $record): bool => $record->source === ChurchServiceSource::Manual)
            ->values();
        $projection = $this->projector->project($machineRecords);

        // Automatic finality must be retracted when machine evidence starts
        // staging. Manual finality is a human authority boundary: identical
        // evidence preserves it, while changed evidence stages a proposal
        // without silently erasing or superseding the reviewed decision.
        if ($churchService->canonical_finalization === ChurchServiceCanonicalFinalization::Automatic) {
            $churchService->forceFill(['canonical_finalization' => null])->saveQuietly();
        }

        if ($churchService->canonical_hash === $projection->hash && $projection->conflicts === []) {
            return;
        }

        if ($this->repeatsWhatWasReviewed($stagingReasons, $triggerSourceRecord, $machineRecords, $projection)) {
            return;
        }

        $churchService->forceFill([
            'needs_review' => true,
            'review_reason' => 'projection_requires_review',
        ])->saveQuietly();

        ChurchServiceMergeProposal::query()
            ->whereBelongsTo($churchService)
            ->where('status', ChurchServiceProposalStatus::Pending)
            ->update(['status' => ChurchServiceProposalStatus::Stale->value]);

        $churchService->mergeProposals()->create([
            'trigger_source_record_id' => $this->proposalTrigger($triggerSourceRecord, $machineRecords)->id,
            'base_canonical_revision' => $churchService->canonical_revision,
            'base_canonical_hash' => $churchService->canonical_hash,
            'included_source_hashes' => $machineRecords->pluck('revision_hash')->sort()->values()->all(),
            'proposed_items' => $projection->items,
            'proposed_hash' => $projection->hash,
            'field_decisions' => $projection->fieldDecisions,
            'conflicts' => $stagingReasons,
            'status' => ChurchServiceProposalStatus::Pending,
        ]);
    }

    /**
     * Whether a pending proposal on a reviewed service only repeats evidence the person already
     * ruled on, so settling it needs no one ({@see repeatsWhatWasReviewed()}). Its trigger must be
     * the newest machine evidence: a proposal staged before later evidence arrived answers nothing.
     *
     * @param  Collection<int, ChurchServiceSourceRecord>  $records  every revision of the service
     */
    public function proposalRepeatsWhatWasReviewed(ChurchServiceMergeProposal $proposal, Collection $records): bool
    {
        $machineRecords = $records
            ->reject(fn (ChurchServiceSourceRecord $record): bool => $record->source === ChurchServiceSource::Manual)
            ->values();
        $trigger = $machineRecords->firstWhere('id', $proposal->trigger_source_record_id);

        if (! $trigger instanceof ChurchServiceSourceRecord
            || $machineRecords->contains(fn (ChurchServiceSourceRecord $record): bool => $record->id > $trigger->id)) {
            return false;
        }

        return $this->repeatsWhatWasReviewed(
            [['kind' => 'reviewed_service']],
            $trigger,
            $machineRecords,
            $this->projector->project($machineRecords),
        );
    }

    /**
     * Whether a revision on a reviewed service only repeats what its machine evidence already said.
     *
     * A person's review is a manual record, and the projection then follows that record alone, so
     * the machine projection never hashes like the canonical list: every later upload looked like a
     * disagreement, and an OpenLP file that agreed with the reviewed email reopened the review
     * (service review backlog plan, journey 2, 2026-12-10). The person ruled on the machine evidence
     * as it stood, so the question is whether this revision changes what that evidence says. Only
     * the reviewed-service reason may be waived this way; rows no evidence explains or an incomplete
     * audit still stage, and so does any conflict the earlier evidence did not already carry.
     *
     * A conflict the earlier evidence carried is one the person ruled on. An email plan nothing else
     * can check always says so, and requiring conflict-free evidence reopened 47 reviewed services
     * when an unchanged archive was imported again (2026-12-19).
     *
     * @param  list<array<string, mixed>>  $stagingReasons
     * @param  Collection<int, ChurchServiceSourceRecord>  $machineRecords
     */
    private function repeatsWhatWasReviewed(
        array $stagingReasons,
        ChurchServiceSourceRecord $trigger,
        Collection $machineRecords,
        ChurchServiceProjection $projection,
    ): bool {
        if (array_column($stagingReasons, 'kind') !== ['reviewed_service']) {
            return false;
        }

        $earlierRecords = $machineRecords
            ->reject(fn (ChurchServiceSourceRecord $record): bool => $record->is($trigger))
            ->values();

        if ($earlierRecords->isEmpty()) {
            return false;
        }

        $earlier = $this->projector->project($earlierRecords);

        $ruledOn = array_map(CanonicalJson::hash(...), $earlier->conflicts);

        return $this->visibleContent($earlier) === $this->visibleContent($projection)
            && array_diff(array_map(CanonicalJson::hash(...), $projection->conflicts), $ruledOn) === [];
    }

    /**
     * What a projection would show: each item's place, kind, title, song and reading, without the
     * provenance a new source adds to an item it agrees with.
     *
     * @return list<array<string, mixed>>
     */
    private function visibleContent(ChurchServiceProjection $projection): array
    {
        return array_map(static fn (array $item): array => [
            'position' => $item['position'] ?? null,
            'type' => $item['type'] ?? null,
            'section_type' => $item['section_type'] ?? null,
            'title' => $item['title'] ?? null,
            'song_id' => $item['song_id'] ?? null,
            'canonical_identity' => $item['canonical_identity'] ?? null,
        ], $projection->items);
    }

    /**
     * A withdrawal adds no evidence, so the proposal it stages belongs to the newest evidence still
     * standing: the latest run's revision, which is the trigger a destination without the retired run
     * stages the same proposal from (1130, 2026-12-02). With nothing left standing it is its own.
     *
     * @param  Collection<int, ChurchServiceSourceRecord>  $machineRecords
     */
    private function proposalTrigger(ChurchServiceSourceRecord $trigger, Collection $machineRecords): ChurchServiceSourceRecord
    {
        if (! $trigger->isWithdrawal()) {
            return $trigger;
        }

        return $this->projector->activeSourceRecords($machineRecords)
            ->reject(fn (ChurchServiceSourceRecord $record): bool => $record->isWithdrawal())
            ->sortByDesc(fn (ChurchServiceSourceRecord $record): int => (int) $record->id)
            ->first() ?? $trigger;
    }
}
