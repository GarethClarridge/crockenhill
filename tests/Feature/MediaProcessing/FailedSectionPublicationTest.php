<?php

declare(strict_types=1);

namespace Tests\Feature\MediaProcessing;

use App\Actions\Publication\ApproveSectionForPublication;
use App\Enums\ProcessingStatus;
use App\Enums\SermonPublicationState;
use App\Enums\ServiceSectionPublicationStatus;
use App\Jobs\AutoPublishServiceSection;
use App\Jobs\CleanupTemporaryFiles;
use App\Jobs\PublishWeeklySermon;
use App\Mail\LivestreamProcessingFailed;
use App\Models\HistoricImportAlert;
use App\Models\HistoricImportNestedJob;
use App\Models\MediaProcessingLog;
use App\Models\Sermon;
use App\Models\ServiceSection;
use App\Models\SongVideo;
use App\Queries\ServiceReviewDashboardQuery;
use App\Services\Processing\ProcessingRunAttempt;
use App\Services\Processing\ProcessingRunFailureHandler;
use App\Services\Sermon\SuspectRecordingHold;
use App\Services\Sermon\WeeklyPublicationGate;
use App\Services\Song\SongVideoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\Concerns\CreatesHistoricImportOperations;
use Tests\Support\CreatesAutomaticPublicationSong;
use Tests\TestCase;

/**
 * A song or talk that cannot be published does not hold back its service's sermon (#1631).
 *
 * The jobs go through a real worker, because what follows a failed job is decided there.
 */
class FailedSectionPublicationTest extends TestCase
{
    use CreatesAutomaticPublicationSong;
    use CreatesHistoricImportOperations;
    use RefreshDatabase;

    private ServiceSection $section;

    private MediaProcessingLog $run;

