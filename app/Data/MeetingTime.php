<?php

declare(strict_types=1);

namespace App\Data;

use Carbon\CarbonImmutable;

/** The day and time a meeting, or one of its groups, is said to be at on the public pages. */
final readonly class MeetingTime
{
    public function __construct(
        /** Such as "Group 2", or null when the meeting has no groups. */
        public ?string $group,
        /** Such as "Wednesdays", or whatever was typed in the meeting form. */
        public string $day,
        /** UK wall-clock times, as H:i. */
        public ?string $start,
        public ?string $end,
    ) {}

    /** Such as "Group 2: Tuesdays, 7:30pm". */
    public function line(): string
    {
        return ($this->group === null ? '' : "{$this->group}: ")
            .implode(', ', array_filter([$this->day, self::format($this->start)]));
    }

    public static function format(?string $time): ?string
    {
        return $time === null ? null : CarbonImmutable::parse($time)->format('g:ia');
    }
}
