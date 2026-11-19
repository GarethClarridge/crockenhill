<?php

declare(strict_types=1);

namespace App\Exceptions;

/**
 * The speech denoiser could not treat a part: missing binary, crash, timeout or
 * a changed length. The part is held and retried, never published with a
 * quieter fallback in its place (audio-only plan §12.3).
 */
class DenoiserUnavailableException extends ProcessingException
{
    public function __construct(string $message = 'The speech denoiser is unavailable', int $code = 0, ?\Throwable $previous = null)
    {
        parent::__construct($message, $code, $previous);
    }
}
