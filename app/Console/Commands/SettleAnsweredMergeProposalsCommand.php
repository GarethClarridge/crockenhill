<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\IngestChurchServiceSourceRevision;
use App\Enums\ChurchServiceProposalStatus;
use App\Models\ChurchService;
use App\Models\ChurchServiceMergeProposal;
use App\Services\ChurchService\ChurchServiceProjectionPersister;
use App\Services\ChurchService\ChurchServiceProjector;
use App\Services\ChurchService\ProjectionRowChanges;
use App\Services\ChurchService\ServiceReviewRecheck;
use App\Support\CanonicalJson;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Settles merge proposals whose reason no longer stands.
 *
 * On a reviewed service, a proposal that only repeats evidence the person ruled on is staled and
 * the reviewed rows are left alone ({@see IngestChurchServiceSourceRevision::proposalRepeatsWhatWasReviewed()});
 * an unchanged archive re-import reopened 47 such services on 2026-12-19.
 *
 * A proposal is staged once, under the rules of that moment, and nothing asks again: when the
 * guard later learnt that a planned row the projection merges into the heard row is explained,
 * 13 local proposals kept their services waiting with no live cause (service review backlog plan,
 * journey 2, 2026-12-10). This asks the ingest the same question a new machine revision would —
 * {@see IngestChurchServiceSourceRevision::standingReasons()} — and, where nothing stands, does what
 * that revision would do: stales the pending proposals and applies the projection. The persister
 * then withdraws the projection's review reason and recomputes the flag from what remains.
 *
 * A service is applied only when no staging reason stands and the projection changes nothing the
 * service shows; a service named in --accept-changes-for may also have its listed changes applied.
 * Applying never announces a list change, which would queue paid structure re-detection.
 *
 * Delete once the apply has run locally and in production and a dry run reports nothing settleable.
 */
class SettleAnsweredMergeProposalsCommand extends Command
{
    protected $signature = 'service:settle-answered-merge-proposals
                            {--apply : Settle the services the dry run reports as settleable}
                            {--accept-changes-for= : Comma-separated service ids whose reported row changes may be applied}
                            {--report=private/service-review/settle-answered-merge-proposals.json : Report path below storage/app/private}';

    protected $description = 'Settle pending merge proposals whose staging reason no longer stands';

    public function handle(
        ChurchServiceProjector $projector,
        ChurchServiceProjectionPersister $persister,
        IngestChurchServiceSourceRevision $ingest,
        ProjectionRowChanges $rowChanges,
    ): int {
        $reportPath = ltrim((string) $this->option('report'), '/');

        if (! str_starts_with($reportPath, 'private/') || str_contains($reportPath, '..')) {
            $this->error('The report must be written below storage/app/private.');

            return self::FAILURE;
        }

        $apply = (bool) $this->option('apply');
        $acceptChangesFor = array_map('intval', array_filter(explode(',', (string) $this->option('accept-changes-for'))));
        $services = [];

        $serviceIds = ChurchServiceMergeProposal::query()
            ->where('status', ChurchServiceProposalStatus::Pending)
            ->distinct()
            ->orderBy('church_service_id')
            ->pluck('church_service_id');

        foreach ($serviceIds as $serviceId) {
            $services[] = DB::transaction(fn (): array => $this->settle(
                (int) $serviceId,
                $apply,
                in_array((int) $serviceId, $acceptChangesFor, true),
                $projector,
                $persister,
                $ingest,
                $rowChanges,
            ));
        }

        $summary = collect($services)->countBy('outcome')->sortKeys()->all();
        $report = [
            'format' => 'crockenhill-settle-answered-merge-proposals',
            'version' => 1,
            'generated_at' => now()->toIso8601String(),
            'applied' => $apply,
            'summary' => $summary,
            'services' => $services,
        ];

        Storage::disk('local')->put($reportPath, CanonicalJson::encode($report).PHP_EOL);

        $this->table(['Outcome', 'Services'], collect($summary)->map(fn (int $count, string $outcome): array => [$outcome, $count])->values()->all());
        $this->info("Report: storage/app/{$reportPath}");

        if (! $apply && ($summary['settleable'] ?? 0) > 0) {
            $this->comment('Read the report, then re-run with --apply to settle the settleable services.');
        }

        return self::SUCCESS;
    }

