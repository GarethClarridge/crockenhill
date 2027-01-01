<?php

declare(strict_types=1);

namespace App\Enums;

/** What the calendar says about an event, for a notice that will be read out. */
enum NoticeEventState: string
{
    case On = 'on';

    /** Google marks the event as not yet confirmed. */
    case Tentative = 'tentative';

    case Off = 'off';

    /** The calendar leaves it in doubt whether the event is on, such as "Baby Talk cancelled?". */
    case Unclear = 'unclear';
}
