<?php

declare(strict_types=1);

namespace App\Data;

use App\Enums\NoticeEventState;
use Carbon\CarbonImmutable;

/**
 * One notice made from the calendar: plain words short enough to read out. A meeting that repeats is
 * one notice with every date in it, and a date that differs from the others has its own.
 */
final readonly class NoticeLine
{
    /** @param  non-empty-list<NoticeEvent>  $events */
    private function __construct(
        public array $events,
        public string $text,
    ) {}

    /**
     * @param  list<NoticeEvent>  $events
     * @return list<self> In date order
     */
    public static function from(array $events): array
    {
        usort($events, fn (NoticeEvent $a, NoticeEvent $b): int => [$a->first, $a->time, $a->name, $a->key] <=> [$b->first, $b->time, $b->name, $b->key]);

        $groups = [];
        foreach ($events as $event) {
            $alike = [$event->state->value, mb_strtolower($event->name), $event->time, $event->place, $event->hasUnnamedPlace, $event->last === null ? null : $event->key];
            $groups[json_encode($alike, JSON_THROW_ON_ERROR)][] = $event;
        }

        return array_values(array_map(fn (array $group): self => new self($group, self::words($group)), $groups));
    }

    /** @param  non-empty-list<NoticeEvent>  $events */
    private static function words(array $events): string
    {
        $event = $events[0];
        $when = $event->last === null
            ? self::dates(array_values(array_unique(array_column($events, 'first'))))
            : self::day($event->first).' to '.self::day($event->last);
        $when .= ($event->last === null ? ' at ' : ', starting at ').CarbonImmutable::parse($event->time)->format('g:ia');
        $where = $event->place === null ? '' : ", at {$event->place}";
        $name = mb_ucfirst($event->name);

        return match ($event->state) {
            NoticeEventState::On => "{$name}: {$when}{$where}",
            NoticeEventState::Tentative => "To be confirmed: {$name}, {$when}{$where}",
            NoticeEventState::Off => "Not on: {$name}, {$when}",
            NoticeEventState::Unclear => "Check first: the calendar says “{$name}”, {$when}{$where}",
        };
    }

    /**
     * Such as "Wednesdays 6, 13 and 27 January and 3 February".
     *
     * @param  list<string>  $days  Y-m-d, in order
     */
    private static function dates(array $days): string
    {
        $dates = array_map(CarbonImmutable::parse(...), $days);

        if (count($dates) === 1) {
            return self::day($days[0]);
        }

        if (count(array_unique(array_map(fn (CarbonImmutable $date): int => $date->dayOfWeek, $dates))) > 1) {
            return self::join(array_map(self::day(...), $days));
        }

        $months = [];
        foreach ($dates as $date) {
            $months[$date->format('F')][] = $date->format('j');
        }

        return "{$dates[0]->format('l')}s ".self::join(array_map(
            fn (string $month, array $numbers): string => self::join($numbers)." {$month}",
            array_keys($months),
            $months,
        ));
    }

    private static function day(string $day): string
    {
        return CarbonImmutable::parse($day)->format('l j F');
    }

    /** @param  list<string>  $parts */
    private static function join(array $parts): string
    {
        return collect($parts)->join(', ', ' and ');
    }
}
