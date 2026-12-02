<?php

declare(strict_types=1);

namespace App\Services\ChurchService;

use App\Enums\ChurchServiceProposalStatus;
use App\Enums\ChurchServiceSource;
use App\Jobs\ReconcileServiceSections;
use App\Models\ChurchService;
use App\Models\ChurchServiceMergeProposal;
use App\Models\MediaProcessingLog;
use App\Services\Processing\MediaProcessingIdentityResolver;

class ChurchServiceReconciliationDispatcher
{
    public function __construct(
        private readonly MediaProcessingIdentityResolver $identityResolver,
    ) {}

    /**
     * @param  array<string, mixed>  $triggerContext
     */
    public function dispatchForChurchService(ChurchService $churchService, array $triggerContext = []): int
    {
        $serviceDate = $churchService->date->toDateString();
        $queue = (string) config('media-processing.queues.livestream', 'livestream-processing');

        // A superseded run lost its service to a later run; detecting it again only fails it (943).
        // Every whole-service run is reconciled, a service recorded as sound included (review finding 13).
        $matchingRuns = $this->identityResolver
            ->scopeMatchesIdentity(
                MediaProcessingLog::query()->wholeService()->completed()->notSuperseded(),
                $serviceDate,
                $churchService->service
            )
            ->get();

        $listed = $churchService->items()->orderBy('position')->pluck('canonical_identity')->values()->all();
        $matchingRuns = $matchingRuns->reject(fn (MediaProcessingLog $run): bool => $this->listIsRunsOwnProjection($churchService, $run, $listed));

        foreach ($matchingRuns as $processingLog) {
            $this->recordTriggerContext($processingLog, $triggerContext);

            ReconcileServiceSections::dispatch($processingLog, $churchService)
                ->onQueue($queue);
        }

        return $matchingRuns->count();
    }

    /**
     * Whether the service's list is exactly what this run projected and a review accepted. Re-detecting
     * the run can then only reproduce its own structure, at the cost of paid ensemble calls; finalising
     * a service to its run's structure (register G19) did exactly that for every finalised service
     * (stage C part 4, 12-02). Any other list, including one a reviewer edited afterwards, still reconciles.
     *
     * @param  array<int, mixed>  $listed
     */
    private function listIsRunsOwnProjection(ChurchService $churchService, MediaProcessingLog $run, array $listed): bool
    {
        $accepted = ChurchServiceMergeProposal::query()
            ->where('church_service_id', $churchService->id)
            ->where('status', ChurchServiceProposalStatus::Accepted)
            ->whereHas('triggerSourceRecord', fn ($records) => $records
                ->where('source', ChurchServiceSource::Livestream)
                ->where('source_key', 'like', str_replace(['%', '_'], ['\%', '\_'], $run->processing_id).'|%'))
            ->orderByDesc('id')
            ->first();

        return $accepted instanceof ChurchServiceMergeProposal
            && array_column((array) $accepted->proposed_items, 'canonical_identity') === $listed;
    }

    /**
     * @param  array<string, mixed>  $triggerContext
     */
    private function recordTriggerContext(MediaProcessingLog $processingLog, array $triggerContext): void
    {
        if ($triggerContext === []) {
            return;
        }

        $processingMetadata = $processingLog->processing_metadata?->toArray() ?? [];
        $history = $processingMetadata['reconciliation_triggers'] ?? [];

        if (! is_array($history)) {
            $history = [];
        }

        $history[] = array_merge([
            'triggered_at' => now()->toIso8601String(),
        ], $triggerContext);

        $processingMetadata['reconciliation_triggers'] = $history;

        $processingLog->forceFill([
            'processing_metadata' => $processingMetadata,
        ])->saveQuietly();
    }
}
