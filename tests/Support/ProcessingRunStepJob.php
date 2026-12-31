<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Models\MediaProcessingLog;
use Closure;
use Illuminate\Bus\Batchable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/** A named step of a run, for tests that put a run's jobs through a real queue worker. */
class ProcessingRunStepJob implements ShouldQueue
{
    use Batchable, Queueable;

    /** @var list<string> */
    public static array $ran = [];

    /** @var array<string, Closure(MediaProcessingLog, self): mixed> */
    public static array $does = [];

    public int $tries = 2;

    public int $backoff = 0;

    public function __construct(private MediaProcessingLog $processingLog, public string $step) {}

    public function handle(): void
    {
        self::$ran[] = $this->step;
        (self::$does[$this->step] ?? static fn (): null => null)($this->processingLog, $this);
    }

    public function failed(Throwable $exception): void
    {
        $this->processingLog->update(['error_message' => $this->step.' failed']);
    }
}
