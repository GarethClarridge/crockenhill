<?php

declare(strict_types=1);

namespace App\Queries;

use App\Enums\ChurchServiceProposalStatus;
use App\Enums\InboundEmailStatus;
use App\Models\ChurchService;
use App\Models\ChurchServiceMergeProposal;
use App\Models\InboundEmail;
use App\Models\MediaProcessingLog;
use App\Services\Public\PublicServiceContentEligibility;

/**
 * The exact membership behind each of the six attention totals ({@see AdminAttentionCounts}), read
 * through the same predicates, so a count can be reconciled item by item rather than by its total
 * (service review backlog plan, December 10 sequence §1). Uncapped: the dashboard shows the first
 * fifty; this lists every member. Services with a review flag before the configured era are listed
 * apart, because the badge leaves them out but the archive target does not.
 */
final class ServiceReviewCohortQuery
{
    public function __construct(
        private readonly ServiceReviewDashboardQuery $dashboard,
        private readonly PublicServiceContentEligibility $eligibility,
    ) {}

    /**
     * @return array{
     *     era_public_from: string|null,
     *     pending_emails: list<array{id: int, status: string, received_at: string, church_service_id: int|null}>,
     *     awaiting_segment_runs: list<array{id: int, church_service_id: int|null, reason_code: string|null}>,
     *     flagged_sections: list<int>,
     *     pending_publication_approvals: list<int>,
     *     pending_merges: list<array{church_service_id: int, date: string, parked_structure_merge_source: string|null, pending_proposal_ids: list<int>}>,
     *     services_needing_review: list<int>,
     *     historic_services_needing_review: list<int>
     * }
     */
    public function capture(): array
    {
        $inEra = $this->ids(ChurchService::query()->inCurrentEra()->where('needs_review', true)->orderBy('id')->pluck('id')->all());

        return [
            'era_public_from' => $this->eligibility->publicFrom()?->toDateString(),
            'pending_emails' => $this->pendingEmails(),
            'awaiting_segment_runs' => $this->awaitingSegmentRuns(),
            'flagged_sections' => $this->ids($this->dashboard->reviewCandidateSectionsBaseQuery(includePublicationApprovals: false)->orderBy('id')->pluck('id')->all()),
            'pending_publication_approvals' => $this->ids($this->dashboard->pendingPublicationApprovalsQuery()->orderBy('id')->pluck('id')->all()),
            'pending_merges' => $this->pendingMerges(),
            'services_needing_review' => $inEra,
            'historic_services_needing_review' => $this->ids(ChurchService::query()->where('needs_review', true)
                ->whereNotIn('id', $inEra)->orderBy('id')->pluck('id')->all()),
        ];
    }

    /**
     * The count each attention total should equal, keyed as {@see AdminAttentionCounts::counts()}.
     *
     * @param  array<string, mixed>  $capture
     * @return array<string, int>
     */
    public static function totals(array $capture): array
    {
        return array_map(count(...), array_intersect_key($capture, array_flip([
            'pending_emails', 'awaiting_segment_runs', 'flagged_sections',
            'pending_publication_approvals', 'pending_merges', 'services_needing_review',
        ])));
    }

    /**
     * @return list<array{id: int, status: string, received_at: string, church_service_id: int|null}>
     */
    private function pendingEmails(): array
    {
        return array_values(InboundEmail::query()
            ->whereIn('status', [InboundEmailStatus::Pending->value, InboundEmailStatus::Failed->value])
            ->orderBy('id')
            ->get(['id', 'status', 'received_at', 'processing_metadata'])
            ->map(fn (InboundEmail $email): array => [
                'id' => $email->id,
                'status' => $email->status->value,
                'received_at' => $email->received_at->toIso8601String(),
                'church_service_id' => is_numeric($email->processing_metadata['imported_church_service_id'] ?? null)
                    ? (int) $email->processing_metadata['imported_church_service_id']
                    : null,
            ])->all());
    }

    /**
     * @return list<array{id: int, church_service_id: int|null, reason_code: string|null}>
     */
    private function awaitingSegmentRuns(): array
    {
        return array_values(MediaProcessingLog::query()
            ->offeringSermonSegmentChoice()
            ->orderBy('id')
            ->get(['id', 'church_service_id', 'processing_metadata'])
            ->map(function (MediaProcessingLog $run): array {
                $reasonCode = $run->processing_metadata?->toArray()['manual_review']['reason_code'] ?? null;

                return [
                    'id' => $run->id,
                    'church_service_id' => $run->church_service_id === null ? null : (int) $run->church_service_id,
                    'reason_code' => is_string($reasonCode) ? $reasonCode : null,
                ];
            })->all());
    }

    /**
     * Counted once per service, as the badge counts them, keeping every pending proposal and any
     * older parked structure merge so a retired proposal cannot hide another on the same service.
     *
     * @return list<array{church_service_id: int, date: string, parked_structure_merge_source: string|null, pending_proposal_ids: list<int>}>
     */
    private function pendingMerges(): array
    {
        return array_values($this->dashboard->pendingMergeServicesQuery()
            ->with(['mergeProposals' => fn ($query) => $query->where('status', ChurchServiceProposalStatus::Pending)->orderBy('id')->select(['id', 'church_service_id'])])
            ->orderBy('id')
            ->get(['id', 'date', 'pending_structure_merge_source'])
            ->map(fn (ChurchService $service): array => [
                'church_service_id' => $service->id,
                'date' => $service->date->toDateString(),
                'parked_structure_merge_source' => $service->pending_structure_merge_source,
                'pending_proposal_ids' => array_values($service->mergeProposals->map(fn (ChurchServiceMergeProposal $proposal): int => $proposal->id)->all()),
            ])->all());
    }

    /**
     * @param  array<int|string, mixed>  $ids
     * @return list<int>
     */
    private function ids(array $ids): array
    {
        return array_values(array_map(fn (mixed $id): int => (int) $id, $ids));
    }
}
