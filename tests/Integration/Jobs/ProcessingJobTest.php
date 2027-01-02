<?php

declare(strict_types=1);

namespace Tests\Integration\Jobs;

use App\Enums\ProcessingStatus;
use App\Jobs\ProcessingJob;
use App\Models\MediaProcessingLog;
use App\Models\SermonProcessingStep;
use App\Support\CancellationChecker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ProcessingJobTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function step_logging_does_not_fail_the_job_when_the_parent_processing_log_is_missing(): void
    {
        $job = new class extends ProcessingJob
        {
            public function writeStepLogs(): void
            {
                $this->initializeStepLogging('missing-processing-log-id');
                $this->logStepStart('transcribing', 'Starting transcription');
                $this->logStepComplete('transcribing', 'Transcription complete');
                $this->logStepFailed('transcribing', 'Transcription failed');
                $this->logStepSkipped('transcribing', 'Transcription skipped');
            }
        };

        $this->expectNotToPerformAssertions();

        $job->writeStepLogs();
    }

    #[Test]
    public function processing_job_is_cancelled_when_log_status_is_cancelled(): void
    {
        $log = MediaProcessingLog::factory()->create([
            'status' => ProcessingStatus::Cancelled,
        ]);

        $job = new class extends ProcessingJob
        {
            public function checkCancelled(string $processingId): bool
            {
                $this->initializeStepLogging($processingId);

                return $this->isCancelled();
            }
        };
        $this->assertTrue($job->checkCancelled($log->processing_id));
    }

    #[Test]
    public function a_cancelled_step_does_not_cancel_a_run_the_run_row_says_is_active(): void
    {
        $log = MediaProcessingLog::factory()->create([
            'status' => ProcessingStatus::Processing,
        ]);

        SermonProcessingStep::factory()->cancelled()->create([
            'processing_id' => $log->processing_id,
        ]);

        $job = new class extends ProcessingJob
        {
            public function checkCancelled(string $processingId): bool
            {
                $this->initializeStepLogging($processingId);

                return $this->isCancelled();
            }
        };
        $this->assertFalse($job->checkCancelled($log->processing_id));
    }

    #[Test]
    public function processing_job_is_not_cancelled_when_log_is_active(): void
    {
        $log = MediaProcessingLog::factory()->create([
            'status' => ProcessingStatus::Processing,
        ]);

        $job = new class extends ProcessingJob
        {
            public function checkCancelled(string $processingId): bool
            {
                $this->initializeStepLogging($processingId);

                return $this->isCancelled();
            }
        };
        $this->assertFalse($job->checkCancelled($log->processing_id));
    }

    /**
     * If a future job re-introduces a hand-rolled check, this test will fail.
     */
    #[Test]
    public function cancellation_check_uses_the_canonical_helper(): void
    {
        $this->assertStringContainsString(
            CancellationChecker::class,
            (string) file_get_contents(app_path('Jobs/ProcessingJob.php')),
            'ProcessingJob::isCancelled() must delegate to CancellationChecker',
        );
    }

    #[Test]
    public function a_refreshed_run_that_is_active_does_not_stop_the_job(): void
    {
        $log = MediaProcessingLog::factory()->create(['status' => ProcessingStatus::Processing]);
        SermonProcessingStep::factory()->cancelled()->create(['processing_id' => $log->processing_id]);
        $job = $this->jobFor($log);

        $this->assertFalse($job->mustStop());
        $this->assertNotSame($log, $job->processingLog);
        $this->assertTrue($log->is($job->processingLog));
    }

    #[Test]
    public function a_run_cancelled_since_the_job_was_queued_stops_it_and_is_read_again(): void
    {
        $log = MediaProcessingLog::factory()->create(['status' => ProcessingStatus::Processing]);
        $job = $this->jobFor($log);
        MediaProcessingLog::query()->whereKey($log->id)->update(['status' => ProcessingStatus::Cancelled]);

        $this->assertTrue($job->mustStop());
        $this->assertTrue($job->processingLog->isCancelled());
    }

    #[Test]
    public function a_run_that_no_longer_exists_stops_the_job(): void
    {
        $log = MediaProcessingLog::factory()->create();
        $job = $this->jobFor($log);
        MediaProcessingLog::query()->whereKey($log->id)->delete();

        $this->assertTrue($job->mustStop());
    }

    private function jobFor(MediaProcessingLog $log): object
    {
        return new class($log) extends ProcessingJob
        {
            public function __construct(public MediaProcessingLog $processingLog) {}

            public function mustStop(): bool
            {
                return $this->refreshAndCheckCancellation($this->processingLog);
            }
        };
    }
}
