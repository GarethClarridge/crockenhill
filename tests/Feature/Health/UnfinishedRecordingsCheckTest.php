<?php

declare(strict_types=1);

namespace Tests\Feature\Health;

use App\Enums\ProcessingStatus;
use App\Jobs\CleanupTemporaryFiles;
use App\Models\MediaProcessingLog;
use App\Services\Monitoring\Checks\UnfinishedRecordingsCheck;
use Carbon\CarbonInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Spatie\Health\Enums\Status;
use Tests\Concerns\CreatesHistoricImportOperations;
use Tests\TestCase;

class UnfinishedRecordingsCheckTest extends TestCase
{
    use CreatesHistoricImportOperations;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        $this->freezeSecond();
    }

    #[Test]
    #[TestWith(['pending'])]
    #[TestWith(['processing'])]
    public function a_recording_that_stopped_is_reported_within_a_day(string $status): void
    {
        $run = $this->recording($status, now()->subHours(12));

        $result = UnfinishedRecordingsCheck::new()->run();

        $this->assertEquals(Status::failed(), $result->status);
        $this->assertStringContainsString("sunday-morning.mp4 (run {$run->id}, {$status} since ", $result->notificationMessage);
    }

    /** Another recording may keep the queues busy long after this one qualifies. */
    #[Test]
    public function a_recording_noticed_late_is_still_emailed(): void
    {
        $this->recording('processing', now()->subDays(3));

        $this->assertEquals(Status::failed(), UnfinishedRecordingsCheck::new()->run()->status);
    }

    #[Test]
    public function a_recording_that_stopped_long_ago_is_shown_and_not_emailed(): void
    {
        $this->recording('processing', now()->subDays(8));

        $this->assertEquals(Status::warning(), UnfinishedRecordingsCheck::new()->run()->status);
    }

    #[Test]
    public function a_newly_stopped_recording_is_emailed_although_an_old_one_is_still_there(): void
    {
        $this->recording('processing', now()->subMonths(5));
        $this->recording('processing', now()->subHours(13));

        $result = UnfinishedRecordingsCheck::new()->run();

        $this->assertEquals(Status::failed(), $result->status);
        $this->assertSame('2 stopped', $result->shortSummary);
    }

    #[Test]
    public function a_long_list_is_cut_short(): void
    {
        foreach (range(1, 7) as $months) {
            $this->recording('pending', now()->subMonths($months));
        }

        $this->assertStringContainsString('; and 2 more.', UnfinishedRecordingsCheck::new()->run()->notificationMessage);
    }

    #[Test]
    public function a_recording_that_moved_on_lately_is_not_reported(): void
    {
        $this->recording('processing', now()->subHours(11));

        $this->assertEquals(Status::ok(), UnfinishedRecordingsCheck::new()->run()->status);
    }

    /** A long recording, a backlog, a retry and a paused queue all leave a job in the queue. */
    #[Test]
    public function a_recording_with_work_still_queued_is_only_waiting(): void
    {
        $run = $this->recording('processing', now()->subDays(3));
        CleanupTemporaryFiles::dispatch($run)->onQueue('livestream-processing');

        $this->assertEquals(Status::ok(), UnfinishedRecordingsCheck::new()->run()->status);
    }

    #[Test]
    public function held_historic_runs_are_left_out_and_hide_nothing(): void
    {
        $held = $this->recording('pending', now()->subDays(3), ['historic_import_operation_id' => $this->createHistoricImportOperation()->id]);
        $this->recording('pending', now()->subDays(3), ['processing_metadata' => ['historic_import' => ['job_key' => 'sunday']]]);
        CleanupTemporaryFiles::dispatch($held)->onQueue('historic-ffmpeg');

        $this->assertEquals(Status::ok(), UnfinishedRecordingsCheck::new()->run()->status);

        $weekly = $this->recording('pending', now()->subDays(3));
        $result = UnfinishedRecordingsCheck::new()->run();

        $this->assertSame('1 stopped', $result->shortSummary);
        $this->assertStringContainsString("run {$weekly->id},", $result->notificationMessage);
    }

    #[Test]
    public function a_settled_replaced_or_held_run_is_not_reported(): void
    {
        foreach ([ProcessingStatus::Completed, ProcessingStatus::Failed, ProcessingStatus::Cancelled, ProcessingStatus::Skipped] as $status) {
            $this->recording($status->value, now()->subDays(3));
        }

        $this->recording('failed', now()->subDays(3), ['current_step' => 'manual_review_required']);
        $this->recording('processing', now()->subDays(3), ['superseded_at' => now()->subDay()]);

        $this->assertEquals(Status::ok(), UnfinishedRecordingsCheck::new()->run()->status);
    }

    #[Test]
    public function it_changes_no_run(): void
    {
        $run = $this->recording('processing', now()->subHours(13))->fresh();

        UnfinishedRecordingsCheck::new()->run();

        $this->assertSame($run?->getAttributes(), $run?->fresh()?->getAttributes());
    }

    /** @param  array<string, mixed>  $attributes */
    private function recording(string $status, CarbonInterface $lastTouched, array $attributes = []): MediaProcessingLog
    {
        return MediaProcessingLog::factory()->livestream()->create([
            'status' => $status,
            'original_filename' => 'sunday-morning.mp4',
            'created_at' => $lastTouched,
            'updated_at' => $lastTouched,
            ...$attributes,
        ]);
    }
}
