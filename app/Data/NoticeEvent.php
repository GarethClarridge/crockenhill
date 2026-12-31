<?php

declare(strict_types=1);

namespace App\Data;

use App\Enums\NoticeEventState;

/**
 * One calendar event as the Sunday notices need it. Kept with each Sunday, and again with an admin's
 * change, to tell whether the calendar has changed since. It never holds a home address.
 *
 * @phpstan-type NoticeEventArray array{key: string, name: string, first: string, last: string|null, time: string, place: string|null, state: string, hasUnnamedPlace: bool}
 */
final readonly class NoticeEvent
{
    public function __construct(
        /** The same for one date of a repeating event, even after it is moved or renamed. */
        public string $key,
        public string $name,
        /** UK day, as Y-m-d. */
        public string $first,
        /** The last day of an event over several, or null. */
        public ?string $last,
        /** UK time, as H:i. */
        public string $time,
        public ?string $place,
        public NoticeEventState $state,
        /** The calendar gives a place that is not named here, as it may be somebody's home. */
        public bool $hasUnnamedPlace,
    ) {}

    /** @param  NoticeEventArray  $event */
    public static function fromArray(array $event): self
    {
        return new self(
            $event['key'],
            $event['name'],
            $event['first'],
            $event['last'],
            $event['time'],
            $event['place'],
            NoticeEventState::from($event['state']),
            $event['hasUnnamedPlace'],
        );
    }

    /** @return NoticeEventArray */
    public function toArray(): array
    {
        return [
            'key' => $this->key,
            'name' => $this->name,
            'first' => $this->first,
            'last' => $this->last,
            'time' => $this->time,
            'place' => $this->place,
            'state' => $this->state->value,
            'hasUnnamedPlace' => $this->hasUnnamedPlace,
        ];
    }

    /** Whether any of it falls in these days, both included. */
    public function isWithin(string $from, string $to): bool
    {
        return $this->first <= $to && ($this->last ?? $this->first) >= $from;
    }

    /**
     * One value for a set of events, whatever their order: it differs when anything about them does.
     *
     * @param  list<self>  $events
     */
    public static function fingerprint(array $events): string
    {
        $facts = array_map(fn (self $event): string => json_encode($event->toArray(), JSON_THROW_ON_ERROR), $events);
        sort($facts);

        return hash('sha256', implode("\n", $facts));
    }
}
