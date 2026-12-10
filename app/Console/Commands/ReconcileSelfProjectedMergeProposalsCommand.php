<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\IngestChurchServiceSourceRevision;
use App\Enums\ChurchServiceProposalStatus;
use App\Models\ChurchServiceItem;
use App\Models\ChurchServiceMergeProposal;
use App\Services\ChurchService\ServiceReviewRecheck;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Retires merge proposals a livestream projection raised against its own items.
 *
 * Until the projection was reordered it synchronised canonical items before
 * ingesting the source revision that explains them, so the ingest read its own
 * brand-new items as legacy content and staged an `unnormalized_legacy_items`
 * proposal. Every one of the 24 proposals the historic-video pilot produced was
 * this and nothing else.
 *
 * Reprojecting cannot clear them: the revision is already on record, so a second
 * ingest is an idempotent no-op that never reaches the code retiring stale
 * proposals. They are settled here instead, from the sections and source
 * revisions already stored and with no model spend.
 *
 * A proposal is retired only when the ingest guard itself would no longer stage
 * it ({@see IngestChurchServiceSourceRevision::hasUnexplainedLegacyItems()}): every
 * unevidenced item is a livestream item the triggering run's own sections link to.
 * One genuine legacy item, or a planned OpenLP or email item the run merged into,
 * and the proposal stands, because that is the case the guard exists for. The
 * guard has applied the same rule to new projections since 2026-12-09, so this
 * settles the proposals raised before then.
 *
 * Retiring a proposal settles its question, not the service's: the service flag is
 * then recomputed from every reason that remains ({@see ServiceReviewRecheck}), so a
 * flagged section or another pending proposal keeps the service flagged. The dry
 * run reports which services would clear and what keeps the others.
 *
 * Delete once the pilot, canary and final-round proposals are settled.
 */
class ReconcileSelfProjectedMergeProposalsCommand extends Command
{
    protected $signature = 'service:reconcile-self-projected-proposals
                            {--apply : Retire the proposals this run proves self-inflicted}';

    protected $description = 'Retire unnormalized_legacy_items proposals a livestream projection raised against its own items';

    public function handle(IngestChurchServiceSourceRevision $ingest, ServiceReviewRecheck $recheck): int
    {
        $proposals = ChurchServiceMergeProposal::query()
            ->where('status', ChurchServiceProposalStatus::Pending)
            ->with(['churchService', 'triggerSourceRecord'])
            ->orderBy('id')
            ->get()
            ->filter(fn (ChurchServiceMergeProposal $proposal): bool => $this->isLegacyItemsOnly($proposal));

        if ($proposals->isEmpty()) {
            $this->info('No pending unnormalized_legacy_items proposals to reconcile.');

            return self::SUCCESS;
        }

        $rows = [];
        /** @var array<int, list<ChurchServiceMergeProposal>> $retirableByService */
        $retirableByService = [];

        foreach ($proposals as $proposal) {
            $unexplained = $proposal->churchService !== null && $proposal->triggerSourceRecord !== null
                ? $ingest->unexplainedLegacyItems($proposal->churchService, $proposal->triggerSourceRecord)
                : null;
            $selfInflicted = $unexplained !== null && $unexplained->isEmpty();

            if ($selfInflicted) {
                $retirableByService[$proposal->church_service_id][] = $proposal;
            }

            $rows[] = [
                $proposal->id,
                $proposal->church_service_id,
                $this->identity($proposal),
                $selfInflicted ? 'self-inflicted' : 'genuine legacy',
                $unexplained === null ? 'no service or trigger' : $unexplained
                    ->map(fn (ChurchServiceItem $item): string => sprintf('%s [%s]', $item->title, $item->source->value ?? 'none'))
                    ->implode('; '),
            ];
        }

        $this->table(['Proposal', 'Service', 'Identity', 'Verdict', 'Unexplained items'], $rows);

        $serviceRows = [];
        $clearing = 0;

        foreach ($retirableByService as $serviceProposals) {
            $churchService = $serviceProposals[0]->churchService;
            if ($churchService === null) {
                continue;
            }
            $remaining = $recheck->remainingReasons($churchService, array_map(static fn (ChurchServiceMergeProposal $proposal): int => $proposal->id, $serviceProposals));
            $clearing += $remaining === [] ? 1 : 0;
            $serviceRows[] = [$churchService->id, $this->identity($serviceProposals[0]), $remaining === [] ? 'clears' : 'stays: '.implode('; ', $remaining)];
        }

        $retirableCount = array_sum(array_map(count(...), $retirableByService));
        $this->table(['Service', 'Identity', 'Flag after retirement'], $serviceRows);

        if (! $this->option('apply')) {
            $this->info(sprintf(
                '%d of %d proposals are self-inflicted, on %d services; %d of those services would have no other reason for review. Re-run with --apply to retire them.',
                $retirableCount,
                $proposals->count(),
                count($retirableByService),
                $clearing,
            ));

            return self::SUCCESS;
        }

        $stillFlagged = 0;

        foreach ($retirableByService as $serviceProposals) {
            DB::transaction(function () use ($serviceProposals, $recheck, &$stillFlagged): void {
                foreach ($serviceProposals as $proposal) {
                    $proposal->forceFill(['status' => ChurchServiceProposalStatus::Stale->value])->save();
                }

                if ($serviceProposals[0]->churchService !== null && $recheck->afterProposalsSettled($serviceProposals[0]->churchService)) {
                    $stillFlagged++;
                }
            });
        }

        $this->info(sprintf(
            'Retired %d self-inflicted proposals on %d services; %d services stay flagged for another reason.',
            $retirableCount,
            count($retirableByService),
            $stillFlagged,
        ));

        return self::SUCCESS;
    }

    private function identity(ChurchServiceMergeProposal $proposal): string
    {
        $churchService = $proposal->churchService;

        if ($churchService === null) {
            return '';
        }

        return $churchService->date->toDateString().' '.$churchService->service->value;
    }

    /**
     * Whether the proposal's only complaint is the one this command settles.
     *
     * A proposal carrying any other conflict is a real disagreement and is left
     * alone whatever else is true of its items.
     */
    private function isLegacyItemsOnly(ChurchServiceMergeProposal $proposal): bool
    {
        $conflicts = $proposal->conflicts;

        if ($conflicts === []) {
            return false;
        }

        foreach ($conflicts as $conflict) {
            if (($conflict['kind'] ?? null) !== 'unnormalized_legacy_items') {
                return false;
            }
        }

        return true;
    }
}
