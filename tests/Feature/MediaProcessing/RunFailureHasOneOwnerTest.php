<?php

declare(strict_types=1);

namespace Tests\Feature\MediaProcessing;

use App\Enums\MediaType;
use App\Enums\ProcessingStatus;
use App\Mail\LivestreamProcessingFailed;
use App\Models\HistoricImportAlert;
use App\Models\MediaProcessingLog;
use App\Services\Processing\MediaProcessingRunTransitionService;
use App\Services\Processing\ProcessingPipelineBuilder;
use App\Services\Processing\ProcessingRunFailureHandler;
use App\Services\Processing\ProcessingRunOrchestrator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Tests\Concerns\CreatesHistoricImportOperations;
use Tests\Support\ProcessingRunStepJob;
use Tests\Support\ProcessingRunStepPipeline;
use Tests\TestCase;

/**
 * Every step used to mark its run as failed on each attempt, so a fault that the next attempt cleared
 * looked final, and only a livestream's failure was reported (#1431).
 */
class RunFailureHasOneOwnerTest extends TestCase
{
    use CreatesHistoricImportOperations;
    use RefreshDatabase;

    private MediaProcessingLog $run;

    protected function setUp(): void
    {
        parent::setUp();
        config(['queue.default' => 'database', 'media-processing.email.admin_email' => 'admin@example.com']);
        Mail::fake();
        ProcessingRunStepJob::$ran = [];
        ProcessingRunStepJob::$does = [];
        ProcessingRunStepPipeline::$start = 'step';
        $this->app->bind(ProcessingPipelineBuilder::class, ProcessingRunStepPipeline::class);
    }

    #[Test]
    #[TestWith(['audio'])]
    #[TestWith(['video'])]
    #[TestWith(['video_auto_trim'])]
    #[TestWith(['livestream'])]
    public function a_step_that_succeeds_on_its_next_attempt_never_fails_the_run(string $pipeline): void
    {
        $this->startRun($pipeline);
        $statuses = [];
        ProcessingRunStepJob::$does['step 1'] = function (MediaProcessingLog $run) use (&$statuses): void {
            $statuses[] = $run->fresh()?->status;
            app(MediaProcessingRunTransitionService::class)->markAsProcessing($run, 'extraction');

            if (count($statuses) === 1) {
                throw new RuntimeException('Busy');
            }
        };
        $this->work();

        $this->assertCount(2, $statuses);
        $this->assertNotContains(ProcessingStatus::Failed, $statuses);
        $this->assertSame(ProcessingStatus::Processing, $this->run->refresh()->status);
        $this->assertNull($this->run->error_message);
        Mail::assertNothingQueued();
    }

    #[Test]
    #[TestWith(['audio'])]
    #[TestWith(['video'])]
    #[TestWith(['video_auto_trim'])]
    #[TestWith(['livestream'])]
    public function a_step_that_uses_up_its_attempts_fails_the_run_once(string $pipeline): void
    {
        $this->startRun($pipeline);
        $this->run->update(['dedup_key' => 'held-while-it-works']);
        ProcessingRunStepJob::$does['step 1'] = function (MediaProcessingLog $run): never {
            app(MediaProcessingRunTransitionService::class)->markAsProcessing($run, 'extraction');

            throw new RuntimeException('Could not open /var/media/source.mp4');
        };
        $this->work();

        $this->run->refresh();
        $this->assertSame(['step 1', 'step 1'], array_values(array_filter(ProcessingRunStepJob::$ran, static fn (string $step): bool => $step === 'step 1')));
        $this->assertSame(ProcessingStatus::Failed, $this->run->status);
        $this->assertSame('extraction', $this->run->current_step);
        $this->assertNotNull($this->run->completed_at);
        $this->assertNull($this->run->dedup_key);
        $this->assertStringNotContainsString('/var/media', (string) $this->run->error_message);
        $this->assertStringContainsString('Could not open /var/media/source.mp4', (string) $this->run->operatorFailureMessage());
        Mail::assertQueued(LivestreamProcessingFailed::class, 1);
        Mail::assertQueued(LivestreamProcessingFailed::class, static fn (LivestreamProcessingFailed $mail): bool => $mail->step === 'extraction');

        // The same callback again, as a worker that restarts can send it.
        $this->report(ProcessingRunFailureHandler::profileForPipeline($pipeline));
        Mail::assertQueued(LivestreamProcessingFailed::class, 1);
    }

