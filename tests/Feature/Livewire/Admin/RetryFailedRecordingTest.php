<?php

declare(strict_types=1);

namespace Tests\Feature\Livewire\Admin;

use App\Enums\ProcessingStatus;
use App\Enums\ProcessingStep;
use App\Enums\SermonService;
use App\Enums\UploadState;
use App\Livewire\Admin\ChurchServices\ShowChurchService;
use App\Livewire\Admin\MediaUpload;
use App\Models\ChurchService;
use App\Models\MediaProcessingLog;
use App\Models\User;
use App\Services\Import\ImportIngressGate;
use App\Services\Processing\MediaProcessingRunTransitionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

/** The maintainer's decision of 1 January 2027: a retry button, shown only on failed recordings (#1506). */
class RetryFailedRecordingTest extends TestCase
{
    use RefreshDatabase;

    private ChurchService $service;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->actingAs(User::factory()->crockenhillAdmin()->create());
        $this->service = ChurchService::factory()->create(['date' => '2026-12-06', 'service' => SermonService::Morning]);
    }

    #[Test]
    public function a_failed_recording_is_retried_from_its_service_page(): void
    {
        $run = $this->failedRun();

        $this->servicePage()
            ->assertSeeHtml("retryRecording({$run->id})")
            ->call('retryRecording', $run->id)
            ->assertDispatched('notify', type: 'success', message: 'Processing has started again.')
            ->assertDontSeeHtml("retryRecording({$run->id})");

        $this->assertSame(ProcessingStatus::Pending, $run->refresh()->status);
        $this->assertCount(1, Queue::pushedJobs());
    }

    #[Test]
    #[TestWith(['completed'])]
    #[TestWith(['processing'])]
    #[TestWith(['cancelled'])]
    #[TestWith(['held'])]
    #[TestWith(['excluded'])]
    public function a_recording_that_has_not_failed_has_no_button_and_cannot_be_retried(string $state): void
    {
        $run = $this->failedRun();

        match ($state) {
            'held' => app(MediaProcessingRunTransitionService::class)->markForManualReview($run, 'sermon_composition_review', 'Which parts are the sermon?'),
            'excluded' => $run->putExclusion(MediaProcessingLog::EXCLUSION_REASON_NO_SERMON_IN_SOURCE, []),
            default => $run->update(['status' => $state]),
        };
        $status = $run->refresh()->status;

        $this->servicePage()
            ->assertDontSeeHtml("retryRecording({$run->id})")
            ->call('retryRecording', $run->id)
            ->assertDispatched('notify', type: 'error', message: 'Nothing has been started: this recording is no longer marked as failed.');

        $this->assertSame($status, $run->refresh()->status);
        Queue::assertNothingPushed();
    }

    #[Test]
    public function pressing_it_twice_starts_the_run_once(): void
    {
        $run = $this->failedRun();
        $openInAnotherTab = $this->servicePage();

        $this->servicePage()->call('retryRecording', $run->id);
        $openInAnotherTab->call('retryRecording', $run->id)->assertDispatched('notify', type: 'error');

        $this->assertCount(1, Queue::pushedJobs());
        $this->assertSame(1, $run->refresh()->chain_attempt);
    }

    #[Test]
    public function the_page_says_why_a_retry_did_not_start(): void
    {
        $run = $this->failedRun();
        $lock = Cache::lock('processing-retry:'.$run->processing_id, 120);
        $lock->get();

        $this->servicePage()
            ->call('retryRecording', $run->id)
            ->assertDispatched('notify', type: 'error', message: 'Another retry of this run is being started.');
        $lock->release();

        app(ImportIngressGate::class)->block('historic-import-1', 'Historic archive import window');
        $this->servicePage()
            ->call('retryRecording', $run->id)
            ->assertDispatched('notify', type: 'error', message: 'Nothing has been started: recordings are paused for a scheduled archive import. Try again once it has finished.');

        $this->assertSame(ProcessingStatus::Failed, $run->refresh()->status);
        Queue::assertNothingPushed();
    }

    #[Test]
    public function a_recording_of_another_service_is_not_retried(): void
    {
        $run = $this->failedRun(['extracted_date' => '2026-11-29']);

        $this->servicePage()->call('retryRecording', $run->id)->assertDispatched('notify', type: 'error');

        Queue::assertNothingPushed();
    }

    #[Test]
    public function only_an_admin_can_retry(): void
    {
        $run = $this->failedRun();
        $page = $this->servicePage();
        $uploadPage = $this->uploadPage($run);

        $this->actingAs(User::factory()->create());
        $page->call('retryRecording', $run->id)->assertForbidden();
        $uploadPage->call('retryProcessing')->assertForbidden();

        Queue::assertNothingPushed();
    }

    #[Test]
    public function a_failed_upload_is_retried_from_the_upload_page(): void
    {
        $run = MediaProcessingLog::factory()->audio()->failed()->create(['current_step' => 'audio_validation_complete']);

        $this->uploadPage($run)
            ->assertSeeHtml('wire:click="retryProcessing"')
            ->call('retryProcessing')
            ->assertSet('status', UploadState::Processing)
            ->assertDontSeeHtml('wire:click="retryProcessing"');

        $this->assertSame(ProcessingStatus::Pending, $run->refresh()->status);
        $this->assertCount(1, Queue::pushedJobs());
    }

    #[Test]
    public function the_upload_page_says_why_a_retry_did_not_start(): void
    {
        $run = MediaProcessingLog::factory()->audio()->failed()->create();
        $page = $this->uploadPage($run);
        $lock = Cache::lock('processing-retry:'.$run->processing_id, 120);
        $lock->get();

        $page->call('retryProcessing')
            ->assertSet('status', UploadState::Failed)
            ->assertSee('Another retry of this run is being started.');

        $lock->release();
        Queue::assertNothingPushed();
    }

    /** @param  array<string, mixed>  $attributes */
    private function failedRun(array $attributes = []): MediaProcessingLog
    {
        return MediaProcessingLog::factory()->livestream()->failed()->create([
            'current_step' => ProcessingStep::Segmenting->value,
            'extracted_date' => '2026-12-06',
            'extracted_service' => SermonService::Morning,
            ...$attributes,
        ]);
    }

    /** @return Testable<ShowChurchService> */
    private function servicePage(): Testable
    {
        return Livewire::test(ShowChurchService::class, ['churchService' => $this->service]);
    }

    /** @return Testable<MediaUpload> */
    private function uploadPage(MediaProcessingLog $run): Testable
    {
        return Livewire::test(MediaUpload::class)
            ->set('processingId', $run->processing_id)
            ->set('status', UploadState::Failed);
    }
}
