<?php

declare(strict_types=1);

namespace App\Data;

/** One notice for a Sunday as an admin sees it: the calendar's own, or one that an admin has changed or added. */
final readonly class SundayNotice
{
    /** @param  list<NoticeEvent>  $events  The events it is about, as the calendar has them now */
    public function __construct(
        /** Stands for exactly what is shown, so an action on a notice that has since changed finds nothing. */
        public string $token,
        public string $text,
        public array $events,
        /** The row that holds an admin's change, or null for the calendar's own notice. */
        public ?int $id = null,
        public bool $isAdded = false,
        public bool $isRemoved = false,
        /** The words are an admin's and not the calendar's. */
        public bool $isReworded = false,
        /** The events are not as they were when an admin changed or removed the notice. */
        public bool $isOutOfDate = false,
        /** What the calendar says now, when that is out of date. */
        public ?string $calendarText = null,
    ) {}

    public function hasUnnamedPlace(): bool
    {
        return ! $this->isReworded && array_any($this->events, fn (NoticeEvent $event): bool => $event->hasUnnamedPlace);
    }
}
