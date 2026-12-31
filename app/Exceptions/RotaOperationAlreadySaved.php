<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

/** The same change to several services was sent twice, and the first one was saved. */
class RotaOperationAlreadySaved extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('This change to the rota was already saved.');
    }
}
