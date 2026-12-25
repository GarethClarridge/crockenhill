<?php

declare(strict_types=1);

namespace Tests\Feature\MediaProcessing;

use App\Data\ProcessingResult;
use App\Enums\ProcessingStatus;
use App\Enums\SermonPublicationState;
use App\Enums\SermonService;
use App\Enums\SermonSourceType;
use App\Enums\ServiceSectionSongMatchType;
use App\Jobs\CreateSermonRecord;
use App\Jobs\IdentifySpeaker;
use App\Jobs\SubmitToProcessing;
use App\Jobs\ValidateAudioFile;
use App\Livewire\Admin\ChurchServices\ListHeldSermonRuns;
use App\Livewire\Admin\SermonSegmentReview;
use App\Mail\ManualReviewRequired;
use App\Models\ChurchService;
use App\Models\MediaProcessingLog;
use App\Models\Sermon;
use App\Models\ServiceSection;
use App\Models\User;
use App\Services\ChurchService\ProcessingRunSupersessionService;
use App\Services\Processing\MediaValidationService;
use App\Services\Processing\ProcessingRunOrchestrator;
use App\Services\Processing\UnifiedMediaProcessor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

/**
 * A second recording of a service used to replace the sermon on the website as soon as it was cut (#1514).
 */
class PublicSermonProtectionTest extends TestCase
{
    use RefreshDatabase;