    /** A job killed at its time limit, or with its worker, comes back with no attempts left and never runs again. */
    #[Test]
    public function a_job_that_died_on_its_last_attempt_fails_the_run_once(): void
    {
        $this->startRun('audio');
        DB::table('jobs')->update(['attempts' => 2]);
        $this->work();

        $this->assertSame([], ProcessingRunStepJob::$ran);
        $this->assertSame(ProcessingStatus::Failed, $this->run->refresh()->status);
        Mail::assertQueued(LivestreamProcessingFailed::class, 1);
    }

    #[Test]
    public function a_second_attempt_at_the_run_reports_its_own_failure(): void
    {
        ProcessingRunStepJob::$does['step 1'] = static fn (): never => throw new RuntimeException('Still broken');
        $this->startRun('audio');
        $this->work();
        $this->run->refresh();
        app(ProcessingRunOrchestrator::class)->retry($this->run);
        $this->work();

        $this->assertSame(ProcessingStatus::Failed, $this->run->refresh()->status);
        Mail::assertQueued(LivestreamProcessingFailed::class, 2);
    }

    #[Test]
    public function a_cancelled_run_stays_cancelled_and_nobody_is_told(): void
    {
        ProcessingRunStepJob::$does['step 1'] = function (MediaProcessingLog $run, ProcessingRunStepJob $job): void {
            app(MediaProcessingRunTransitionService::class)->markAsCancelled($run);
            $job->fail(new RuntimeException('Stopped'));
        };
        $this->startRun('audio');
        $this->work();

        $this->assertSame(ProcessingStatus::Cancelled, $this->run->refresh()->status);
        Mail::assertNothingQueued();
    }

    #[Test]
    public function a_run_held_for_the_operator_stays_held(): void
    {
        ProcessingRunStepJob::$does['step 1'] = function (MediaProcessingLog $run, ProcessingRunStepJob $job): void {
            app(MediaProcessingRunTransitionService::class)->markForManualReview($run, 'sermon_composition_review', 'Which part is the sermon?');
            $job->fail(new RuntimeException('Lost the connection'));
        };
        $this->startRun('livestream');
        $this->work();

        $this->assertTrue($this->run->refresh()->requiresManualSermonReview());
        $this->assertSame('Which part is the sermon?', $this->run->manualReviewMetadata()['reason_message']);
    }

    #[Test]
    public function an_archive_run_records_one_alert_instead_of_an_email(): void
    {
        ProcessingRunStepJob::$does['step 1'] = static fn (): never => throw new RuntimeException('Broken');
        $this->startRun('audio', $this->createHistoricImportOperation()->id);
        $this->work();

        $this->assertSame('failure', HistoricImportAlert::query()->sole()->kind);
        Mail::assertNothingQueued();
    }

    /** A step that decides for itself would bring the false failures back, whatever else it does. */
    #[Test]
    public function no_job_marks_its_run_as_failed(): void
    {
        $deciding = collect(File::allFiles(app_path('Jobs')))
            ->filter(static fn ($file): bool => preg_match(
                '/(RunTransitions(?:\(\))?|RunTransitionService::class\))\s*->markAsFailed/',
                $file->getContents(),
            ) === 1)
            ->map(static fn ($file): string => $file->getFilename())
            ->values()
            ->all();

        $this->assertSame([], $deciding, 'Throw, and let ProcessingRunFailureHandler fail the run once no attempt is left.');
    }

    private function startRun(string $pipeline, ?int $operationId = null): void
    {
        $factory = match ($pipeline) {
            'audio' => MediaProcessingLog::factory()->audio(),
            'livestream' => MediaProcessingLog::factory()->livestream(),
            default => MediaProcessingLog::factory()->video(),
        };
        $this->run = $factory->pending()->create([
            'current_step' => null,
            'historic_import_operation_id' => $operationId,
            'processing_metadata' => $pipeline === 'video_auto_trim'
                ? ['video_processing_mode' => MediaProcessingLog::VIDEO_PROCESSING_MODE_AUTO_TRIM]
                : [],
        ]);
        $this->assertSame($pipeline === 'livestream' ? MediaType::Livestream : $this->run->processing_type, $this->run->processing_type);
        $this->assertSame($pipeline, $this->run->processingPipelineProfile());
        app(ProcessingRunOrchestrator::class)->start($this->run);
    }

    private function report(string $profile): void
    {
        app(ProcessingRunFailureHandler::class)->handle($this->run->processing_id, new RuntimeException('Again'), $profile);
    }

    private function work(): void
    {
        $queues = collect(config('media-processing.queues'))->filter(static fn (mixed $queue): bool => is_string($queue))
            ->push('default')->unique()->implode(',');
        $this->artisan('queue:work', [
            'connection' => 'database', '--queue' => $queues, '--sleep' => 0, '--memory' => 0, '--stop-when-empty' => true,
        ])->assertSuccessful();
    }
}
