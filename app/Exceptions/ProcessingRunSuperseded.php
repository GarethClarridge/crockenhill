<?php

declare(strict_types=1);

namespace App\Exceptions;

use Illuminate\Support\Facades\Log;
use RuntimeException;

/** A job tried to save something after a newer attempt at its processing run had begun. */
class ProcessingRunSuperseded extends RuntimeException
{
    public function __construct(private readonly int $runId, private readonly int $attempt)
    {
        parent::__construct("Attempt {$attempt} at processing run {$runId} has been replaced by a newer one.");
    }

    /** Expected, so it is noted rather than reported as an error. */
    public function report(): void
    {
        Log::info('Processing job stopped: a newer attempt at its run has begun', [
            'processing_log_id' => $this->runId,
            'attempt' => $this->attempt,
        ]);
    }
}
