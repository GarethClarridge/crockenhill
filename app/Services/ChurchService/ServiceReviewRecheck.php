<?php

declare(strict_types=1);

namespace App\Services\ChurchService;

use App\Enums\ChurchServiceProposalStatus;
use App\Models\ChurchService;
use App\Models\ChurchServiceMergeProposal;
use App\Models\ServiceSection;

/**
 * What still keeps a service flagged for review once some of its merge proposals are settled.
 *
 * Staging a proposal flags the service as `projection_requires_review`. Settling the proposal used
 * to leave that flag set, or clear it outright, whatever else the service was waiting on. A service
 * flag is one person's question only while a reason for it stands, so it is recomputed from every
 * independent reason: another pending proposal, a legacy structure merge, a flagged section, a
 * recorded review reason, the import confidence band (plan slice 3, 2026-12-10).
 *
 * The projection owns two reasons: its own staging reason, and the reason the removed item sync
 * gave when a run's items disagreed with the rows (removed 2026-12-10). Both ask whether the
 * evidence disagrees with what the service holds, so a clean automatic projection answers both.
 */
class ServiceReviewRecheck
{
    public const PROJECTION_REASON = 'projection_requires_review';

    /** Written only by the removed item sync; still stored on services it flagged. */
    public const OLD_SYNC_CONFLICT_REASON = 'Incoming service data conflicted with existing items.';

    /** @var list<string> */
    public const PROJECTION_OWNED_REASONS = [self::PROJECTION_REASON, self::OLD_SYNC_CONFLICT_REASON];

    public function __construct(private readonly ChurchServiceReviewSynchronizer $synchronizer) {}

    /**
     * The reasons that would keep the service flagged with the given proposals settled. Read-only.
     *
     * @param  list<int>  $settledProposalIds
     * @return list<string>
     */
    public function remainingReasons(ChurchService $churchService, array $settledProposalIds = []): array
    {
        $reasons = [];

        $pending = ChurchServiceMergeProposal::query()
            ->whereBelongsTo($churchService)
            ->where('status', ChurchServiceProposalStatus::Pending)
            ->whereNotIn('id', $settledProposalIds)
            ->orderBy('id')
            ->get(['id', 'conflicts']);

        foreach ($pending as $proposal) {
            $kinds = array_values(array_unique(array_map(
                static fn (array $conflict): string => (string) ($conflict['kind'] ?? 'unknown'),
                $proposal->conflicts,
            )));
            $reasons[] = sprintf('pending proposal #%d (%s)', $proposal->id, $kinds === [] ? 'no conflicts' : implode(', ', $kinds));
        }

        if (filled($churchService->pending_structure_merge_source)) {
            $reasons[] = 'pending structure merge';
        }

        $flagged = ServiceSection::query()->forService($churchService)->notSuperseded()->where('needs_manual_review', true)->count();
        if ($flagged > 0) {
            $reasons[] = sprintf('%d %s flagged for review', $flagged, $flagged === 1 ? 'section' : 'sections');
        }

        if (filled($churchService->review_reason) && ! self::isProjectionOwned($churchService->review_reason)) {
            $reasons[] = 'review reason: '.$churchService->review_reason;
        }

        if ($this->synchronizer->hasImportReviewSignal($churchService, $churchService->import_metadata?->toArray() ?? [])) {
            $reasons[] = 'import confidence asks for review';
        }

        return $reasons;
    }

    /**
     * Recompute the flag after proposals were settled. The projection reason is withdrawn only when
     * no proposal or structure merge still waits; every other reason keeps the service flagged.
     * Returns whether the service is still flagged.
     */
    public function afterProposalsSettled(ChurchService $churchService): bool
    {
        $churchService->refresh();

        $stillWaiting = filled($churchService->pending_structure_merge_source)
            || $churchService->mergeProposals()->where('status', ChurchServiceProposalStatus::Pending)->exists();

        if ($stillWaiting || ! self::isProjectionOwned($churchService->review_reason)) {
            return (bool) $churchService->needs_review;
        }

        $churchService->forceFill(['review_reason' => null])->saveQuietly();
        $this->synchronizer->reconcileServiceReview($churchService);

        return (bool) $churchService->refresh()->needs_review;
    }

    /** Whether a clean automatic projection answers this review reason. */
    public static function isProjectionOwned(?string $reviewReason): bool
    {
        return in_array($reviewReason, self::PROJECTION_OWNED_REASONS, true);
    }
}
