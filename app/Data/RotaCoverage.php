<?php

declare(strict_types=1);

namespace App\Data;

use App\Models\RotaServicePlan;
use App\Models\RotaSunday;
use Illuminate\Support\Collection;

/**
 * How well staffed the coming services in part of the rota are.
 *
 * A service with no plan counts as missing, never as covered, so only `isCovered()` is good news.
 */
final readonly class RotaCoverage
{
    /**
     * @param  int  $held  Planned services due to be held here
     * @param  int  $withGaps  Those of them that still need somebody
     * @param  int  $missing  Services that are not on the rota at all
     */
    public function __construct(public int $held, public int $withGaps, public int $missing) {}

    /**
     * @param  Collection<int, RotaSunday>  $sundays  Any Sundays, with their service plans; those before `$from` are ignored
     * @param  list<string>  $dates  Every Sunday that should be there, as Y-m-d
     * @param  string  $from  The first date that counts, as Y-m-d
     */
    public static function of(Collection $sundays, array $dates, string $from): self
    {
        $coming = $sundays->filter(fn (RotaSunday $sunday): bool => $sunday->date->toDateString() >= $from);
        $byDate = $coming->keyBy(fn (RotaSunday $sunday): string => $sunday->date->toDateString());
        $plans = $coming->flatMap(fn (RotaSunday $sunday) => $sunday->servicePlans);
        $missing = 0;

        foreach (array_filter($dates, static fn (string $date): bool => $date >= $from) as $date) {
            foreach (RotaServicePlan::SERVICES as $service) {
                $missing += $byDate->get($date)?->planFor($service) === null ? 1 : 0;
            }
        }

        return new self(
            held: $plans->reject(fn (RotaServicePlan $plan): bool => $plan->not_held_here)->count(),
            withGaps: $plans->filter(fn (RotaServicePlan $plan): bool => $plan->hasGap())->count(),
            missing: $missing,
        );
    }

    /** Whether every coming service is on the rota, and at least one is held here, with nobody still to find. */
    public function isCovered(): bool
    {
        return $this->held > 0 && $this->withGaps === 0 && $this->missing === 0;
    }
}
