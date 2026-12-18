<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\IngestChurchServiceSourceRevision;
use App\Enums\ChurchServiceProposalStatus;
use App\Models\ChurchService;
use App\Models\ChurchServiceItem;
use App\Services\ChurchService\ChurchServiceProjectionPersister;
use App\Services\ChurchService\ChurchServiceProjector;
use App\Support\CanonicalJson;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Rebuilds the rows of services that hold items without evidence, where the service's own
 * evidence already accounts for every one of them.
 *
 * The removed item sync rewrote each livestream run's rows after the projector and dropped the
 * evidence on them (remove the old item sync plan, 2026-12-10, step 5). Those rows are explained
 * — the projection rebuilds each from its own source's evidence — but until they carry that
 * evidence the ingest guard has to keep reasoning about them. Rebuilding writes it.
 *
 * A service is rebuilt only when nothing about it is a person's to decide: it is not reviewed,
 * it has no pending proposal, its projection raises no conflict, every row without evidence is
 * rebuilt from its own source's evidence, and no row's title, type, song, section or order changes
 * and no row is added or removed.
 * Everything else is held and listed with its reason.
 * A held service lists the rows it would add or remove and every change, so the operator reads why. Rebuilding never announces a list change, because that would queue paid
 * structure re-detection for every run on the service.
 *
 * Delete once the apply has run locally and in production and a dry run reports no rebuildable
 * service.
 */
class RebuildUnevidencedServiceRowsCommand extends Command
{
    protected $signature = 'service:rebuild-unevidenced-rows
                            {--apply : Rebuild the services the dry run reports as rebuildable}
                            {--report=private/service-review/rebuild-unevidenced-rows.json : Report path below storage/app/private}';

    protected $description = 'Give rows without evidence the evidence their own sources already hold';

    public function handle(
        ChurchServiceProjector $projector,
        ChurchServiceProjectionPersister $persister,
        IngestChurchServiceSourceRevision $ingest,
    ): int {
        $reportPath = ltrim((string) $this->option('report'), '/');

        if (! str_starts_with($reportPath, 'private/') || str_contains($reportPath, '..')) {
            $this->error('The report must be written below storage/app/private.');

            return self::FAILURE;
        }

        $apply = (bool) $this->option('apply');
        $services = [];

        foreach ($this->servicesWithUnevidencedRows() as $churchService) {
            $services[] = DB::transaction(fn (): array => $this->settle($churchService, $apply, $projector, $persister, $ingest));
        }

        $summary = collect($services)->countBy('outcome')->sortKeys()->all();
        $report = [
            'format' => 'crockenhill-rebuild-unevidenced-rows',
            'version' => 1,
            'generated_at' => now()->toIso8601String(),
            'applied' => $apply,
            'summary' => $summary,
            'rows_without_evidence' => collect($services)->sum('rows_without_evidence'),
            'rows_rebuilt' => collect($services)->where('outcome', '!=', 'held')->sum('rows_without_evidence'),
            'services' => $services,
        ];

        Storage::disk('local')->put($reportPath, CanonicalJson::encode($report).PHP_EOL);

        $this->table(['Outcome', 'Services'], collect($summary)->map(fn (int $count, string $outcome): array => [$outcome, $count])->values()->all());
        $this->line(sprintf(
            '%d rows without evidence; %d of them in services %s.',
            $report['rows_without_evidence'],
            $report['rows_rebuilt'],
            $apply ? 'rebuilt' : 'a rebuild would settle',
        ));
        $this->info("Report: storage/app/{$reportPath}");

        if (! $apply && ($summary['rebuildable'] ?? 0) > 0) {
            $this->comment('Read the report, then re-run with --apply to rebuild the rebuildable services.');
        }

        return self::SUCCESS;
    }

    /**
     * @return Collection<int, ChurchService>
     */
    private function servicesWithUnevidencedRows(): Collection
    {
        $serviceIds = ChurchServiceItem::query()
            ->get(['id', 'church_service_id', 'metadata'])
            ->reject(fn (ChurchServiceItem $item): bool => $item->hasNormalizedEvidence())
            ->pluck('church_service_id')
            ->unique()
            ->sort()
            ->values();

        return ChurchService::query()->whereIn('id', $serviceIds)->orderBy('id')->get();
    }

