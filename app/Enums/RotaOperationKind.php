<?php

declare(strict_types=1);

namespace App\Enums;

use App\Enums\Concerns\HasValues;

/** What a change to several services on the rota at once was for. */
enum RotaOperationKind: string
{
    use HasValues;

    /** A series was planned (#1603). */
    case Plan = 'plan';

    /** Items of a series were moved, held or taken out (#1604). */
    case Move = 'move';

    /** A move was put back as it was. */
    case Undo = 'undo';
}