    /**
     * @return array{church_service_id: int, identity: string, outcome: string, reason: string, proposal_ids: list<int>, standing_reasons: list<string>, still_flagged: bool|null, changes: list<string>, added: list<string>, removed: list<string>}
     */
    private function settle(
        int $serviceId,
        bool $apply,
        bool $acceptChanges,
        ChurchServiceProjector $projector,
        ChurchServiceProjectionPersister $persister,
        IngestChurchServiceSourceRevision $ingest,
        ProjectionRowChanges $rowChanges,
    ): array {
        $service = ChurchService::query()->whereKey($serviceId)->lockForUpdate()->firstOrFail();
        $records = $service->sourceRecords()->with(['assertions', 'assertions.sourceRecord'])->get();
        $pending = $service->mergeProposals()->where('status', ChurchServiceProposalStatus::Pending);
        $result = [
            'church_service_id' => $service->id,
            'identity' => "{$service->date->toDateString()}|{$service->service->value}",
            'outcome' => 'held',
            'reason' => '',
            'proposal_ids' => array_values(array_map('intval', $pending->clone()->orderBy('id')->pluck('id')->all())),
            'standing_reasons' => [],
            'still_flagged' => null,
            'changes' => [],
            'added' => [],
            'removed' => [],
        ];

        if ($records->isEmpty()) {
            return [...$result, 'reason' => 'The service has no source evidence to project.'];
        }

        $projection = $projector->project($records);
        $standing = array_values(array_unique(array_map(
            static fn (array $reason): string => (string) ($reason['kind'] ?? 'unknown'),
            $ingest->standingReasons($service, $records, $projection),
        )));

        if ($standing === ['reviewed_service']
            && $pending->clone()->get()->every(fn (ChurchServiceMergeProposal $proposal): bool => $ingest->proposalRepeatsWhatWasReviewed($proposal, $records))) {
            $result = [
                ...$result,
                'standing_reasons' => $standing,
                'outcome' => $apply ? 'settled' : 'settleable',
                'reason' => 'The proposal repeats evidence the person already reviewed; their rows stand.',
            ];

            if ($apply) {
                $pending->update(['status' => ChurchServiceProposalStatus::Stale->value]);
                $result['still_flagged'] = app(ServiceReviewRecheck::class)->afterProposalsSettled($service);
            }

            return $result;
        }

        if ($standing !== []) {
            return [...$result, 'standing_reasons' => $standing, 'reason' => 'A staging reason still stands.'];
        }

        $described = $rowChanges->describe($service, $service->items()->get(), $projection);
        $result = [...$result, ...$described];
        $changesRows = ProjectionRowChanges::changesAnything($described);

        if ($changesRows && ! $acceptChanges) {
            return [...$result, 'reason' => 'Applying the projection would change what the service shows.'];
        }

        $result = [
            ...$result,
            'outcome' => $apply ? 'settled' : 'settleable',
            'reason' => $changesRows
                ? 'No staging reason stands; the listed changes were accepted.'
                : 'No staging reason stands and the projection changes nothing the service shows.',
        ];

        if ($apply) {
            $pending->update(['status' => ChurchServiceProposalStatus::Stale->value]);
            // Forced so every row is rewritten with the evidence that explains it, even where the list's hash is unchanged.
            $persister->apply($service, $projection, dispatchEvents: false, force: true);
            $result['still_flagged'] = (bool) $service->fresh()?->needs_review;
        }

        return $result;
    }
}
