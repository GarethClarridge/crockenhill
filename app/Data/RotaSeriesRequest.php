<?php

declare(strict_types=1);

namespace App\Data;

use App\Enums\RotaMaterial;
use App\Enums\SermonService;
use App\Models\RotaSeriesItem;
use App\Models\RotaServicePlan;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;

/** A series as an admin asked for it: new items from a first Sunday, or talks or sermons already on the rota. */
final readonly class RotaSeriesRequest
{
    /**
     * @param  CarbonImmutable  $firstSunday  Not used when linking
     * @param  list<RotaSeriesItem>  $items  New items in order, not saved. Empty when linking
     * @param  list<string>  $leftOut  Sundays to pass over, as Y-m-d
     * @param  list<int>|null  $linkedPlanIds  The services to link, or null for new items
     */
    public function __construct(
        public RotaMaterial $material,
        public SermonService $service,
        public string $name,
        public CarbonImmutable $firstSunday,
        public array $items = [],
        public array $leftOut = [],
        public ?array $linkedPlanIds = null,
    ) {}

    public function schedule(): RotaSeriesSchedule
    {
        return $this->scheduleOn(self::comingPlans($this->service));
    }

    /**
     * The same from plans already read, such as the locked ones a save must use.
     *
     * @param  Collection<int, RotaServicePlan>  $plans
     */
    public function scheduleOn(Collection $plans): RotaSeriesSchedule
    {
        if ($this->linkedPlanIds !== null) {
            return RotaSeriesSchedule::linking($this->material, $this->name, $plans
                ->whereIn('id', $this->linkedPlanIds)
                ->filter(fn (RotaServicePlan $plan): bool => RotaSeriesSchedule::canJoin($plan, $this->material)));
        }

        // The form may have been open since before its first Sunday.
        $from = $this->firstSunday;

        while ($from->lt(RotaDateRange::today())) {
            $from = $from->addWeek();
        }

        return RotaSeriesSchedule::weekly($this->material, $this->name, $plans, $from, $this->items, $this->leftOut);
    }

    /**
     * Every plan for a service from today on, in date order. Nothing past can be part of a new series.
     *
     * @return Collection<int, RotaServicePlan>
     */
    public static function comingPlans(SermonService $service): Collection
    {
        return RotaServicePlan::query()
            ->with(self::with())
            ->where('service', $service)
            ->whereHas('sunday', fn ($query) => $query->where('date', '>=', RotaDateRange::today()->toDateString()))
            ->get()
            ->sortBy(static fn (RotaServicePlan $plan): string => $plan->sunday->date->toDateString())
            ->values();
    }

    /** @return list<string> What a schedule reads from each plan */
    public static function with(): array
    {
        return ['sunday', 'preacher', 'childrensTalkProfile', 'seriesItems'];
    }
}