    private const string DATE = '2026-12-20';

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake((string) config('media-processing.storage.sermon_disk'));
        Storage::fake('local');
        Mail::fake();
        Bus::fake();
    }

    #[Test]
    #[TestWith(['audio'])]
    #[TestWith(['video'])]
    public function an_upload_for_a_service_with_a_public_sermon_waits_for_a_person_before_any_work(string $type): void
    {
        $sermon = $this->publicSermon();

        $run = $this->runOf($this->upload($type));

        Bus::assertNothingDispatched();
        $this->assertHeld($run);
        $this->assertStringContainsString($sermon->title, (string) $run->error_message);
        $this->assertEquals($sermon->getAttributes(), $sermon->fresh()?->getAttributes());
        Mail::assertQueued(ManualReviewRequired::class, 1);
        $this->asAdmin(ListHeldSermonRuns::class)
            ->assertSee('Service already has a sermon')
            ->assertSee('Choose which recording to use')
            ->assertSeeHtml(route('admin.recordings.sermon-segment', $run->processing_id));
    }

    #[Test]
    public function a_whole_service_recording_waits_too(): void
    {
        $this->publicSermon();
        $run = $this->newRun('livestream');

        app(ProcessingRunOrchestrator::class)->start($run);

        Bus::assertNothingDispatched();
        Bus::assertNothingBatched();
        $this->assertHeld($run);
    }

    #[Test]
    public function an_upload_goes_ahead_when_there_is_no_public_recording_to_replace(): void
    {
        $this->publicSermon(['audio_file_path' => null]);
        $this->publicSermon(['publication_state' => SermonPublicationState::Quarantined]);
        $this->publicSermon(['service' => SermonService::Evening]);

        $this->assertSame(ProcessingStatus::Pending, $this->runOf($this->upload())->status);
        Bus::assertDispatched(ValidateAudioFile::class);
    }

    #[Test]
    public function a_sermon_that_a_running_job_is_about_to_publish_is_protected(): void
    {
        $first = MediaProcessingLog::factory()->livestream()->processing()->create();
        $this->publicSermon([
            'publication_state' => SermonPublicationState::Quarantined,
            'recording_metadata' => ['publication_gate' => ['state' => 'awaiting', 'processing_id' => $first->processing_id]],
        ]);

        $this->assertHeld($this->runOf($this->upload()));
    }

    /** The archive import names its own job key, and its manifest decides what replaces what. */
    #[Test]
    public function a_caller_that_names_its_own_job_key_is_not_asked(): void
    {
        $this->publicSermon();

        $run = $this->runOf($this->upload(options: ['dedup_key' => 'its-own-key']));

        $this->assertSame(ProcessingStatus::Pending, $run->status);
        $this->assertArrayNotHasKey('sermon_replacement', $run->processing_metadata?->toArray() ?? []);
        Bus::assertDispatched(ValidateAudioFile::class);
    }

    #[Test]
    public function choosing_to_process_a_file_again_is_a_choice(): void
    {
        $this->publicSermon();

        $this->assertSame(ProcessingStatus::Pending, $this->runOf($this->upload(options: ['process_again' => true]))->status);
    }

    #[Test]
    public function a_retry_is_a_choice_unless_there_are_two_sermons_to_choose_between(): void
    {
        $this->publicSermon();
        $run = $this->runOf($this->upload());

        $this->assertTrue(app(ProcessingRunOrchestrator::class)->retry($run)->success);
        $this->assertSame(ProcessingStatus::Pending, $run->refresh()->status);
        Bus::assertDispatched(ValidateAudioFile::class);

        $this->publicSermon(['title' => 'The Second Sermon']);
        $this->assertHeld($other = $this->runOf($this->upload(content: 'another file')));
        app(ProcessingRunOrchestrator::class)->retry($other);
        $this->assertHeld($other);
        $this->assertStringContainsString('The Second Sermon', (string) $other->error_message);
    }

    #[Test]
    public function a_person_can_choose_the_new_recording_for_either_of_two_sermons(): void
    {
        $first = $this->publicSermon(['title' => 'The First Sermon']);
        $second = $this->publicSermon(['title' => 'The Second Sermon']);
        $run = $this->runOf($this->upload());

        $this->asAdmin(SermonSegmentReview::class, ['processingLog' => $run])
            ->assertSee('Choose which recording to use')
            ->assertSee('The First Sermon')
            ->assertSee('The Second Sermon')
            ->call('replaceSermon', $second->id)
            ->assertDispatched('notify', type: 'success')
            ->assertSee('You chose this recording');

        Bus::assertDispatched(ValidateAudioFile::class);
        $this->assertSame(ProcessingStatus::Pending, $run->refresh()->status);

        $this->job(new CreateSermonRecord($run));

        $this->assertSame($run->source_file_path, $second->fresh()?->audio_file_path);
        $this->assertSame('sermons/public.mp3', $first->fresh()?->audio_file_path);
        $this->assertSame($second->id, $run->refresh()->sermon_id);
    }

    #[Test]
    public function a_person_can_keep_the_sermon_the_website_has(): void
    {
        $sermon = $this->publicSermon();
        $run = $this->runOf($this->upload());

        $page = $this->asAdmin(SermonSegmentReview::class, ['processingLog' => $run])
            ->call('keepSermon')
            ->assertDispatched('notify', type: 'success')
            ->assertSee('You kept the sermon the service already had');

        $this->assertSame(ProcessingStatus::Cancelled, $run->refresh()->status);
        $this->assertEquals($sermon->getAttributes(), $sermon->fresh()?->getAttributes());
        Bus::assertNothingDispatched();
        $this->asAdmin(ListHeldSermonRuns::class)->assertSee('No runs are held for sermon review');

        $page->call('replaceSermon', $sermon->id)->assertDispatched('notify', type: 'error');
        $this->assertSame(ProcessingStatus::Cancelled, $run->refresh()->status);
    }

    #[Test]
    public function a_sound_only_recording_cannot_be_chosen_over_a_sermon_with_video(): void
    {
        $sermon = $this->publicSermon(['video_file_path' => 'sermons/public.mp4']);
        $run = $this->runOf($this->upload());

        $this->asAdmin(SermonSegmentReview::class, ['processingLog' => $run])
            ->assertSee('so it cannot replace it')
            ->assertDontSee('Replace this sermon')
            ->call('replaceSermon', $sermon->id)
            ->assertDispatched('notify', type: 'error');

        $this->assertHeld($run);
    }

    /** Two recordings sent at the same time: the first can be published while the second is processed. */
    #[Test]
    public function a_sermon_published_while_the_run_was_working_is_still_not_replaced(): void
    {
        $audio = $this->runOf($this->upload());
        $livestream = $this->newRun('livestream', ['audio_file_path' => 'sermons/new.mp3', 'sermon_start_time' => 100, 'sermon_end_time' => 1900]);
        $sermon = $this->publicSermon();

        $this->job((new CreateSermonRecord($audio))->chain([new IdentifySpeaker($audio)]));
        $this->job((new SubmitToProcessing($livestream))->chain([new IdentifySpeaker($livestream)]));

        $this->assertHeld($audio);
        $this->assertHeld($livestream);
        $this->assertEquals($sermon->getAttributes(), $sermon->fresh()?->getAttributes());
        $this->assertSame(1, Sermon::query()->count());
        Bus::assertNotDispatched(IdentifySpeaker::class);
    }

    #[Test]
    public function a_run_that_may_not_replace_the_sermon_does_not_take_the_services_songs_either(): void
    {
        $service = ChurchService::factory()->create(['date' => self::DATE, 'service' => SermonService::Morning]);
        $used = MediaProcessingLog::factory()->livestream()->completed()->create($this->identity($service));
        $this->publicSermon(['livestream_processing_id' => $used->processing_id, 'source_type' => SermonSourceType::Livestream]);
        $second = $this->newRun('livestream', $this->identity($service));
        ServiceSection::factory()->for($used, 'processingLog')->create();
        ServiceSection::factory()->for($second, 'processingLog')->create(['song_match_type' => ServiceSectionSongMatchType::Confirmed]);

        $result = app(ProcessingRunSupersessionService::class)->reconcile($service);
        $this->assertTrue($used->is($result['winner']));

        app(ProcessingRunOrchestrator::class)->start($second);
        $this->assertNotNull($second->refresh()->superseded_at);
        $this->assertSame([$second->id], MediaProcessingLog::query()->awaitingManualSermonReview()->pluck('id')->all());
        $this->assertSame([$second->id], MediaProcessingLog::query()->withUnresolvedReviewObligation()->whereKey($second->id)->pluck('id')->all());
    }

    /** @param array<string, mixed> $options */
    private function upload(string $type = 'audio', array $options = [], string $content = 'a recording'): ProcessingResult
    {
        $this->mock(MediaValidationService::class)->shouldIgnoreMissing();
        $file = $type === 'audio'
            ? UploadedFile::fake()->createWithContent('sermon.mp3', $content)
            : UploadedFile::fake()->createWithContent('sermon.mp4', $content);

        return app(UnifiedMediaProcessor::class)->process($type, $file, null, $options, SermonService::Morning, self::DATE);
    }

    private function runOf(ProcessingResult $result): MediaProcessingLog
    {
        $this->assertTrue($result->success, $result->message);

        return MediaProcessingLog::query()->where('processing_id', $result->processingId)->firstOrFail();
    }

    /** @param array<string, mixed> $attributes */
    private function newRun(string $type, array $attributes = []): MediaProcessingLog
    {
        return MediaProcessingLog::factory()->{$type}()->pending()->create([
            'extracted_date' => self::DATE,
            'extracted_service' => SermonService::Morning,
            'processing_metadata' => ['sermon_replacement' => ['replace' => null]],
            ...$attributes,
        ]);
    }

    /** @return array<string, mixed> */
    private function identity(ChurchService $service): array
    {
        return ['church_service_id' => $service->id, 'extracted_date' => self::DATE, 'extracted_service' => SermonService::Morning];
    }

    /** @param array<string, mixed> $attributes */
    private function publicSermon(array $attributes = []): Sermon
    {
        return Sermon::factory()->create([
            'date' => self::DATE,
            'service' => SermonService::Morning,
            'audio_file_path' => 'sermons/public.mp3',
            ...$attributes,
        ])->refresh();
    }

    private function assertHeld(MediaProcessingLog $run): void
    {
        $run->refresh();
        $this->assertSame(ProcessingStatus::Failed, $run->status);
        $this->assertSame('manual_review_required', $run->current_step);
        $this->assertSame('sermon_replacement_choice', $run->manualReviewMetadata()['reason_code'] ?? null);
    }

    private function job(object $job): void
    {
        $this->app->call([$job, 'handle']);
    }

    /** @param array<string, mixed> $parameters */
    private function asAdmin(string $component, array $parameters = []): Testable
    {
        return Livewire::actingAs(User::factory()->admin()->create())->test($component, $parameters);
    }
}
