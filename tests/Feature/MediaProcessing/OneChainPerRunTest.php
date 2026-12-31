<?php

declare(strict_types=1);

namespace Tests\Feature\MediaProcessing;

use App\Data\ProcessingResult;
use App\Enums\ProcessingStatus;
use App\Models\MediaProcessingLog;
use App\Services\Processing\MediaProcessingRunTransitionService;
use App\Services\Processing\ProcessingPipelineBuilder;
use App\Services\Processing\ProcessingRunAttempt;
use App\Services\Processing\ProcessingRunOrchestrator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\Support\ProcessingRunStepJob;
use Tests\Support\ProcessingRunStepPipeline;
use Tests\TestCase;

/**
 * A run marked as failed between a job's own attempts, or cancelled in the middle of one, could be
 * retried while its old jobs were still going, and two chains then worked on it at once (#1506).
 *
 * The jobs go through a real worker: which attempt a job belongs to travels in its queue payload.
 */
class OneChainPerRunTest extends TestCase
{
    use RefreshDatabase;

    private MediaProcessingLog $run;

    protected function setUp(): void
    {
        parent::setUp();
        config(['queue.default' => 'database']);
        ProcessingRunStepPipeline::$start = 'old';
        ProcessingRunStepJob::$ran = [];
        ProcessingRunStepJob::$does = [];
        $this->app->bind(ProcessingPipelineBuilder::class, ProcessingRunStepPipeline::class);
        $this->run = MediaProcessingLog::factory()->audio()->pending()->create(['current_step' => null]);
        ProcessingRunStepPipeline::$start = 'old';
    }

    #[Test]
    public function an_ordinary_chain_runs_to_its_end_as_one_attempt(): void
    {
        $this->start();
        $this->work();

        $this->assertSame(['old 1', 'old 2', 'old 3'], ProcessingRunStepJob::$ran);
        $this->assertSame(1, $this->run->refresh()->chain_attempt);
    }

    #[Test]
    public function a_job_waiting_for_its_next_attempt_is_dropped_once_its_run_is_retried(): void
    {
        ProcessingRunStepJob::$does['old 1'] = function (MediaProcessingLog $run): never {
            app(MediaProcessingRunTransitionService::class)->markAsFailed($run, 'The transcription service was busy.');

            throw new RuntimeException('Busy');
        };
        $this->start();
        $this->work(once: true);
        $this->assertSame(1, DB::table('jobs')->count(), 'The old job is waiting for its second attempt.');

        ProcessingRunStepPipeline::$start = 'new';
        $this->assertTrue($this->retry()->success);
        $this->work();

        $this->assertSame(['old 1', 'new 1', 'new 2', 'new 3'], ProcessingRunStepJob::$ran);
        $this->assertNull($this->run->refresh()->error_message);
        $this->assertSame(0, DB::table('failed_jobs')->count());
    }

    #[Test]
    public function a_cancelled_run_is_not_retried_until_the_step_in_hand_has_finished(): void
    {
        $refused = null;
        ProcessingRunStepJob::$does['old 1'] = function (MediaProcessingLog $run) use (&$refused): void {
            app(ProcessingRunOrchestrator::class)->cancel($run);
            $refused = $this->retry();
        };
        $this->start();
        $this->work(once: true);

        $this->assertFalse($refused?->success);
        $this->assertSame('STEP_STILL_RUNNING', $refused->errorCode);
        $this->assertSame(ProcessingStatus::Cancelled, $this->run->refresh()->status);

        // The cancelled chain's next job is still queued, and would come back to life with the run.
        $this->assertSame(1, DB::table('jobs')->count());
        ProcessingRunStepPipeline::$start = 'new';
        $this->assertTrue($this->retry()->success);
        $this->work();

        $this->assertSame(['old 1', 'new 1', 'new 2', 'new 3'], ProcessingRunStepJob::$ran);
    }

    #[Test]
    public function a_running_job_stops_at_its_next_save_once_a_newer_attempt_has_begun(): void
    {
        ProcessingRunStepJob::$does['old 1'] = function (MediaProcessingLog $run): void {
            $this->anotherProcessBeginsANewAttempt();
            $run->update(['transcript_file_path' => 'old-attempt.json']);
            ProcessingRunStepJob::$ran[] = 'old 1 went on';
        };
        $this->start();
        $this->work();

        $this->assertSame(['old 1'], ProcessingRunStepJob::$ran);
        $this->assertNull($this->run->refresh()->transcript_file_path);
    }

    #[Test]
    public function a_replaced_job_that_fails_for_good_does_not_fail_the_newer_attempt(): void
    {
        ProcessingRunStepJob::$does['old 1'] = function (MediaProcessingLog $run, ProcessingRunStepJob $job): never {
            $this->anotherProcessBeginsANewAttempt();

            throw new RuntimeException('Out of memory');
        };
        $this->start();
        DB::table('jobs')->update(['attempts' => 1]);
        $this->work();

        $this->assertSame(['old 1'], ProcessingRunStepJob::$ran);
        $this->assertSame(ProcessingStatus::Pending, $this->run->refresh()->status);
        $this->assertNull($this->run->error_message);
    }

