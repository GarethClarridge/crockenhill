<?php

declare(strict_types=1);

namespace App\Enums;

/** What the church calendar says about one Sunday service. */
enum CalendarServiceStatus
{
    case AtChurch;
    case Elsewhere;
    case NotHeld;

    /** The synced calendar is missing, incomplete or tentative, so it says nothing either way. */
    case Unknown;
}
