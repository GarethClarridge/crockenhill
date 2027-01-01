<?php

declare(strict_types=1);

namespace App\Data;

use App\Enums\RotaMaterial;
use App\Models\RotaSeries;
use App\Models\RotaSeriesItem;
use App\Models\RotaServicePlan;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Which Sunday each item of a series goes on, worked out from the rota as it is and never saved.
 *
 * The preview shows it, and the save works it out again from locked rows. Both must agree, which
 * {@see $signature} checks.
 */
final readonly class RotaSeriesSchedule
{
    public string $signature;

    /**
     * @param  list<RotaSeriesDate>  $dates  From the first Sunday to the last one used
     * @param  list<RotaSeriesItem>  $waiting  Items the rota has no Sunday for
     */
    private function __construct(public RotaMaterial $material, public array $dates, public array $waiting, string $series)
    {
        $this->signature = hash('sha256', json_encode([
            $material,
            $series,
            array_map(static fn (RotaSeriesDate $date): array => [
                $date->date->toDateString(), $date->plan?->id, $date->plan?->version, $date->plan?->sunday->notes, $date->reason, ...self::itemValues($date->item),
            ], $dates),
            array_map(self::itemValues(...), $waiting),
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * One item a week, in order. A Sunday is passed over when somebody left it out, it is not on the
     * rota, the service or talk is off, or anything at all is planned there already. It never goes
     * past the last Sunday on the rota.
     *
     * @param  Collection<int, RotaServicePlan>  $plans  Coming plans for one service, with their Sundays
     * @param  list<RotaSeriesItem>  $items
     * @param  list<string>  $leftOut  Y-m-d
     */
    public static function weekly(RotaMaterial $material, string $series, Collection $plans, CarbonImmutable $from, array $items, array $leftOut): self
    {
        $byDate = $plans->keyBy(static fn (RotaServicePlan $plan): string => $plan->sunday->date->toDateString());
        $last = (string) $byDate->keys()->max();
        $dates = [];

        for ($date = $from; $items !== [] && $date->toDateString() <= $last; $date = $date->addWeek()) {
            $plan = $byDate->get($date->toDateString());
            $isLeftOut = in_array($date->toDateString(), $leftOut, true);
            $reason = match (true) {
                $isLeftOut => 'Left out by you',
                $plan === null => 'Not on the rota yet',
                default => $plan->whyWithout($material) ?? self::alreadyPlanned($plan, $material),
            };
            $dates[] = new RotaSeriesDate($date, $plan, $reason === null ? array_shift($items) : null, $reason, $isLeftOut);
        }

        return new self($material, $dates, $items, $series);
    }

    /**
     * The talks or sermons already on these services, in date order, as a series.
     *
     * @param  Collection<int, RotaServicePlan>  $plans  Those {@see canJoin()} allows
     */
    public static function linking(RotaMaterial $material, string $series, Collection $plans): self
    {
        $dates = $plans->sortBy(static fn (RotaServicePlan $plan): string => $plan->sunday->date->toDateString())->values()
            ->map(static fn (RotaServicePlan $plan, int $index): RotaSeriesDate => new RotaSeriesDate(
                CarbonImmutable::parse($plan->sunday->date->toDateString(), 'UTC'),
                $plan,
                new RotaSeriesItem([
                    'material' => $material,
                    'position' => $index + 1,
                    'title' => $plan->material($material)['title'],
                    'passage' => $plan->material($material)['passage'],
                ]),
            ));

        return new self($material, array_values($dates->all()), [], $series);
    }

    /** Whether a service has a talk or sermon with words to it, that is not in a series yet. */
    public static function canJoin(RotaServicePlan $plan, RotaMaterial $material): bool
    {
        $words = $plan->material($material);

        return $plan->whyWithout($material) === null
            && ($words['title'] !== null || $words['passage'] !== null)
            && $plan->seriesItem($material) === null;
    }

    /** @return list<RotaSeriesItem> Every item in order, with a date or not */
    public function items(): array
    {
        return [...array_values(array_filter(array_map(static fn (RotaSeriesDate $date): ?RotaSeriesItem => $date->item, $this->dates))), ...$this->waiting];
    }

    /** @return list<string> The Sundays somebody left out that made a difference, as Y-m-d */
    public function leftOut(): array
    {
        return array_values(array_map(
            static fn (RotaSeriesDate $date): string => $date->date->toDateString(),
            array_filter($this->dates, static fn (RotaSeriesDate $date): bool => $date->leftOut),
        ));
    }

    /**
     * The changes that put a saved series on these dates. Only the talk or sermon's own fields
     * change. A service that already has the item's words keeps them as they are, and gets the
     * series name if it has none.
     */
    public function batch(RotaSeries $series): RotaBatch
    {
        $plans = [];
        $planIdByPosition = [];

        foreach ($this->dates as $date) {
            if ($date->item !== null && $date->plan !== null) {
                $planIdByPosition[$date->item->position] = $date->plan->id;
                $plans[$date->plan->id] = $this->material->planAttributes(
                    $date->plan->material($this->material)['series'] ?? $series->name,
                    $date->item->title,
                    $date->item->passage,
                );
            }
        }

        $items = [];

        foreach ($series->items as $item) {
            if (isset($planIdByPosition[$item->position])) {
                $items[$item->id] = ['rota_service_plan_id' => $planIdByPosition[$item->position], 'title' => null, 'passage' => null];
            }
        }

        return new RotaBatch($this->signature, $plans, $items);
    }

    private static function alreadyPlanned(RotaServicePlan $plan, RotaMaterial $material): ?string
    {
        $words = implode(' · ', array_filter($plan->material($material)));

        return $words === '' ? null : "Already has “{$words}”";
    }

    /** @return array{int|null, string|null, string|null} */
    private static function itemValues(?RotaSeriesItem $item): array
    {
        return [$item?->position, $item?->title, $item?->passage];
    }
}
