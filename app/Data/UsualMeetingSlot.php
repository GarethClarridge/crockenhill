<?php

declare(strict_types=1);

namespace App\Data;

/** When a weekly meeting, or one of its groups, normally meets, going by the calendar. */
final readonly class UsualMeetingSlot
{
    public function __construct(
        /** Such as "Group 2", or null when the meeting has no groups. */
        public ?string $group,
        /** ISO day of the week: 1 is Monday, 7 is Sunday. */
        public int $weekday,
        /** UK wall-clock times, as H:i. */
        public string $start,
        public string $end,
        /** Its usual title and place, in lower case. */
        public string $title,
        public string $location,
    ) {}

    /** The day and start time, to compare with an event's. */
    public function key(): string
    {
        return "{$this->weekday} {$this->start}";
    }
}
