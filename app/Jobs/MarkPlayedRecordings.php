<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Actions\MarkPlayedRecordingSongs;
use App\Models\MediaProcessingLog;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Register S18: mark the run's song sections that play a recording another song section plays,
 * so they make no clip ({@see MarkPlayedRecordingSongs}).
 *
 * Runs after the refining projection, when song edges have settled, and inside the corpus detection
 * round, so the mark is in place before any clip is cut. A failed check is logged and never fails the
 * run: a recording left unmarked only makes a clip, which the operator accepts (11-27).
 */
class MarkPlayedRecordings extends ProcessingJob implements ShouldQueue
{
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $timeout = 900;

    public function __construct(
        private readonly MediaProcessingLog $processingLog,
    ) {
        $this->onQueue(config()->string('media-processing.queues.livestream', 'livestream-processing'));
    }

    /**
     * One run at a time, since each run's marks reach the sections it matches in other runs.
     *
     * @return array<int, object>
     */
    public function middleware(): array
    {
        return [
            (new WithoutOverlapping('mark-played-recordings'))
                ->releaseAfter(30)
                ->expireAfter($this->timeout + 120),
        ];
    }

    /**
     * Waiting for another run's check releases the job, which counts as an attempt; {@see handle()}
     * never throws, so only those waits retry.
     */
    public function retryUntil(): \DateTimeInterface
    {
        return now()->addHours(12);
    }

    public function handle(MarkPlayedRecordingSongs $mark): void
    {
        try {
            $result = $mark($this->processingLog);
        } catch (\Throwable $e) {
            Log::warning('Played-recording check failed; the run is unchanged and its songs keep their clips', [
                'processing_log_id' => $this->processingLog->id,
                'error' => $e->getMessage(),
            ]);

            return;
        }

        if ($result['marked'] !== []) {
            Log::info('Song sections play a recording another song section plays; they make no clip', [
                'processing_log_id' => $this->processingLog->id,
                'marked' => $result['marked'],
            ]);
        }
    }
}
