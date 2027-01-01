<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Actions\Publication\RecordFailedSectionPublication;
use App\Exceptions\ProcessingRunSuperseded;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Publishes one song or talk, usually inside its run's chain.
 *
 * One that fails for good is reported and left for a person to publish again, and the chain goes on:
 * it does not fail the run or hold back the sermon (#1631).
 */
abstract class SectionPublicationJob implements ShouldQueue
{
    use InteractsWithQueue, Queueable, SerializesModels;

    abstract protected function sectionId(): int;

    /** Those callbacks fail the run, which a song or talk does not. */
    public function invokeChainCatchCallbacks(mixed $e): void {}

    /** Laravel drops the rest of a chain when one of its jobs fails, so it is passed on here. */
    public function failed(\Throwable $exception): void
    {
        // A newer attempt at the run has taken the section over.
        if ($exception instanceof ProcessingRunSuperseded) {
            return;
        }

        try {
            app(RecordFailedSectionPublication::class)->execute($this->sectionId(), $exception);
        } catch (\Throwable $recording) {
            Log::error('Could not record that a song or talk failed to publish', [
                'service_section_id' => $this->sectionId(),
                'error' => $exception->getMessage(),
                'recording_error' => $recording->getMessage(),
            ]);
        } finally {
            $this->dispatchNextJobInChain();
        }
    }
}
