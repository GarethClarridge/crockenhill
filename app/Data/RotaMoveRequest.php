<?php

declare(strict_types=1);

namespace App\Data;

use App\Enums\RotaMaterial;
use App\Enums\RotaMoveCause;
use App\Enums\SermonService;
use App\Exceptions\RotaEntryChangedElsewhere;
use App\Models\RotaSeries;
use App\Models\RotaSeriesItem;
use App\Models\RotaServicePlan;
use App\Queries\RecordedRotaDates;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Collection as SupportCollection;

/**
 * What an admin asked for: an edit to one service with what to do about any series it affects, or dates
 * for the items of a series that have none.
 */
final readonly class RotaMoveRequest
{
    /**
     * @param  int|null  $planId  The edited service, or null to give dates
     * @param  int  $openedVersion  The version of it that the edit was made from
     * @param  array<string, mixed>  $edit  As the plan stores it
     * @param  int|null  $seriesId  The series to give dates to
     * @param  array<string, string>  $choices  By {@see RotaMaterial}. The usual one is used where there is none
     * @param  array<string, bool>  $withSpeakers  By {@see RotaMaterial}
     */
    public function __construct(
        public ?int $planId,
        public int $openedVersion,
        public array $edit,
        public ?int $seriesId = null,
        public array $choices = [],
        public array $withSpeakers = [],
    ) {}

    /** @throws RotaEntryChangedElsewhere When the service was changed after the edit was begun */
    public function preview(): RotaMove
    {
        $service = $this->service();

        return $this->on($service === null ? new Collection : RotaSeriesRequest::comingPlans($service));
    }

    /**
     * The same from plans already read, such as the locked ones a save must use.
     *
     * @param  Collection<int, RotaServicePlan>  $plans  With what {@see RotaSeriesRequest::with()} lists
     *
     * @throws RotaEntryChangedElsewhere
     */
    public function on(Collection $plans): RotaMove
    {
        $service = $this->service();
        $recorded = $service === null ? [] : app(RecordedRotaDates::class)->for($service);

        if ($this->planId === null) {
            $services = new RotaMoveServices($plans, $recorded);
            $series = $this->series()->find($this->seriesId);

            return new RotaMove($services, $series === null ? [] : [$this->work($series, RotaMoveCause::Waiting, $services)]);
        }

        $saved = $plans->firstWhere('id', $this->planId);

        // A service that has passed, or was recorded, moves nothing: its edit is saved as any other.
        if ($saved === null || in_array(RotaMoveServices::dateOf($saved), $recorded, true)) {
            return new RotaMove(new RotaMoveServices($plans, $recorded), []);
        }

        if ($saved->version !== $this->openedVersion) {
            throw new RotaEntryChangedElsewhere;
        }

        $edited = (clone $saved)->unsetRelations()->fill($this->edit)->setRelation('sunday', $saved->sunday)->load(['preacher', 'childrensTalkProfile']);
        $services = new RotaMoveServices($plans, $recorded, $edited);
        $moves = [];

        foreach (RotaMaterial::cases() as $material) {
            if (in_array($edited->service, $material->services(), true)) {
                $moves[] = $this->affected($material, $saved, $edited, $services);
            }
        }

        return new RotaMove($services, array_values(array_filter($moves)), $this->edit);
    }

    private function affected(RotaMaterial $material, RotaServicePlan $saved, RotaServicePlan $edited, RotaMoveServices $services): ?RotaSeriesMove
    {
        $item = $saved->seriesItem($material);

        if ($item !== null) {
            $cause = match (true) {
                ! $item->stillOn($saved, $edited), $saved->whyWithout($material) === null && $edited->whyWithout($material) !== null => RotaMoveCause::Displaced,
                $item->mayBeReplaced($saved, $edited) => RotaMoveCause::Reworded,
                default => null,
            };
            $was = $saved->material($material)['passage'];
            $is = $edited->material($material)['passage'];

            // Most edits touch neither, so the series is not read for them.
            if ($cause === null && ($was === $is || $edited->whyWithout($material) !== null)) {
                return null;
            }

            $series = $this->series()->findOrFail($item->rota_series_id);

            if ($cause !== null) {
                return $this->work($series, $cause, $services, $series->items->find($item->id));
            }

            $check = RotaPassageCheck::of($series, $item, $was, $is, $services);

            return $check === null ? null : $this->work($series, $check->cause(), $services, check: $check);
        }

        $wasFree = $saved->whyWithout($material) === null && array_filter($saved->material($material)) === [];
        $isFree = $edited->whyWithout($material) === null && array_filter($edited->material($material)) === [];

        return $wasFree || ! $isFree ? null : $this->bringsForward($material, $edited, $services);
    }

    /** The series that a service with room again belongs to: the one before it if that goes on, or else the next one. */
    private function bringsForward(RotaMaterial $material, RotaServicePlan $freed, RotaMoveServices $services): ?RotaSeriesMove
    {
        $date = RotaMoveServices::dateOf($freed);
        $all = $this->series()->where('material', $material)->where('service', $freed->service)->orderBy('id')->get()
            ->filter(static fn (RotaSeries $series): bool => $services->hasRoom($freed, $series));
        $dates = static fn (RotaSeries $series): SupportCollection => $series->items->map(static fn (RotaSeriesItem $item): ?string => $item->plan === null ? null : RotaMoveServices::dateOf($item->plan))->filter();
        $before = $all->sortByDesc(static fn (RotaSeries $series): string => $dates($series)->filter(static fn (string $on): bool => $on < $date)->max() ?? '')
            ->first(static fn (RotaSeries $series): bool => $dates($series)->contains(static fn (string $on): bool => $on < $date));
        $next = $all->sortBy(static fn (RotaSeries $series): string => $dates($series)->filter(static fn (string $on): bool => $on > $date)->min() ?? '9999')
            ->first(static fn (RotaSeries $series): bool => $dates($series)->contains(static fn (string $on): bool => $on > $date));

        foreach (array_filter([$before, $next]) as $series) {
            // Asked about only when bringing it forward would do something, whatever has been chosen.
            if (RotaSeriesMove::work($series, RotaMoveCause::Freed, RotaMoveCause::Freed->choices()[0], false, $services)->items !== []) {
                return $this->work($series, RotaMoveCause::Freed, $services);
            }
        }

        return null;
    }

    private function work(RotaSeries $series, RotaMoveCause $cause, RotaMoveServices $services, ?RotaSeriesItem $item = null, ?RotaPassageCheck $check = null): RotaSeriesMove
    {
        $material = $series->material->value;

        return RotaSeriesMove::work($series, $cause, $cause->choice($this->choices[$material] ?? null), $this->withSpeakers[$material] ?? false, $services, $item, $check);
    }

    /** @return Builder<RotaSeries> */
    private function series(): Builder
    {
        return RotaSeries::query()->with('items.plan.sunday');
    }

    private function service(): ?SermonService
    {
        return $this->planId === null
            ? RotaSeries::query()->find($this->seriesId)?->service
            : RotaServicePlan::query()->find($this->planId)?->service;
    }
}