    #[Test]
    public function jobs_a_running_job_queues_for_its_own_run_belong_to_the_same_attempt(): void
    {
        ProcessingRunStepJob::$does['old 1'] = function (MediaProcessingLog $run, ProcessingRunStepJob $job): void {
            $job->chained = [];
            app(ProcessingRunOrchestrator::class)->concludeWithoutOwnSermon($run);
            $run->update(['transcript_file_path' => 'still-mine.json']);
        };
        $this->start();
        $this->work();

        $this->assertSame(['old 1', 'tail 1', 'tail 2'], ProcessingRunStepJob::$ran);
        $this->assertSame(1, $this->run->refresh()->chain_attempt);
        $this->assertSame('still-mine.json', $this->run->transcript_file_path);
    }

    /** A job that prepares the recording, such as one joining its parts, ends by starting the run again. */
    #[Test]
    public function a_job_may_hand_its_run_over_to_the_chain_it_starts(): void
    {
        ProcessingRunStepJob::$does['old 1'] = function (MediaProcessingLog $run, ProcessingRunStepJob $job): void {
            $job->chained = [];
            ProcessingRunStepPipeline::$start = 'handed over';
            ProcessingRunStepJob::$does = [];
            $this->start();
            $run->update(['transcript_file_path' => 'still-mine.json']);
        };
        $this->start();
        $this->work();

        $this->assertSame(['old 1', 'handed over 1', 'handed over 2', 'handed over 3'], ProcessingRunStepJob::$ran);
        $this->assertSame(1, $this->run->refresh()->chain_attempt);
        $this->assertSame('still-mine.json', $this->run->transcript_file_path);
    }

    #[Test]
    public function a_service_keeps_one_attempt_from_its_first_jobs_to_the_chain_after_them(): void
    {
        $this->run->forceDelete();
        $this->run = MediaProcessingLog::factory()->livestream()->pending()->create(['current_step' => null]);
        $this->start();
        $this->work(once: true);
        $this->assertSame(['old parallel'], ProcessingRunStepJob::$ran);
        $this->assertSame(1, $this->run->refresh()->chain_attempt);

        $this->anotherProcessBeginsANewAttempt();
        $this->work();

        $this->assertSame(['old parallel'], ProcessingRunStepJob::$ran);
    }

    /** The release before this one put no attempt in a job's payload. */
    #[Test]
    public function a_job_queued_by_the_previous_release_still_runs_with_the_rest_of_its_chain(): void
    {
        $this->start();
        $payload = json_decode((string) DB::table('jobs')->value('payload'), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(['run_id' => $this->run->id, 'number' => 1], $payload['processing_run_attempt']);
        unset($payload['processing_run_attempt']);
        DB::table('jobs')->update(['payload' => json_encode($payload, JSON_THROW_ON_ERROR)]);
        ProcessingRunStepJob::$does['old 3'] = static fn (MediaProcessingLog $run): bool => $run->update(['transcript_file_path' => 'done.json']);

        $this->work();

        $this->assertSame(['old 1', 'old 2', 'old 3'], ProcessingRunStepJob::$ran);
        $this->assertSame('done.json', $this->run->refresh()->transcript_file_path);
    }

    #[Test]
    public function the_run_stays_busy_while_another_of_its_jobs_is_still_going(): void
    {
        $busy = null;
        ProcessingRunStepJob::$does['old 1'] = static function (MediaProcessingLog $run) use (&$busy): void {
            dispatch(new ProcessingRunStepJob($run, 'beside'))->onConnection('sync');
            $busy = ProcessingRunAttempt::isStepRunning($run);
        };
        $this->start();
        $this->work(once: true);

        $this->assertSame(['old 1', 'beside'], ProcessingRunStepJob::$ran);
        $this->assertTrue($busy);
        $this->assertFalse(ProcessingRunAttempt::isStepRunning($this->run));
    }

    private function start(): void
    {
        $this->assertTrue(app(ProcessingRunOrchestrator::class)->start($this->run));
    }

    private function retry(): ProcessingResult
    {
        return app(ProcessingRunOrchestrator::class)->retry($this->run->refresh());
    }

    private function anotherProcessBeginsANewAttempt(): void
    {
        DB::table('media_processing_logs')->where('id', $this->run->id)->increment('chain_attempt');
    }

    private function work(bool $once = false): void
    {
        $queues = implode(',', DB::table('jobs')->distinct()->pluck('queue')->all());
        $this->artisan('queue:work', [
            'connection' => 'database',
            '--queue' => $queues,
            '--sleep' => 0,
            // The whole suite's memory counts against the worker's limit, which would stop it after one job.
            '--memory' => 0,
            $once ? '--once' : '--stop-when-empty' => true,
        ]);
    }
}
