<?php

declare(strict_types=1);

namespace App\Data;

use App\Enums\RotaMoveCause;
use App\Enums\RotaMoveChoice;
use App\Models\RotaSeries;
use App\Models\RotaSeriesItem;
use App\Models\RotaServicePlan;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * What a choice does to one series, worked out from the rows and never saved (#1604).
 *
 * Items keep their order and only ever go to a service of the same kind that has room. One-offs, other
 * series, slots that are off, services held elsewhere, recorded services and Sundays left out of the
 * series on purpose stay as they are. A move stops as soon as a free Sunday takes it up. Nothing goes
 * past the end of the rota: whatever has no Sunday left waits in the series.
 */
final readonly class RotaSeriesMove
{
    /**
     * @param  RotaSeriesItem|null  $item  The one the service no longer has
     * @param  string|null  $label  What that one says
     * @param  list<RotaMoveDate>  $dates  From the first Sunday that changes to the last
     * @param  list<string>  $waiting  What would have no date
     * @param  list<string>  $speakersMoving  Each speaker who would change date, and to when
     * @param  bool  $hasSpeakers  Whether somebody gives any of what moves
     * @param  list<string>  $problems  Why the speakers can't move too
     * @param  array<int, array<string, mixed>>  $plans  New values by service plan ID
     * @param  array<int, array<string, mixed>>  $items  New values by series item ID
     * @param  RotaPassageCheck|null  $check  What a new passage does to the sermons beside it, when that is the cause
     */
    private function __construct(
        public RotaSeries $series,
        public RotaMoveCause $cause,
        public RotaMoveChoice $choice,
        public bool $withSpeakers,
        public ?RotaSeriesItem $item,
        public ?string $label,
        public array $dates,
        public array $waiting,
        public array $speakersMoving,
        public bool $hasSpeakers,
        public array $problems,
        public array $plans,
        public array $items,
        public ?RotaPassageCheck $check,
    ) {}

    /**
     * @param  RotaSeries  $series  With its items, their services and their Sundays
     * @param  RotaSeriesItem|null  $item  The one the edited service no longer has
     * @param  RotaPassageCheck|null  $check  What the edited service's new passage does to the others
     */
    public static function work(RotaSeries $series, RotaMoveCause $cause, RotaMoveChoice $choice, bool $withSpeakers, RotaMoveServices $services, ?RotaSeriesItem $item = null, ?RotaPassageCheck $check = null): self
    {
        $material = $series->material;
        $edited = $services->edited;
        $saved = $edited === null ? null : $services->plans->get($edited->id);
        $restarted = in_array($choice, [RotaMoveChoice::MarkCovered, RotaMoveChoice::StartNext], true) ? $check?->next : null;
        $newPassage = ['passage' => $check?->nextPassage];
        $words = $series->items->mapWithKeys(static fn (RotaSeriesItem $one): array => [$one->id => [...$one->allWords(), ...($one->id === $restarted?->id ? $newPassage : [])]])->all();
        // Whether the service has words of its own now, rather than none or still the item's.
        $isReplaced = $item !== null && $edited !== null && $saved !== null && (! $item->stillOn($saved, $edited) || $item->mayBeReplaced($saved, $edited));

        if ($item !== null && $edited !== null && ! $isReplaced) {
            $words[$item->id] = $edited->material($material);
        }

        $covered = $check !== null && $choice === RotaMoveChoice::MarkCovered ? array_map(static fn (RotaSeriesItem $one): int => $one->id, $check->covered) : [];
        $seats = self::seats($series, $services, $item);
        $was = $series->items->mapWithKeys(static fn (RotaSeriesItem $one): array => [$one->id => $one->rota_service_plan_id])->all();
        $loose = match ($choice) {
            RotaMoveChoice::Leave, RotaMoveChoice::BringForward, RotaMoveChoice::MarkCovered, RotaMoveChoice::StartNext => [],
            RotaMoveChoice::GiveDates => self::withoutAUsableDate($series, $services),
            default => $item === null ? [] : [$item->id],
        };
        $after = match ($choice) {
            RotaMoveChoice::MoveOn => $item === null || $saved === null ? $seats : self::insert($seats, $item->id, RotaMoveServices::dateOf($saved), $services),
            RotaMoveChoice::BringForward => $saved === null ? $seats : self::bringForward($seats, $saved->id, $series, $services),
            RotaMoveChoice::MarkCovered => self::withoutCovered($seats, $covered, $series, $services),
            RotaMoveChoice::GiveDates => self::giveDates($seats, $loose, $series, $services),
            default => $seats,
        };
        $now = [];

        foreach ($was as $id => $planId) {
            $seat = array_search($id, $after, true);
            $now[$id] = match (true) {
                $seat !== false => $seat,
                in_array($id, $loose, true), in_array($id, $seats, true) => null,
                default => $planId,
            };
        }

        $moved = array_keys(array_filter($now, static fn (?int $planId, int $id): bool => $planId !== $was[$id] || in_array($id, $covered, true) || ($choice === RotaMoveChoice::Remove && $id === $item?->id), ARRAY_FILTER_USE_BOTH));
        $items = [];
        $plans = [];

        foreach ($moved as $id) {
            $items[$id] = $now[$id] === null
                ? [...RotaSeriesItem::waitingWith($words[$id]), ...($choice === RotaMoveChoice::Remove || in_array($id, $covered, true) ? ['removed_at' => now()] : [])]
                : ['rota_service_plan_id' => $now[$id], 'series_name' => null, 'title' => null, 'passage' => null];

            // What takes the item's place there is written after this, if anything does. Taken out of the series, its words are left where they are.
            if ($was[$id] !== null && ! ($id === $item?->id && ($isReplaced || $choice === RotaMoveChoice::Remove))) {
                $plans[$was[$id]] = $material->planAttributes(null, null, null);
            }
        }

        foreach ($moved as $id) {
            if ($now[$id] !== null) {
                $plans[$now[$id]] = $material->planAttributes($words[$id]['series'] ?? $series->name, $words[$id]['title'], $words[$id]['passage']);
            }
        }

        if ($restarted !== null && ! in_array($restarted->id, $moved, true)) {
            // On a service, the item itself stays as it is, but is kept with the move so that the series can find and undo it.
            $items[$restarted->id] = $restarted->rota_service_plan_id === null ? $newPassage : [];

            if ($restarted->rota_service_plan_id !== null) {
                $plans[$restarted->rota_service_plan_id] = $newPassage;
            }
        }

        // Whoever was to give one that is covered keeps the date, as there is nothing for them to take elsewhere.
        $speakers = self::moveSpeakers($series, $services, $words, $was, $now, array_values(array_diff($moved, $covered)));
        $canMoveSpeakers = in_array($choice, [RotaMoveChoice::MoveOn, RotaMoveChoice::BringForward, RotaMoveChoice::GiveDates, RotaMoveChoice::MarkCovered], true) && $speakers['named'];
        $withSpeakers = $withSpeakers && $canMoveSpeakers;

        if ($withSpeakers) {
            foreach ($speakers['plans'] as $planId => $speaker) {
                $plans[$planId] = [...$plans[$planId] ?? [], ...array_combine($material->speakerColumns(), $speaker['values'])];
            }
        }

        $waiting = array_filter($now, static fn (?int $planId, int $id): bool => $planId === null && ! in_array($id, $covered, true)
            && ($choice === RotaMoveChoice::GiveDates || ($choice !== RotaMoveChoice::Remove && in_array($id, $moved, true))), ARRAY_FILTER_USE_BOTH);

        return new self(
            $series,
            $cause,
            $choice,
            $withSpeakers,
            $item,
            $item === null ? null : self::label($words[$item->id]),
            self::dates($series, $services, $plans, $withSpeakers ? $speakers['plans'] : []),
            array_map(static fn (int $id): string => self::label($words[$id]), array_keys($waiting)),
            $withSpeakers ? $speakers['moving'] : [],
            $canMoveSpeakers,
            $withSpeakers ? $speakers['problems'] : [],
            $plans,
            $items,
            $check,
        );
    }

    /** How many Sundays have something else afterwards. */
    public function changedServices(): int
    {
        return count(array_filter($this->dates, static fn (RotaMoveDate $date): bool => $date->reason === null));
    }

    /** In plain words, for the history of each service it changes. */
    public function description(): ?string
    {
        $name = '“'.Str::limit($this->series->name, 80).'”';
        $date = $this->dates === [] ? '' : $this->dates[0]->date->format('j F Y');
        $label = '“'.Str::limit((string) $this->label, 80).'”';

        return match ($this->choice) {
            RotaMoveChoice::MoveOn => "Moved the series {$name} on from {$date}",
            RotaMoveChoice::Hold => "Took {$label} off {$date}, to wait in the series {$name}",
            RotaMoveChoice::Remove => "Took {$label} out of the series {$name}",
            RotaMoveChoice::BringForward => "Brought the series {$name} forward to {$date}",
            RotaMoveChoice::GiveDates => "Gave dates to the series {$name}",
            RotaMoveChoice::MarkCovered => 'Marked '.implode(', ', array_map(self::quoted(...), $this->check->covered ?? []))." as covered by {$this->check?->passage} in the series {$name}",
            RotaMoveChoice::StartNext => 'Changed '.self::quoted($this->check?->next)." to {$this->check?->nextPassage} in the series {$name}",
            RotaMoveChoice::Leave => null,
        };
    }

    /** @return list<mixed> Everything the preview shows or relies on, to tell whether any of it has changed */
    public function shown(): array
    {
        return [
            $this->series->id, $this->series->name, $this->cause->name, $this->choice, $this->withSpeakers, $this->waiting, $this->speakersMoving, $this->problems, $this->check?->notices,
            array_map(static fn (array $item): array => array_diff_key($item, ['removed_at' => true]), $this->items),
            $this->plans,
            array_map(static fn (RotaMoveDate $date): array => [
                $date->date->toDateString(), $date->plan?->id, $date->plan?->version, $date->plan?->sunday->notes, $date->before, $date->after, $date->speakerBefore, $date->speakerAfter, $date->reason,
            ], $this->dates),
        ];
    }

    /**
     * The services this series can use, in date order, each with the item it has or null for room.
     *
     * @return array<int, int|null> Item ID by service plan ID
     */
    private static function seats(RotaSeries $series, RotaMoveServices $services, ?RotaSeriesItem $displaced): array
    {
        $itemOn = $series->items->whereNotNull('rota_service_plan_id')->keyBy('rota_service_plan_id');
        $seats = [];

        foreach ($services->plans as $plan) {
            $item = $itemOn->get($plan->id);

            if ($item !== null && $item->id !== $displaced?->id) {
                if ($services->whyFixed($plan, $series->material) === null) {
                    $seats[$plan->id] = $item->id;
                }
            } elseif ($services->hasRoom($plan, $series)) {
                $seats[$plan->id] = null;
            }
        }

        return $seats;
    }

    /** @return list<int> In order, the IDs of items that wait, or that a coming service has no slot for any more */
    private static function withoutAUsableDate(RotaSeries $series, RotaMoveServices $services): array
    {
        return array_values($series->items->filter(static function (RotaSeriesItem $item) use ($series, $services): bool {
            $plan = $services->plans->get($item->rota_service_plan_id ?? 0);

            return $item->rota_service_plan_id === null
                || ($plan !== null && ! in_array(RotaMoveServices::dateOf($plan), $services->recorded, true) && $plan->whyWithout($series->material) !== null);
        })->modelKeys());
    }

    /**
     * Puts an item on the first Sunday after a date that the series can use. Whatever was there goes to
     * the next one, and so on until one had room. The last is left out when none has.
     *
     * @param  array<int, int|null>  $seats
     * @return array<int, int|null>
     */
    private static function insert(array $seats, int $itemId, string $after, RotaMoveServices $services): array
    {
        foreach ($seats as $planId => $sitting) {
            $plan = $services->plans->get($planId);

            if ($plan !== null && RotaMoveServices::dateOf($plan) > $after) {
                $seats[$planId] = $itemId;

                if ($sitting === null) {
                    break;
                }

                $itemId = $sitting;
            }
        }

        return $seats;
    }

    /**
     * Puts the next item on a free Sunday, the one after that on the Sunday this frees, and so on. The
     * last Sunday freed goes to an item that waits, when it is next.
     *
     * @param  array<int, int|null>  $seats
     * @return array<int, int|null>
     */
    private static function bringForward(array $seats, int $free, RotaSeries $series, RotaMoveServices $services): array
    {
        $plan = $services->plans->get($free);

        while ($plan !== null) {
            $date = RotaMoveServices::dateOf($plan);
            $later = array_filter($seats, static fn (?int $itemId, int $planId): bool => $itemId !== null && self::dateOn($services, $planId) > $date, ARRAY_FILTER_USE_BOTH);
            $next = $later === [] ? null : $series->items->find(reset($later));
            // Only what comes before this Sunday counts: one held later, say on a switched-off slot, passes nothing over.
            $reached = $series->items->filter(static function (RotaSeriesItem $item) use ($date, $seats, $services): bool {
                $on = self::placedOn($item, $seats, $services);

                return $on !== null && $on < $date;
            })->max('position') ?? 0;
            $due = $series->items->first(static fn (RotaSeriesItem $item): bool => $item->rota_service_plan_id === null
                && ! in_array($item->id, $seats, true) && $item->position > $reached && ($next === null || $item->position < $next->position));

            if ($due !== null || $next === null) {
                $seats[$plan->id] = $due?->id;

                break;
            }

            $freed = array_key_first($later);
            $seats[$plan->id] = $next->id;
            $seats[$freed] = null;
            $plan = $services->plans->get($freed);
        }

        return $seats;
    }

    /**
     * Frees the Sundays of items that are covered, and fills each in turn from those that come after.
     *
     * @param  array<int, int|null>  $seats
     * @param  list<int>  $covered  Item IDs
     * @return array<int, int|null>
     */
    private static function withoutCovered(array $seats, array $covered, RotaSeries $series, RotaMoveServices $services): array
    {
        $freed = array_keys(array_filter($seats, static fn (?int $itemId): bool => in_array($itemId, $covered, true)));
        $seats = array_replace($seats, array_fill_keys($freed, null));
        $rest = (clone $series)->setRelation('items', $series->items->except($covered));

        foreach ($freed as $planId) {
            $seats = self::bringForward($seats, $planId, $rest, $services);
        }

        return $seats;
    }

    /**
     * Puts each item after the last one it follows in the series.
     *
     * @param  array<int, int|null>  $seats
     * @param  list<int>  $loose  Item IDs in order
     * @return array<int, int|null>
     */
    private static function giveDates(array $seats, array $loose, RotaSeries $series, RotaMoveServices $services): array
    {
        foreach ($loose as $id) {
            $position = $series->items->find($id)->position ?? 0;
            $after = $series->items
                ->filter(static fn (RotaSeriesItem $item): bool => $item->position < $position)
                ->map(static fn (RotaSeriesItem $item): ?string => in_array($item->id, $loose, true) && ! in_array($item->id, $seats, true) ? null : self::placedOn($item, $seats, $services))
                ->max();
            $seats = self::insert($seats, $id, $after ?? '', $services);
        }

        return $seats;
    }

    /**
     * The date an item has among these seats, or outside them when it can't move.
     *
     * @param  array<int, int|null>  $seats
     */
    private static function placedOn(RotaSeriesItem $item, array $seats, RotaMoveServices $services): ?string
    {
        $seat = array_search($item->id, $seats, true);

        return match (true) {
            $seat !== false => self::dateOn($services, $seat),
            // It gave up its seat, and has no other.
            array_key_exists($item->rota_service_plan_id ?? 0, $seats) => null,
            default => $item->plan === null ? null : RotaMoveServices::dateOf($item->plan),
        };
    }

    private static function dateOn(RotaMoveServices $services, int $planId): string
    {
        $plan = $services->plans->get($planId);

        return $plan === null ? '' : RotaMoveServices::dateOf($plan);
    }

    /**
     * Where each speaker goes if they keep what they were going to give, and what stops them.
     *
     * @param  array<int, array{series: string|null, title: string|null, passage: string|null}>  $words
     * @param  array<int, int|null>  $was
     * @param  array<int, int|null>  $now
     * @param  list<int>  $moved
     * @return array{plans: array<int, array{values: array{int|null, string|null}, name: string|null}>, moving: list<string>, named: bool, problems: list<string>}
     */
    private static function moveSpeakers(RotaSeries $series, RotaMoveServices $services, array $words, array $was, array $now, array $moved): array
    {
        $material = $series->material;
        $values = static function (RotaServicePlan $plan) use ($material): array {
            [$id, $name] = $material->speakerColumns();

            return [$plan->getAttribute($id), $plan->getAttribute($name)];
        };
        $nobody = [null, null];
        $plans = $moving = $problems = [];
        $named = false;
        // A speaker leaves the Sunday their item leaves, unless the edit has already put somebody else there.
        $leaves = static function (RotaServicePlan $plan) use ($services, $was, $moved, $values): bool {
            return in_array($plan->id, array_intersect_key($was, array_flip($moved)), true)
                && $values($services->current($plan)) === $values($plan);
        };
        $day = static fn (RotaServicePlan $plan): string => $plan->sunday->date->format('j F Y');

        foreach ($moved as $id) {
            $from = $services->plans->get($was[$id] ?? 0);

            if ($from !== null && $leaves($from) && $values($from) !== $nobody) {
                $plans[$from->id] ??= ['values' => $nobody, 'name' => null];
            }
        }

        foreach ($moved as $id) {
            $from = $services->plans->get($was[$id] ?? 0);
            $to = $services->plans->get($now[$id] ?? 0);
            $speaker = $from === null ? $nobody : $values($from);

            if ($from === null || $speaker === $nobody) {
                continue;
            }

            $named = true;
            $name = (string) $from->speaker($material);

            if ($to === null) {
                $problems[] = '“'.self::label($words[$id])."” would have no date, so {$name} can’t go with it.";

                continue;
            }

            $there = $values($services->current($to));

            if ($there !== $nobody && $there !== $speaker && ! $leaves($to)) {
                $problems[] = "{$name} can’t go to {$day($to)}, as {$services->current($to)->speaker($material)} is down for it.";
            }

            if ($there !== $speaker || $leaves($to)) {
                $plans[$to->id] = ['values' => $speaker, 'name' => $name];
                $moving[] = "{$name}, from {$day($from)} to {$day($to)}";
            }
        }

        foreach ($plans as $planId => $speaker) {
            $plan = $services->plans->get($planId);

            if ($plan !== null && $speaker['values'] !== $values($services->current($plan)) && $services->current($plan)->needsCover($material->role())) {
                $problems[] = "{$day($plan)} is marked as needing cover. Settle that first.";
            }
        }

        return ['plans' => $plans, 'moving' => $moving, 'named' => $named, 'problems' => $problems];
    }

    /**
     * Every Sunday from the first that changes to the last.
     *
     * @param  array<int, array<string, mixed>>  $changes  By service plan ID
     * @param  array<int, array{values: array{int|null, string|null}, name: string|null}>  $speakers
     * @return list<RotaMoveDate>
     */
    private static function dates(RotaSeries $series, RotaMoveServices $services, array $changes, array $speakers): array
    {
        $material = $series->material;
        $changing = $services->plans->filter(static fn (RotaServicePlan $plan): bool => isset($changes[$plan->id]) || $services->isEdited($plan));
        $byDate = $services->plans->keyBy(RotaMoveServices::dateOf(...));
        $last = (string) $changing->map(RotaMoveServices::dateOf(...))->max();
        $dates = [];

        if ($changing->isEmpty()) {
            return [];
        }

        for ($date = CarbonImmutable::parse((string) $changing->map(RotaMoveServices::dateOf(...))->min(), 'UTC'); $date->toDateString() <= $last; $date = $date->addWeek()) {
            $plan = $byDate->get($date->toDateString());

            if ($plan === null) {
                $dates[] = new RotaMoveDate($date, null, '', '', reason: 'Not on the rota yet');

                continue;
            }

            $current = $services->current($plan);
            $after = (clone $current)->fill($changes[$plan->id] ?? []);
            $before = self::onService($plan, $series);
            $dates[] = new RotaMoveDate(
                $date,
                $plan,
                $before,
                self::onService($after, $series),
                $plan->namedPerson($material->role()),
                isset($speakers[$plan->id]) ? $speakers[$plan->id]['name'] : $current->namedPerson($material->role()),
                $changing->contains('id', $plan->id) ? null : match (true) {
                    ($why = $services->whyFixed($plan, $material)) !== null => $why,
                    in_array($date->toDateString(), $series->skipped_dates, true) => 'Left out of this series on purpose',
                    $series->items->contains('rota_service_plan_id', $plan->id) => "{$before} stays here",
                    default => "Already has “{$before}”",
                },
            );
        }

        return $dates;
    }

    private static function quoted(?RotaSeriesItem $item): string
    {
        return '“'.Str::limit((string) $item?->label(), 80).'”';
    }

    /** What a service has, in words, without the series name when it is this one. */
    private static function onService(RotaServicePlan $plan, RotaSeries $series): string
    {
        $words = $plan->material($series->material);

        return $plan->whyWithout($series->material)
            ?? (implode(' · ', array_filter($words['series'] === $series->name ? [$words['title'], $words['passage']] : $words)) ?: 'Nothing planned');
    }

    /** @param  array{series: string|null, title: string|null, passage: string|null}  $words */
    private static function label(array $words): string
    {
        return implode(' · ', array_filter([$words['title'], $words['passage']]));
    }
}
