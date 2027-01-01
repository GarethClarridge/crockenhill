<?php

declare(strict_types=1);

namespace App\Services\Processing;

/**
 * The attempt whose job this process is running, innermost last: on the sync queue one job runs
 * inside another. A job that belongs to no attempt is held as null, so its own work is not mistaken
 * for the outer job's.
 */
final class ProcessingRunAttemptStack
{
    /** @var list<ProcessingRunAttempt|null> */
    private array $attempts = [];

    public function active(): ?ProcessingRunAttempt
    {
        return array_last($this->attempts);
    }

    public function push(?ProcessingRunAttempt $attempt): void
    {
        $this->attempts[] = $attempt;
    }

    public function pop(): ?ProcessingRunAttempt
    {
        return array_pop($this->attempts);
    }
}
