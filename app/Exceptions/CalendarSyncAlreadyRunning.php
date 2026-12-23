<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

class CalendarSyncAlreadyRunning extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('A calendar sync is already running.');
    }
}
