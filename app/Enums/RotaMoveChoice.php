<?php

declare(strict_types=1);

namespace App\Enums;

use App\Enums\Concerns\HasValues;

/** What to do with a series when one of its services changes (#1604). */
enum RotaMoveChoice: string
{
    use HasValues;

    /** The item goes to the next Sunday that can have it, and each one after makes way. */
    case MoveOn = 'move_on';

    /** The item waits in its series with no date, and nothing else moves. */
    case Hold = 'hold';

    /** The item is no longer in its series, and nothing else moves. */
    case Remove = 'remove';

    /** A Sunday that is free again gets the next item, and those after it follow. */
    case BringForward = 'bring_forward';

    /** Items with no date go where they belong in the order, and those after make way. */
    case GiveDates = 'give_dates';

    /** Those another sermon now covers leave the series, and the ones after them come forward (#1605). */
    case MarkCovered = 'mark_covered';

    /** The next sermon starts where this one ends, and still ends where it did. */
    case StartNext = 'start_next';

    /** Only the service itself changes. */
    case Leave = 'leave';
}
