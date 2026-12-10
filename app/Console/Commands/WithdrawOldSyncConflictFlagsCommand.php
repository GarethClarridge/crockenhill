<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\IngestChurchServiceSourceRevision;
use App\Enums\ChurchServiceProposalStatus;
use App\Models\ChurchService;
use App\Models\ChurchServiceItem;
use App\Models\MediaProcessingLog;
use App\Services\ChurchService\ChurchServiceProjectionPersister;
use App\Services\ChurchService\ChurchServiceProjector;
use App\Services\ChurchService\ServiceReviewRecheck;
use App\Support\CanonicalJson;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Withdraws the review flag the removed item sync left on services whose evidence now projects
 * without a conflict.
 *
 * The sync flagged a service "Incoming service data conflicted with existing items." whenever a
 * run's items disagreed with the rows, and nothing withdrew the reason once the evidence projector
 * settled the disagreement (service review backlog plan, journey 2, 2026-12-10). The projection
 * persister now owns that reason alongside its own, so this re-applies each service's projection
 * and lets the persister withdraw it, recomputing the flag from whatever reason still stands.
 *
 * A service is applied only when its projection raises no conflict, explains every row and
 * changes nothing the service shows; a service named in --accept-changes-for may also have its
 * listed changes applied. A pending proposal, a held run, a reviewed service or missing evidence
 * holds it: the recheck does not count a held run, so the run's own queue would be its only trace.
 * Re-applying never announces a list change, which would queue paid structure re-detection.
 *
 * Delete once the apply has run locally and in production and a dry run reports no service.
 */
class WithdrawOldSyncConflictFlagsCommand extends Command
{
    protected $signature = 'service:withdraw-old-sync-conflict-flags
                            {--apply : Withdraw the flags the dry run reports as withdrawable}
                            {--accept-changes-for= : Comma-separated service ids whose reported row changes may be applied}
                            {--report=private/service-review/withdraw-old-sync-conflict-flags.json : Report path below storage/app/private}';

    protected $description = 'Withdraw the old item sync\'s conflict flag where the evidence now projects cleanly';

    public function handle(
        ChurchServiceProjector $projector,
        ChurchServiceProjectionPersister $persister,
        IngestChurchServiceSourceRevision $ingest,
        ServiceReviewRecheck $recheck,
    ): int {
        $reportPath = ltrim((string) $this->option('report'), '/');

        if (! str_starts_with($reportPath, 'private/') || str_contains($reportPath, '..')) {
            $this->error('The report must be written below storage/app/private.');

            return self::FAILURE;
        }

        $apply = (bool) $this->option('apply');
        $acceptChangesFor = array_map('intval', array_filter(explode(',', (string) $this->option('accept-changes-for'))));
        $services = [];

        $flagged = ChurchService::query()
            ->where('needs_review', true)
            ->where('review_reason', ServiceReviewRecheck::OLD_SYNC_CONFLICT_REASON)
            ->orderBy('id')
            ->get();

        foreach ($flagged as $churchService) {
            $services[] = DB::transaction(fn (): array => $this->settle(
                $churchService,
                $apply,
                in_array($churchService->id, $acceptChangesFor, true),
                $projector,
                $persister,
                $ingest,
                $recheck,
            ));
        }

        $summary = collect($services)->countBy('outcome')->sortKeys()->all();
        $report = [
            'format' => 'crockenhill-withdraw-old-sync-conflict-flags',
            'version' => 1,
            'generated_at' => now()->toIso8601String(),
            'applied' => $apply,
            'summary' => $summary,
            'still_flagged' => collect($services)->filter(fn (array $service): bool => $service['still_flagged_for'] !== [])->count(),
            'services' => $services,
        ];

        Storage::disk('local')->put($reportPath, CanonicalJson::encode($report).PHP_EOL);

        $this->table(['Outcome', 'Services'], collect($summary)->map(fn (int $count, string $outcome): array => [$outcome, $count])->values()->all());
        $this->line(sprintf('%d of them stay flagged for another reason.', $report['still_flagged']));
        $this->info("Report: storage/app/{$reportPath}");

        if (! $apply && ($summary['withdrawable'] ?? 0) > 0) {
            $this->comment('Read the report, then re-run with --apply to withdraw the withdrawable flags.');
        }

        return self::SUCCESS;
    }

    /**
     * @return array{church_service_id: int, identity: string, outcome: string, reason: string, still_flagged_for: list<string>, unexplained: list<string>, changes: list<string>, added: list<string>, removed: list<string>}
     */
    private function settle(
        ChurchService $churchService,
        bool $apply,
        bool $acceptChanges,
        ChurchServiceProjector $projector,
        ChurchServiceProjectionPersister $persister,
        IngestChurchServiceSourceRevision $ingest,
        ServiceReviewRecheck $recheck,
    ): array {
        $service = ChurchService::query()->whereKey($churchService->id)->lockForUpdate()->firstOrFail();
        $items = $service->items()->get();
        $records = $service->sourceRecords()->with(['assertions', 'assertions.sourceRecord'])->get();
        $result = [
            'church_service_id' => $service->id,
            'identity' => "{$service->date->toDateString()}|{$service->service->value}",
            'outcome' => 'held',
            'reason' => '',
            'still_flagged_for' => [],
            'unexplained' => [],
            'changes' => [],
            'added' => [],
            'removed' => [],
        ];

        if ($service->reviewed_canonical_revision !== null || $service->manual_reviewed_at !== null) {
            return [...$result, 'reason' => 'A person has reviewed this service.'];
        }

        if ($service->mergeProposals()->where('status', ChurchServiceProposalStatus::Pending)->exists()) {
            return [...$result, 'reason' => 'A proposal on this service is waiting for a person.'];
        }

        if (MediaProcessingLog::query()->awaitingManualSermonReview()->where('church_service_id', $service->id)->exists()) {
            return [...$result, 'reason' => 'A run on this service is held for review.'];
        }

        if ($records->isEmpty()) {
            return [...$result, 'reason' => 'The service has no source evidence to project.'];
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
        $result = [...$result, 'changes' => $changes, 'added' => $added, 'removed' => $removed];
        $changesRows = $changes !== [] || $added !== [] || $removed !== [];

        if ($changesRows && ! $acceptChanges) {
            return [...$result, 'reason' => 'Re-applying the projection would change what the service shows.'];
        }

        $withoutOldReason = $service->replicate()->forceFill(['review_reason' => null]);
        $withoutOldReason->id = $service->id;
        $result = [
            ...$result,
            'outcome' => $apply ? 'withdrawn' : 'withdrawable',
            'reason' => $changesRows
                ? 'The projection raises no conflict; its listed changes were accepted.'
                : 'The projection raises no conflict and changes nothing the service shows.',
            'still_flagged_for' => $recheck->remainingReasons($withoutOldReason),
        ];

        if ($apply) {
            $persister->apply($service, $projection, dispatchEvents: false, force: $changesRows);
        }

        return $result;
    }

    /**
     * What re-applying would change on the rows it keeps.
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
