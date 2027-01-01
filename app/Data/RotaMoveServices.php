<?php

declare(strict_types=1);

namespace App\Data;

use App\Enums\RotaMaterial;
use App\Models\RotaSeries;
use App\Models\RotaServicePlan;
use Illuminate\Database\Eloquent\Collection;

/** The coming services a series can move among: as saved, and with the edit that is about to be saved to one of them. */
final readonly class RotaMoveServices
{
    /** @var Collection<int, RotaServicePlan> By ID, in date order */
    public Collection $plans;

    /**
     * @param  Collection<int, RotaServicePlan>  $plans  Coming plans for one service, with what {@see RotaSeriesRequest::with()} lists
     * @param  list<string>  $recorded  Dates already recorded, as Y-m-d
     * @param  RotaServicePlan|null  $edited  One of them as somebody has edited it, not saved
     */
    public function __construct(Collection $plans, public array $recorded, public ?RotaServicePlan $edited = null)
    {
        $this->plans = $plans->sortBy(self::dateOf(...))->keyBy('id');
    }

    public static function dateOf(RotaServicePlan $plan): string
    {
        return $plan->sunday->date->toDateString();
    }

    /** The service as it would be saved, before any series moves. */
    public function current(RotaServicePlan $plan): RotaServicePlan
    {
        return $this->edited?->id === $plan->id ? $this->edited : $plan;
    }

    public function isEdited(RotaServicePlan $plan): bool
    {
        return $this->edited?->id === $plan->id;
    }

    /** Why nothing may move to or from a service, or null when it may. */
    public function whyFixed(RotaServicePlan $plan, RotaMaterial $material): ?string
    {
        return in_array(self::dateOf($plan), $this->recorded, true) ? 'Already recorded' : $this->current($plan)->whyWithout($material);
    }

    /** Whether a service has room for an item of the series. */
    public function hasRoom(RotaServicePlan $plan, RotaSeries $series): bool
    {
        return $this->whyFixed($plan, $series->material) === null
            && ! in_array(self::dateOf($plan), $series->skipped_dates, true)
            && array_filter($this->current($plan)->material($series->material)) === [];
    }
}
