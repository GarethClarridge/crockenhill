<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\ChurchServiceSource;
use App\Models\ChurchService;
use App\Models\ChurchServiceSourceRecord;
use App\Models\MediaProcessingLog;
use App\Services\ChurchService\SourceAdapters\LivestreamSourceAdapter;
use Illuminate\Support\Collection;
use RuntimeException;

/**
 * Withdraw a retired run's livestream evidence from a church service once another run replaces it.
 *
 * Retirement withdraws a run's result, yet its source records stayed active, so the service went on
 * projecting the union of every run it ever had: 1130 kept a retired run's "Divine Reversals" beside
 * the latest run's "But God: Divine Reversals", and register G19 finalised such unions on 18 of 19
 * canary services (2026-12-02). Each active revision the retired run wrote is succeeded by an empty one
 * under the same source key, so ordinary lineage pruning drops it here and on any database a bundle
 * reaches, and the service is re-projected (or, once reviewed, a proposal staged) without it.
 *
 * Only once another run's evidence stands: until the replacement arrives, the retired run's items are
 * all the service has, and a weekly run retired into a round keeps its service as it keeps its
 * published sermon. Retirement withdraws on a service already replaced; the replacing run's projection
 * withdraws on one that was not ({@see self::forService()}).
 *
 * Idempotent: a key whose active revision is already a withdrawal is left alone.
 */
class WithdrawRetiredRunEvidence
{
    public function __construct(
        private readonly IngestChurchServiceSourceRevision $ingest,
        private readonly LivestreamSourceAdapter $adapter,
    ) {}

    /** @return int The number of source keys withdrawn. */
    public function execute(MediaProcessingLog $run): int
    {
        if ($run->retirementRecord() === null) {
            throw new RuntimeException("Run [{$run->processing_id}] is not retired, so its evidence stands.");
        }

        $prefix = strtolower($run->processing_id).'|';
        $serviceIds = ChurchServiceSourceRecord::query()
            ->where('source', ChurchServiceSource::Livestream)
            ->where('source_key', 'like', str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $prefix).'%')
            ->distinct()
            ->pluck('church_service_id');
        $withdrawn = 0;

        foreach (ChurchService::query()->whereIn('id', $serviceIds)->orderBy('id')->get() as $service) {
            $withdrawn += $this->withdraw($service, fn (MediaProcessingLog $owner): bool => $owner->is($run));
        }

        return $withdrawn;
    }

    /** Withdraw every retired run's standing evidence on this service, if a live run's stands too. */
    public function forService(ChurchService $service): int
    {
        return $this->withdraw($service, static fn (MediaProcessingLog $owner): bool => $owner->retirementRecord() !== null);
    }

    /** @param  callable(MediaProcessingLog): bool  $withdraws */
    private function withdraw(ChurchService $service, callable $withdraws): int
    {
        $standing = $this->standingLeaves($service);
        $retired = $standing->filter(fn (array $leaf): bool => $leaf['run'] instanceof MediaProcessingLog
            && $leaf['run']->retirementRecord() !== null && $withdraws($leaf['run']));
        $replaced = $standing->contains(fn (array $leaf): bool => $leaf['run']?->retirementRecord() === null);

        if ($retired->isEmpty() || ! $replaced) {
            return 0;
        }

        foreach ($retired as $leaf) {
            /** @var MediaProcessingLog $run */
            $run = $leaf['run'];
            $this->ingest->execute($service->fresh() ?? $service, $this->adapter->withdrawal($run, $leaf['record']->source_key));
        }

        return $retired->count();
    }

    /**
     * The service's active livestream revisions that still assert something, each with the run that
     * wrote it (null when this database has no such run, which is then evidence that stands).
     *
     * @return Collection<int, array{record: ChurchServiceSourceRecord, run: MediaProcessingLog|null}>
     */
    private function standingLeaves(ChurchService $service): Collection
    {
        $records = ChurchServiceSourceRecord::query()
            ->withCount('assertions')
            ->where('church_service_id', $service->id)
            ->where('source', ChurchServiceSource::Livestream)
            ->get();
        $superseded = $records->pluck('supersedes_id')->filter()->flip();
        $leaves = $records
            ->reject(fn (ChurchServiceSourceRecord $record): bool => $superseded->has($record->id)
                || $record->isWithdrawal()
                || (int) $record->getAttribute('assertions_count') === 0)
            ->values();
        $runs = MediaProcessingLog::query()
            ->whereIn('processing_id', $leaves->map(fn (ChurchServiceSourceRecord $record): string => (string) strtok((string) $record->source_key, '|'))->all())
            ->get()
            ->keyBy(fn (MediaProcessingLog $run): string => strtolower($run->processing_id));

        return $leaves->map(fn (ChurchServiceSourceRecord $record): array => [
            'record' => $record,
            'run' => $runs->get(strtolower((string) strtok((string) $record->source_key, '|'))),
        ]);
    }
}
