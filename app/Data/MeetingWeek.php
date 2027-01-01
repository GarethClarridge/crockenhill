<?php

declare(strict_types=1);

namespace App\Data;

use App\Models\CalendarEvent;
use Carbon\CarbonImmutable;

/**
 * What the calendar says about the next date of a weekly meeting, or of one of its groups. When it is
 * not off and has no changed event, the week is ordinary or the calendar is unclear: say nothing.
 */
final readonly class MeetingWeek
{
    public function __construct(
        public UsualMeetingSlot $usual,
        /** The day it would normally be next. */
        public CarbonImmutable $date,
        /** Whether the calendar has it both before and after this date. If not, it may be new to the calendar, or have ended. */
        public bool $isEstablished,
        /** The next date after this one, or null when the calendar is unclear about a date before that. */
        public ?CarbonImmutable $backOn,
        public bool $isOff = false,
        /** This week's meeting, when its day, time or place differs from normal. */
        public ?CalendarEvent $changed = null,
        /** Where it is, only when that differs from normal. */
        public ?string $place = null,
    ) {}
}
