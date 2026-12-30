<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

/** Someone saved this part of the rota after the copy being saved was opened. */
class RotaEntryChangedElsewhere extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('Someone else changed this part of the rota after it was opened.');
    }
}