    private Sermon $sermon;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Storage::fake('public');
        Mail::fake();
        config([
            'queue.default' => 'database',
            'media-processing.storage.sermon_disk' => 'public',
            'media-processing.email.send_failure_notifications' => true,
        ]);
        $this->section = $this->automaticSong();
        $this->run = $this->section->processingLog;
        $this->sermon = Sermon::factory()->create([
            'publication_state' => SermonPublicationState::Quarantined,
            'recording_metadata' => [WeeklyPublicationGate::KEY => ['state' => WeeklyPublicationGate::AWAITING]],
        ]);
        $this->run->update(['sermon_id' => $this->sermon->id, 'status' => ProcessingStatus::Processing]);
    }

    /** @return array<string, array{bool, ServiceSectionPublicationStatus}> */
    public static function failures(): array
    {
        return [
            'weekly, new clip' => [false, ServiceSectionPublicationStatus::NotApplicable],
            'weekly, clip awaiting approval' => [false, ServiceSectionPublicationStatus::PendingApproval],
            'archive, new clip' => [true, ServiceSectionPublicationStatus::NotApplicable],
            'archive, clip awaiting approval' => [true, ServiceSectionPublicationStatus::PendingApproval],
        ];
    }

    #[Test]
    #[DataProvider('failures')]
    public function the_run_goes_on_and_the_clip_waits_to_be_published_again(bool $archive, ServiceSectionPublicationStatus $status): void
    {
        $archive && $this->makeArchiveRun();
        $this->section->update(['publication_status' => $status]);
        $this->failPublishing();

        $this->runChain();

        $this->assertSame(ProcessingStatus::Completed, $this->run->refresh()->status, (string) $this->run->error_message);
        $this->assertSame(
            $archive ? SermonPublicationState::Quarantined : SermonPublicationState::Published,
            $this->sermon->refresh()->publication_state,
            'Only a weekly run publishes its sermon itself.',
        );

        $this->section->refresh();
        $this->assertSame(ServiceSectionPublicationStatus::PendingApproval, $this->section->publication_status);
        $this->assertSame('The song could not be stored.', $this->section->metadata->raw['publication']['failure']['message']);
        $this->assertNotNull($this->section->unpublished_expires_at);
        $this->assertFalse(SongVideo::query()->where('service_section_id', $this->section->id)->exists());
        $labels = array_column(app(ServiceReviewDashboardQuery::class)->reviewReasons($this->section), 'label', 'key');
        $this->assertSame('Publishing failed', $labels['pending_approval']);

        $this->assertReportedOnce($archive);
    }

    #[Test]
    #[DataProvider('failures')]
    public function the_clip_can_be_published_again_on_its_own(bool $archive, ServiceSectionPublicationStatus $status): void
    {
        $archive && $this->makeArchiveRun();
        $this->section->update(['publication_status' => $status]);
        $this->failPublishing();
        $this->runChain();
        $this->app->forgetInstance(SongVideoService::class);

        $this->assertNull(app(ApproveSectionForPublication::class)->execute($this->section->refresh()));
        $this->work();

        $this->assertSame(ServiceSectionPublicationStatus::Published, $this->section->refresh()->publication_status);
        $this->assertArrayNotHasKey('failure', $this->section->metadata->raw['publication']);
        $this->assertTrue(SongVideo::query()->where('service_section_id', $this->section->id)->exists());
        $this->assertSame(ProcessingStatus::Completed, $this->run->refresh()->status);
        $archive && $this->assertSame('completed', HistoricImportNestedJob::query()->sole()->state);
    }

    #[Test]
    public function a_sermon_held_by_a_check_stays_held(): void
    {
        $hold = $this->createStub(SuspectRecordingHold::class);
        $hold->method('unreviewedChecks')->willReturn(['wrong_recording']);
        $this->app->instance(SuspectRecordingHold::class, $hold);
        $this->failPublishing();

        $this->runChain();

        $this->assertSame(SermonPublicationState::Quarantined, $this->sermon->refresh()->publication_state);
        $this->assertTrue(app(WeeklyPublicationGate::class)->heldForReview($this->sermon));
    }

    #[Test]
    public function a_failure_that_passes_on_a_later_attempt_is_not_reported(): void
    {
        $this->failPublishing(times: 1);

        $this->runChain();

        $this->assertSame(ServiceSectionPublicationStatus::Published, $this->section->refresh()->publication_status);
        Mail::assertNothingQueued();
    }

    #[Test]
    public function a_clip_whose_run_was_started_again_is_left_to_the_newer_attempt(): void
    {
        $this->section->update(['publication_status' => ServiceSectionPublicationStatus::NotApplicable]);
        $this->failPublishing();
        $this->queueChain();
        $this->work(once: true);

        DB::table('media_processing_logs')->where('id', $this->run->id)->increment('chain_attempt');
        $this->work();

        $this->assertSame(ProcessingStatus::Processing, $this->run->refresh()->status);
        $this->assertSame(SermonPublicationState::Quarantined, $this->sermon->refresh()->publication_state);
        $this->assertSame(ServiceSectionPublicationStatus::NotApplicable, $this->section->refresh()->publication_status);
        Mail::assertNothingQueued();
    }

    private function assertReportedOnce(bool $archive): void
    {
        if (! $archive) {
            Mail::assertQueued(LivestreamProcessingFailed::class, fn (LivestreamProcessingFailed $mail): bool => str_contains($mail->envelope()->subject, 'Song or Talk Not Published')
                && str_contains($mail->render(), 'The song could not be stored.'));
            Mail::assertQueuedCount(1);

            return;
        }

        Mail::assertNothingQueued();
        $this->assertSame('section_publication_failure', HistoricImportAlert::query()->where('severity', 'error')->sole()->kind);
        $this->assertSame('failed', HistoricImportNestedJob::query()->sole()->state);
    }

    private function makeArchiveRun(): void
    {
        // The machine that processes the archive holds its media privately.
        config(['media-processing.storage.historic_staging_disk' => 'public']);
        $operation = $this->createHistoricImportOperation();
        $this->run->update(['historic_import_operation_id' => $operation->id]);
        HistoricImportNestedJob::query()->create([
            'historic_import_operation_id' => $operation->id,
            'media_processing_log_id' => $this->run->id,
            'job_key' => 'auto-publish-section-'.$this->section->id,
            'job_type' => AutoPublishServiceSection::class,
            'state' => 'queued',
            'attempts' => 0,
            'dispatched_at' => now(),
        ]);
    }

    private function failPublishing(int $times = PHP_INT_MAX): void
    {
        $real = app(SongVideoService::class);
        $failures = 0;
        $songs = $this->createStub(SongVideoService::class);
        $songs->method('storageDisk')->willReturnCallback(static fn (): string => $real->storageDisk());
        $songs->method('createFromExtraction')->willReturnCallback(static function (mixed ...$arguments) use (&$failures, $times, $real): mixed {
            if ($failures++ < $times) {
                throw new RuntimeException('The song could not be stored.');
            }

            return $real->createFromExtraction(...$arguments);
        });
        $this->app->instance(SongVideoService::class, $songs);
    }

    private function runChain(): void
    {
        $this->queueChain();
        $this->work();
    }

    private function queueChain(): void
    {
        $processingId = $this->run->processing_id;
        $chain = Bus::chain([
            new AutoPublishServiceSection($this->section->id),
            new PublishWeeklySermon($this->run),
            new CleanupTemporaryFiles($this->run),
        ])->catch(static function (\Throwable $exception) use ($processingId): void {
            app(ProcessingRunFailureHandler::class)->handle($processingId, $exception, ProcessingRunFailureHandler::PROFILE_LIVESTREAM);
        });
        ProcessingRunAttempt::dispatching($this->run, static fn () => $chain->dispatch());
    }

    private function work(bool $once = false): void
    {
        $this->artisan('queue:work', [
            'connection' => 'database',
            '--queue' => implode(',', DB::table('jobs')->distinct()->pluck('queue')->all()),
            '--sleep' => 0,
            '--memory' => 0,
            $once ? '--once' : '--stop-when-empty' => true,
        ]);
        $this->assertSame($once ? 1 : 0, DB::table('jobs')->count());
    }
}
