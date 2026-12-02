<?php

declare(strict_types=1);

namespace App\Services\ChurchService;

use App\Enums\ChurchServiceProposalStatus;
use App\Enums\ChurchServiceSource;
use App\Enums\ProcessingStatus;
use App\Models\ChurchService;
use App\Models\ChurchServiceMergeProposal;
use App\Models\ChurchServiceSourceRecord;
use App\Models\MediaProcessingLog;
use Illuminate\Support\Collection;
use RuntimeException;

/**
 * Register G19 (12-02): a service whose only machine evidence is our own processing runs is finalised
 * to its latest completed run's structure by a recorded rule, rather than by reviewing each service.
 *
 * The run's own gates (the four-draw ensemble, composition review and holds) already judged that
 * structure. What is left on the service is a pending proposal per projection, each its own census
 * class, so the per-class route saves nothing. The head livestream proposal of the latest completed,
 * unretired run is accepted and pending proposals from older runs or older revisions are rejected,
 * each through {@see ChurchServiceProposalRuleService}, so the review invariants stay the workbench's.
 * Anything else is left for review: a non-livestream source, or no pending proposal from that run.
 */
class OwnRunStructureFinalisation
{
    public const RULE = 'G19';

    public function __construct(
        private readonly ChurchServiceProposalCensus $census,
        private readonly ChurchServiceProposalRuleService $rules,
    ) {}

    /**
     * @return array{service_id: int, processing_id: string|null, accept: int|null, reject: list<int>, refusal: string|null}
     */
    public function plan(ChurchService $service): array
    {
        $plan = ['service_id' => (int) $service->id, 'processing_id' => null, 'accept' => null, 'reject' => [], 'refusal' => null];
        $records = ChurchServiceSourceRecord::query()->where('church_service_id', $service->id)->get();
        $others = $records
            ->reject(static fn (ChurchServiceSourceRecord $record): bool => in_array($record->source, [ChurchServiceSource::Livestream, ChurchServiceSource::Manual], true))
            ->map(static fn (ChurchServiceSourceRecord $record): string => $record->source->value)
            ->unique()->sort()->values();

        if ($others->isNotEmpty()) {
            return [...$plan, 'refusal' => 'a source other than our own runs: '.$others->implode(', ')];
        }

        /** @var Collection<int, ChurchServiceMergeProposal> $pending */
        $pending = ChurchServiceMergeProposal::query()
            ->with('triggerSourceRecord')
            ->where('church_service_id', $service->id)
            ->where('status', ChurchServiceProposalStatus::Pending)
            ->orderBy('id')
            ->get();

        if ($pending->isEmpty()) {
            return [...$plan, 'refusal' => 'nothing pending'];
        }

        $run = MediaProcessingLog::query()
            ->where('church_service_id', $service->id)
            ->where('status', ProcessingStatus::Completed)
            ->whereNull('superseded_at')
            ->orderByDesc('id')
            ->first();

        if (! $run instanceof MediaProcessingLog) {
            return [...$plan, 'refusal' => 'no completed run'];
        }

        $plan['processing_id'] = $run->processing_id;
        $head = $records
            ->filter(static fn (ChurchServiceSourceRecord $record): bool => $record->source === ChurchServiceSource::Livestream
                && str_starts_with((string) $record->source_key, $run->processing_id.'|'))
            ->reject(static fn (ChurchServiceSourceRecord $record): bool => $records->contains('supersedes_id', $record->id))
            ->sortByDesc('id')
            ->first();
        $accept = $head === null ? null : $pending->firstWhere('trigger_source_record_id', $head->id);

        if (! $accept instanceof ChurchServiceMergeProposal) {
            return [...$plan, 'refusal' => "no pending proposal from the latest run {$run->processing_id}"];
        }

        foreach ($pending as $proposal) {
            if ($proposal->triggerSourceRecord?->source !== ChurchServiceSource::Livestream) {
                return [...$plan, 'refusal' => "pending proposal {$proposal->id} is not from a livestream projection"];
            }
        }

        return [
            ...$plan,
            'accept' => (int) $accept->id,
            'reject' => array_values(array_map(intval(...), $pending->where('id', '!=', $accept->id)->pluck('id')->all())),
        ];
    }

    /**
     * Rejections first, so the accepted proposal's items are the service's final position.
     *
     * @param  array{service_id: int, processing_id: string|null, accept: int|null, reject: list<int>, refusal: string|null}  $plan
     */
    public function apply(ChurchService $service, array $plan, int $operatorId): void
    {
        if ($plan['refusal'] !== null || $plan['accept'] === null || $plan['service_id'] !== (int) $service->id) {
            throw new RuntimeException("Service {$service->id} has no applicable G19 plan.");
        }

        if ($this->plan($service) !== $plan) {
            throw new RuntimeException("Service {$service->id} changed since its G19 plan was made.");
        }

        foreach ($plan['reject'] as $proposalId) {
            $this->decide($proposalId, 'rejected', "Register G19: superseded by run {$plan['processing_id']}'s structure, the service's latest completed run.", $operatorId);
        }

        $this->decide($plan['accept'], 'accepted', "Register G19: the structure of run {$plan['processing_id']}, the service's latest completed run, judged by that run's own gates.", $operatorId);
    }

    private function decide(int $proposalId, string $disposition, string $rationale, int $operatorId): void
    {
        $proposal = ChurchServiceMergeProposal::query()->with(['churchService', 'triggerSourceRecord.assertions'])->findOrFail($proposalId);
        $this->rules->apply($this->census->classKey($proposal), [$proposalId], $disposition, $rationale, $operatorId);
    }
}
