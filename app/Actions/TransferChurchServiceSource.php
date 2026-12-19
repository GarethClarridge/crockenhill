<?php

declare(strict_types=1);

namespace App\Actions;

use App\Data\ChurchServiceSourceRevision;
use App\Enums\ChurchServiceSource;
use App\Models\ChurchService;
use App\Models\ChurchServiceItemAssertion;
use App\Models\ChurchServiceSourceRecord;
use App\Services\ChurchService\ChurchServiceSourceRevisionLineageInspector;
use App\Support\CanonicalJson;
use App\Support\ChurchServiceSourceKey;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Move a source's evidence to the service it belongs to, or set it aside.
 *
 * A source key belongs to one service at a time. When evidence was filed on the wrong service (the
 * spring 2022 building work put the 2pm slides on the evening service, beside the 10am plan), the
 * old lineage receives a withdrawal revision and the same assertions are ingested on the right
 * service, carrying where they came from and why. Nothing is re-parsed, so the evidence is exactly
 * what was imported. A source that is no evidence for any service (a copy of another date's email)
 * is withdrawn without moving.
 */
class TransferChurchServiceSource
{
    public function __construct(
        private readonly IngestChurchServiceSourceRevision $ingest,
        private readonly ChurchServiceSourceRevisionLineageInspector $lineageInspector,
    ) {}

    public function transfer(ChurchService $from, ChurchService $to, ChurchServiceSource $source, string $sourceKey, string $note): ChurchServiceSourceRecord
    {
        if ($from->is($to)) {
            throw new RuntimeException('A source can only be moved to a different service.');
        }

        return DB::transaction(function () use ($from, $to, $source, $sourceKey, $note): ChurchServiceSourceRecord {
            $leaf = $this->liveLeaf($from, $source, $sourceKey);
            $this->ingestWithdrawal($from, $leaf, ['reason' => 'transferred', 'note' => $note, 'transferred_to' => $to->id]);

            /** @var list<array<string, mixed>> $assertions */
            $assertions = $leaf->assertions
                ->sortBy('source_position')
                ->map(fn (ChurchServiceItemAssertion $assertion): array => Arr::except(
                    Arr::only($assertion->attributesToArray(), $assertion->getFillable()),
                    ['source_record_id'],
                ))
                ->values()
                ->all();

            return $this->ingest->execute($to, new ChurchServiceSourceRevision(
                source: $source,
                sourceKey: $leaf->source_key,
                inputHash: (string) $leaf->input_hash,
                assertions: $assertions,
                processingFingerprint: [
                    ...($leaf->processing_fingerprint ?? []),
                    'transferred_from' => ['church_service_id' => $from->id, 'note' => $note],
                ],
                serviceContent: $leaf->service_content,
                batchHash: $leaf->batch_hash,
                payloadComplete: $leaf->payload_complete,
                capturedAt: $leaf->captured_at,
            ))->sourceRecord;
        });
    }

    public function withdraw(ChurchService $service, ChurchServiceSource $source, string $sourceKey, string $note): void
    {
        DB::transaction(function () use ($service, $source, $sourceKey, $note): void {
            $this->ingestWithdrawal($service, $this->liveLeaf($service, $source, $sourceKey), ['reason' => 'set_aside', 'note' => $note]);
        });
    }

    private function liveLeaf(ChurchService $service, ChurchServiceSource $source, string $sourceKey): ChurchServiceSourceRecord
    {
        $lineage = $service->sourceRecords()
            ->with('assertions')
            ->where('source', $source->value)
            ->where('source_key_hash', ChurchServiceSourceKey::identity($sourceKey))
            ->get();
        $leaf = $this->lineageInspector->activeLeaf($lineage, $lineage);

        if (! $leaf instanceof ChurchServiceSourceRecord || $leaf->isWithdrawal()) {
            throw new RuntimeException("Service {$service->id} holds no live {$source->value} evidence under that key.");
        }

        return $leaf;
    }

    /** @param array<string, mixed> $details */
    private function ingestWithdrawal(ChurchService $service, ChurchServiceSourceRecord $leaf, array $details): void
    {
        $this->ingest->execute($service, new ChurchServiceSourceRevision(
            source: $leaf->source,
            sourceKey: $leaf->source_key,
            inputHash: CanonicalJson::hash(['withdrawn' => $leaf->source_key, 'church_service_id' => $service->id, 'revision' => $leaf->id]),
            assertions: [],
            processingFingerprint: ['format' => ChurchServiceSourceRecord::WITHDRAWAL_FORMAT, 'version' => 1, ...$details],
            capturedAt: now(),
        ));
    }
}
