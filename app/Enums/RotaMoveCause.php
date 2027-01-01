<?php

declare(strict_types=1);

namespace App\Enums;

/** Why a series is asked about (#1604), which decides what can be done with it. The first choice is the usual one. */
enum RotaMoveCause
{
    /** The service no longer has its item: something else is there, or nothing, or there is no slot. */
    case Displaced;

    /** The item's words were changed so much that it may be something else now. */
    case Reworded;

    /** The service was taken, and now has room. */
    case Freed;

    /** Somebody asked for dates for the items that have none. */
    case Waiting;

    /** Its new passage holds all of one or more that come after it (#1605). */
    case PassageCovers;

    /** Its new passage leaves verses out before the next one, or shares some with it. */
    case PassageMeets;

    /** The same with nothing to offer, such as when it is the one before that it no longer follows. */
    case PassageNoted;

    /** @return non-empty-list<RotaMoveChoice> */
    public function choices(): array
    {
        return match ($this) {
            self::Displaced => [RotaMoveChoice::MoveOn, RotaMoveChoice::Hold, RotaMoveChoice::Remove],
            self::Reworded => [RotaMoveChoice::MoveOn, RotaMoveChoice::Hold, RotaMoveChoice::Remove, RotaMoveChoice::Leave],
            self::Freed => [RotaMoveChoice::BringForward, RotaMoveChoice::Leave],
            self::Waiting => [RotaMoveChoice::GiveDates],
            self::PassageCovers => [RotaMoveChoice::MarkCovered, RotaMoveChoice::Leave],
            self::PassageMeets => [RotaMoveChoice::StartNext, RotaMoveChoice::Leave],
            self::PassageNoted => [RotaMoveChoice::Leave],
        };
    }

    /** The choice as sent by the page, or the usual one when it isn't one of these. */
    public function choice(?string $value): RotaMoveChoice
    {
        $choice = RotaMoveChoice::tryFrom((string) $value);

        return in_array($choice, $this->choices(), true) ? $choice : $this->choices()[0];
    }
}
