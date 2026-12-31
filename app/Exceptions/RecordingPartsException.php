<?php

declare(strict_types=1);

namespace App\Exceptions;

use App\Contracts\ProvidesSafeMessage;
use RuntimeException;

/**
 * The parts of a service's recording cannot be joined as they are, in words for the person who uploaded them.
 */
class RecordingPartsException extends RuntimeException implements ProvidesSafeMessage
{
    public function getSafeMessage(): string
    {
        return $this->getMessage();
    }
}