    /**
     * @return array{church_service_id: int, identity: string, outcome: string, reason: string, rows_without_evidence: int, unexplained: list<string>, changes: list<string>, added: list<string>, removed: list<string>}
     */
    private function settle(
        ChurchService $churchService,
        bool $apply,
        ChurchServiceProjector $projector,
        ChurchServiceProjectionPersister $persister,
        IngestChurchServiceSourceRevision $ingest,
    ): array {
        $service = ChurchService::query()->whereKey($churchService->id)->lockForUpdate()->firstOrFail();
        $items = $service->items()->get();
        $records = $service->sourceRecords()->with(['assertions', 'assertions.sourceRecord'])->get();
        $result = [
            'church_service_id' => $service->id,
            'identity' => "{$service->date->toDateString()}|{$service->service->value}",
            'outcome' => 'held',
            'reason' => '',
            'rows_without_evidence' => $items->reject(fn (ChurchServiceItem $item): bool => $item->hasNormalizedEvidence())->count(),
            'unexplained' => [],
            'changes' => [],
            'added' => [],
            'removed' => [],
        ];

        if ($service->reviewed_canonical_revision !== null) {
            return [...$result, 'reason' => 'A person has reviewed this service.'];
        }

        if ($service->mergeProposals()->where('status', ChurchServiceProposalStatus::Pending)->exists()) {
            return [...$result, 'reason' => 'A proposal on this service is waiting for a person.'];
        }

        if ($records->isEmpty()) {
            return [...$result, 'reason' => 'The service has no source evidence to rebuild from.'];
        }

        $projection = $projector->project($records);

        if ($projection->conflicts !== []) {
            return [...$result, 'reason' => 'The projection raises '.count($projection->conflicts).' conflict(s).'];
        }

        $unexplained = $ingest->unexplainedLegacyItems($service, $projection);

        if ($unexplained->isNotEmpty()) {
            return [
                ...$result,
                'reason' => 'Rows no source evidence accounts for.',
                'unexplained' => array_values($unexplained->map(fn (ChurchServiceItem $item): string => $this->label($item))->all()),
            ];
        }

        $claims = $persister->claims($items, $projection->items);
        $claimedIds = collect($claims)->map(fn (ChurchServiceItem $item): int => $item->id)->all();
        $added = array_values(collect($projection->items)
            ->reject(fn (array $item, int $index): bool => isset($claims[$index]))
            ->map(fn (array $item): string => "{$item['title']} [{$item['source']}]")
            ->all());
        $removed = array_values($items
            ->reject(fn (ChurchServiceItem $item): bool => in_array($item->id, $claimedIds, true))
            ->map(fn (ChurchServiceItem $item): string => $this->label($item))
            ->all());
        $changes = $this->contentChanges($items, $claims, $projection->items);

        if ($changes !== [] || $added !== [] || $removed !== []) {
            return [
                ...$result,
                'reason' => 'A rebuild would change what the service shows.',
                'changes' => $changes,
                'added' => $added,
                'removed' => $removed,
            ];
        }

        $result = [
            ...$result,
            'outcome' => $apply ? 'rebuilt' : 'rebuildable',
            'reason' => 'Every row without evidence is rebuilt from its own source\'s evidence, and nothing it shows changes.',
        ];

        if ($apply) {
            $persister->apply($service, $projection, dispatchEvents: false, force: true);
        }

        return $result;
    }

    /**
     * What a rebuild would change on the rows it keeps. Stored evidence can be older than a row:
     * the removed sync wrote song matches made after a run's last projection straight onto the
     * row (service 1110's "Rejoice"), and only the next projection of that run records them.
     *
     * @param  Collection<int, ChurchServiceItem>  $items
     * @param  array<int, ChurchServiceItem>  $claims
     * @param  list<array<string, mixed>>  $projectedItems
     * @return list<string>
     */
    private function contentChanges(Collection $items, array $claims, array $projectedItems): array
    {
        $changes = [];

        foreach ($claims as $index => $row) {
            $projected = $projectedItems[$index];

            foreach (['title', 'type', 'song_id', 'livestream_service_section_id'] as $field) {
                $before = $row->getAttribute($field);
                $after = $projected[$field] ?? null;

                if ((string) $before !== (string) $after) {
                    $changes[] = "{$this->label($row)} {$field}: ".json_encode($before).' → '.json_encode($after);
                }
            }
        }

        ksort($claims);
        $projectedOrder = collect($claims)->map(fn (ChurchServiceItem $row): int => $row->id)->values()->all();
        $currentOrder = $items->sortBy('position')->pluck('id')
            ->filter(fn (int $id): bool => in_array($id, $projectedOrder, true))->values()->all();

        if ($projectedOrder !== $currentOrder) {
            $changes[] = 'The order of the rows changes.';
        }

        return $changes;
    }

    private function label(ChurchServiceItem $item): string
    {
        return "{$item->title} [{$item->source?->value}]";
    }
}
