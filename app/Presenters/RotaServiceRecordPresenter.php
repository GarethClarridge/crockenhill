<?php

declare(strict_types=1);

namespace App\Presenters;

use App\Data\RotaServiceRecord;
use App\Enums\ChurchServiceItemSource;
use App\Enums\ChurchServiceSource;
use App\Enums\SermonService;
use App\Models\ChurchService;
use App\Models\ChurchServiceItem;
use App\Models\ChurchServiceSourceRecord;
use App\Models\Sermon;
use App\Queries\ChurchServiceProcessingRunQuery;
use App\Queries\ChurchServiceRollupQuery;
use App\Queries\ReviewInboxQuery;
use App\Queries\ServiceRecordingsQuery;

/**
 * What the site holds for the morning or evening service on one date (#1602), for admins. It only
 * reads: a service nobody has made a record of still has none afterwards.
 */
class RotaServiceRecordPresenter
{
    public function __construct(
        private readonly ReviewInboxQuery $inbox,
        private readonly ServiceRecordingsQuery $recordings,
        private readonly ChurchServiceProcessingRunQuery $runs,
        private readonly ChurchServiceRollupQuery $rollup,
        private readonly PlannedServicePresenter $planned,
    ) {}

    /** @param  string  $date  Y-m-d. Only one service can be recorded for each date and time of day */
    public function present(string $date, SermonService $time): RotaServiceRecord
    {
        $recorded = ChurchService::query()->with('items')->whereDate('date', $date)->where('service', $time)->first();
        // The queries below need a date and a time of day, so without a record they get one that is never saved.
        $service = $recorded ?? new ChurchService(['date' => $date, 'service' => $time]);

        $orderSources = $this->orderSources($service);
        $runs = $this->runs->forService($service);
        $primaryRunId = $this->rollup->rollupFor($service, $runs)['primary_run_id'];

        return new RotaServiceRecord(
            service: $recorded,
            orderSources: $orderSources,
            orderToCheck: $orderSources === [] && ($this->hasUncheckedOrder($service) || $this->inbox->emailIdsFor($service) !== []),
            uploads: count($this->recordings->forService($service)),
            sermons: Sermon::query()
                ->whereDate('date', $date)
                ->where('service', $time)
                ->orderBy('id')
                ->get(['id', 'slug', 'title', 'recording_availability'])
                ->reject(fn (Sermon $sermon): bool => $sermon->hasNoRecording())
                ->values()
                ->toBase(),
            recorded: array_values(array_filter(
                $this->planned->rows($service, $runs->firstWhere('id', $primaryRunId)),
                static fn (array $row): bool => $row['recorded'] !== null,
            )),
        );
    }

    /**
     * Where the order came from, leaving out anything only heard in a recording. An old item that does
     * not say came from whatever made the service.
     *
     * @return list<ChurchServiceItemSource>
     */
    private function orderSources(ChurchService $service): array
    {
        $found = $service->items->flatMap(
            fn (ChurchServiceItem $item): array => $item->provenanceSources() ?: array_filter([ChurchServiceItemSource::tryFrom((string) $service->source)]),
        );

        return array_values(array_filter(
            ChurchServiceItemSource::cases(),
            static fn (ChurchServiceItemSource $source): bool => ! $source->isDetected() && $found->contains($source),
        ));
    }

    /** An order the service holds as evidence, though none of it is in the service's own list yet. */
    private function hasUncheckedOrder(ChurchService $service): bool
    {
        return $service->exists && $service->sourceRecords()
            ->where('source', '!=', ChurchServiceSource::Livestream)
            ->whereDoesntHave('supersededBy')
            ->whereHas('assertions')
            ->get()
            ->contains(fn (ChurchServiceSourceRecord $record): bool => ! $record->isWithdrawal());
    }
}
