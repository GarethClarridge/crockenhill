<?php

declare(strict_types=1);

namespace Tests\Feature\MediaProcessing;

use App\Actions\FlagSermonRecutShortening;
use App\Data\ProcessingResult;
use App\Enums\ApiTokenAbility;
use App\Enums\ProcessingStatus;
use App\Enums\SermonPublicationState;
use App\Enums\SermonService;
use App\Enums\SermonSourceType;
use App\Enums\ServiceSectionSongMatchType;
use App\Enums\TalkType;
use App\Jobs\CreateSermonRecord;
use App\Jobs\ExtractSermon;
use App\Jobs\IdentifySpeaker;
use App\Jobs\PublishWeeklySermon;
use App\Jobs\StoreSermonVideo;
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
use App\Services\Media\Audio\TranscriptStorageService;
use App\Services\Processing\MediaValidationService;
use App\Services\Processing\ProcessingRunFailureHandler;
use App\Services\Processing\ProcessingRunOrchestrator;
use App\Services\Processing\UnifiedMediaProcessor;
use App\Services\Sermon\BetterSermonRecording;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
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
            ->assertSee('Service already has a recording')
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
    public function an_upload_goes_ahead_when_there_is_no_recording_to_replace(): void
    {
        $this->publicSermon(['audio_file_path' => null]);
        $this->publicSermon(['service' => SermonService::Evening]);
        $this->newRun('audio', ['status' => ProcessingStatus::Failed]);
        $this->newRun('audio', ['status' => ProcessingStatus::Cancelled]);
        $this->newRun('audio', ['extracted_service' => SermonService::Evening]);

        $this->assertSame(ProcessingStatus::Pending, $this->runOf($this->upload())->status);
        Bus::assertDispatched(ValidateAudioFile::class);
    }

    #[Test]
    #[TestWith([ProcessingStatus::Pending])]
    #[TestWith([ProcessingStatus::Processing])]
    public function a_sermon_that_a_running_job_is_about_to_publish_is_protected(ProcessingStatus $status): void
    {
        $first = MediaProcessingLog::factory()->livestream()->state(['status' => $status])->create();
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

    /** Only the upload page asks a person, so only it may answer. */
    #[Test]
    public function processing_a_file_again_is_a_choice_only_when_the_upload_page_says_so(): void
    {
        $this->publicSermon();

        $this->assertHeld($this->runOf($this->upload(options: ['process_again' => true])));
        $this->assertSame(ProcessingStatus::Pending, $this->runOf($this->upload(options: ['process_again' => true, 'replace_sermon' => true]))->status);
    }

    #[Test]
    public function a_script_cannot_choose_through_the_api(): void
    {
        $sermon = $this->publicSermon();
        $this->mock(MediaValidationService::class)->shouldIgnoreMissing();
        Sanctum::actingAs(User::factory()->admin()->create(), [ApiTokenAbility::MediaProcess->value]);

        $this->postJson('/api/media/audio', [
            'file' => UploadedFile::fake()->createWithContent('2026-12-20 AM.mp3', 'a recording'),
            'process_again' => true,
            'replace_sermon' => true,
        ])->assertStatus(202);
        $this->assertHeld($run = MediaProcessingLog::query()->sole());
        $this->assertNull($run->processing_metadata?->toArray()['sermon_replacement']['replace'] ?? null);
        $before = $run->fresh()?->getAttributes();

        $retry = $this->postJson("/api/media/processing/{$run->processing_id}/retry")
            ->assertStatus(422)
            ->assertJsonPath('success', false);
        $this->assertStringContainsString(route('admin.recordings.sermon-segment', $run->processing_id), (string) $retry->json('message'));

        $this->assertSame($before, $run->fresh()?->getAttributes());
        $this->assertEquals($sermon->getAttributes(), $sermon->fresh()?->getAttributes());
        Bus::assertNothingDispatched();
        Mail::assertQueued(ManualReviewRequired::class, 1);
    }

    #[Test]
    #[TestWith(['audio', 'validating'])]
    #[TestWith(['audio', 'creating_sermon_record'])]
    #[TestWith(['audio', 'transcribing_audio'])]
    #[TestWith(['livestream', 'rms_generation'])]
    #[TestWith(['livestream', 'transcribe_full_service'])]
    #[TestWith(['livestream', 'detect_service_structure'])]
    #[TestWith(['livestream', 'sermon_submitted'])]
    #[TestWith(['livestream', 'preparing_section_publication_candidates'])]
    public function a_retry_leaves_an_unasked_question_open_whichever_step_it_resumes_from(string $type, string $step): void
    {
        $run = $this->newRun($type, ['status' => ProcessingStatus::Failed, 'current_step' => $step]);
        $this->assertTrue(app(ProcessingRunOrchestrator::class)->retry($run)->success);
        $this->assertSame(['replace' => null], $run->refresh()->processing_metadata?->toArray()['sermon_replacement'] ?? null);

        Bus::fake();
        $this->publicSermon();
        $run->update(['status' => ProcessingStatus::Failed, 'current_step' => $step]);
        $this->assertFalse(app(ProcessingRunOrchestrator::class)->retry($run)->success);

        $this->assertHeld($run);
        $this->assertNull($run->processing_metadata?->toArray()['sermon_replacement']['replace'] ?? null);
        Bus::assertNothingDispatched();
        Bus::assertNothingBatched();
    }

    #[Test]
    public function a_retry_keeps_the_answer_that_the_new_recording_replaces_the_sermon(): void
    {
        $choice = ['replace' => true, 'sermon_id' => $this->publicSermon()->id, 'chosen_by_user_id' => 5];
        $run = $this->newRun('audio', [
            'status' => ProcessingStatus::Failed,
            'current_step' => 'validating',
            'processing_metadata' => ['sermon_replacement' => $choice],
        ]);

        $this->assertTrue(app(ProcessingRunOrchestrator::class)->retry($run)->success);

        $this->assertSame($choice, $run->refresh()->processing_metadata?->toArray()['sermon_replacement'] ?? null);
        Bus::assertDispatched(ValidateAudioFile::class);
    }

    #[Test]
    #[TestWith(['audio'])]
    #[TestWith(['livestream'])]
    public function a_retry_after_keeping_the_sermon_asks_again_before_any_work(string $type): void
    {
        $sermon = $this->publicSermon();
        $run = $this->newRun($type);
        app(ProcessingRunOrchestrator::class)->start($run);
        $this->asAdmin(SermonSegmentReview::class, ['processingLog' => $run])->call('keepSermon');

        $this->assertFalse(app(ProcessingRunOrchestrator::class)->retry($run->refresh())->success);

        $this->assertHeld($run);
        Bus::assertNothingDispatched();
        Bus::assertNothingBatched();
        $this->assertEquals($sermon->getAttributes(), $sermon->fresh()?->getAttributes());
        $this->asAdmin(SermonSegmentReview::class, ['processingLog' => $run])->assertSee('Replace this sermon');
        $this->asAdmin(ListHeldSermonRuns::class)->assertSee('Choose which recording to use');
    }

    /** With the sermon it asked about gone, there is nothing left to choose. */
    #[Test]
    #[TestWith([false])]
    #[TestWith([true])]
    public function a_retry_goes_ahead_once_the_sermon_is_gone(bool $kept): void
    {
        $sermon = $this->publicSermon();
        $run = $this->runOf($this->upload());
        if ($kept) {
            $this->asAdmin(SermonSegmentReview::class, ['processingLog' => $run])->call('keepSermon');
        }
        $sermon->delete();

        $this->assertTrue(app(ProcessingRunOrchestrator::class)->retry($run->refresh())->success);

        $this->assertSame(ProcessingStatus::Pending, $run->refresh()->status);
        $this->assertNull($run->superseded_at);
        Bus::assertDispatched(ValidateAudioFile::class);
    }

    #[Test]
    #[TestWith([true])]
    #[TestWith([false])]
    public function a_choice_never_reaches_a_sermon_of_another_service(bool $otherServiceHasASermon): void
    {
        $chosen = $this->publicSermon();
        $run = $this->runOf($this->upload());
        $this->asAdmin(SermonSegmentReview::class, ['processingLog' => $run])->call('replaceSermon', $chosen->id);
        $other = $otherServiceHasASermon ? $this->publicSermon(['service' => SermonService::Evening]) : null;
        $run->refresh()->update(['extracted_service' => SermonService::Evening]);

        $this->job(new CreateSermonRecord($run));

        $this->assertEquals($chosen->getAttributes(), $chosen->fresh()?->getAttributes());
        if ($other instanceof Sermon) {
            $this->assertHeld($run);
            $this->assertEquals($other->getAttributes(), $other->fresh()?->getAttributes());
        } else {
            $this->assertNotContains($run->refresh()->sermon_id, [null, $chosen->id]);
        }
    }

    #[Test]
    public function a_replacement_that_fails_gives_the_website_its_sermon_back(): void
    {
        $transcripts = app(TranscriptStorageService::class);
        $first = MediaProcessingLog::factory()->livestream()->completed()->create();
        $sermon = $this->publicSermon(['video_file_path' => 'sermons/old/video.mp4', 'livestream_processing_id' => $first->processing_id]);
        $sermon->update(['transcript_file_path' => $transcripts->storeTranscript($sermon->id, 'The old words')]);
        $sermon->refresh();
        $disk = Storage::disk((string) config('media-processing.storage.sermon_disk'));
        $disk->put('sermons/new.mp3', 'new sound');
        $disk->put("sermons/{$sermon->id}/video.mp4", 'old video');
        Storage::disk((string) config('media-processing.storage.temp_disk'))->put('temp/new.mp4', $newVideo = "\x00\x00\x00\x18ftypmp42\x00\x00\x00\x00mp42isom");
        $run = $this->newRun('livestream', [
            'audio_file_path' => 'sermons/new.mp3',
            'video_file_path' => 'temp/new.mp4',
            'sermon_start_time' => 100,
            'sermon_end_time' => 1900,
            'processing_metadata' => ['sermon_replacement' => ['replace' => true, 'sermon_id' => $sermon->id]],
        ]);

        $this->job(new SubmitToProcessing($run));
        $this->assertSame('sermons/new.mp3', $sermon->fresh()?->audio_file_path);
        $this->assertSame('sermons/old/video.mp4', $sermon->fresh()?->video_file_path, 'The website never points at a working file.');

        $this->job(new StoreSermonVideo($run->refresh()));
        $stored = (string) $sermon->fresh()?->video_file_path;
        $this->assertSame($newVideo, $disk->get($stored));
        $this->assertSame('old video', $disk->get("sermons/{$sermon->id}/video.mp4"));
        $transcripts->storeTranscript($sermon->id, 'The new words');

        app(ProcessingRunFailureHandler::class)->handle($run->processing_id, new \RuntimeException('No answer'), ProcessingRunFailureHandler::PROFILE_LIVESTREAM);

        $this->assertEquals(
            Arr::except($sermon->getAttributes(), 'updated_at'),
            Arr::except($sermon->fresh()?->getAttributes() ?? [], 'updated_at'),
        );
        $this->assertSame('The old words', $transcripts->getTranscript($sermon->id));
        $this->assertSame(ProcessingStatus::Failed, $run->refresh()->status);
        $this->assertNull($run->sermon_id);

        $run->update(['current_step' => 'analyzing_transcript_failed']);
        $this->assertTrue(app(ProcessingRunOrchestrator::class)->retry($run)->success);
        Bus::assertDispatched(ExtractSermon::class);
    }

    #[Test]
    public function a_cancelled_sound_replacement_gives_the_sermon_back_and_can_be_retried(): void
    {
        $sermon = $this->publicSermon();
        $run = $this->newRun('audio', ['processing_metadata' => ['sermon_replacement' => ['replace' => true, 'sermon_id' => $sermon->id]]]);
        $this->job(new CreateSermonRecord($run));
        $this->assertNotSame('sermons/public.mp3', $sermon->fresh()?->audio_file_path);

        app(ProcessingRunOrchestrator::class)->cancel($run->refresh());

        $this->assertSame('sermons/public.mp3', $sermon->fresh()?->audio_file_path);
        $this->assertTrue(app(ProcessingRunOrchestrator::class)->retry($run->refresh())->success);
        Bus::assertDispatched(CreateSermonRecord::class);
    }

    #[Test]
    public function a_step_that_was_running_when_the_replacement_was_cancelled_does_not_change_the_sermon(): void
    {
        $transcripts = app(TranscriptStorageService::class);
        $sermon = $this->publicSermon();
        $sermon->update(['transcript_file_path' => $transcripts->storeTranscript($sermon->id, 'The old words')]);
        $run = $this->newRun('audio', ['processing_metadata' => ['sermon_replacement' => ['replace' => true, 'sermon_id' => $sermon->id]]]);
        $this->job(new CreateSermonRecord($run));
        app(ProcessingRunOrchestrator::class)->cancel($run->refresh());

        $transcripts->storeTranscript($sermon->id, 'The new words');
        $sermon->fresh()?->update(['summary' => 'About the new words']);
        $this->job(new PublishWeeklySermon($run->refresh()));

        $this->assertSame('The old words', $transcripts->getTranscript($sermon->id));
        $this->assertSame($sermon->summary, $sermon->fresh()?->summary);

        $sermon->fresh()?->update(['title' => 'Corrected later']);
        app(ProcessingRunOrchestrator::class)->cancel($run->refresh());
        $this->job(new PublishWeeklySermon($run->refresh()));
        $this->assertSame('Corrected later', $sermon->fresh()?->title);
    }

    /** By then the new recording is complete, and only the email and the tidying up are left. */
    #[Test]
    public function a_failure_after_the_publishing_step_leaves_the_new_recording_in_place(): void
    {
        $sermon = $this->publicSermon();
        $run = $this->newRun('audio', ['processing_metadata' => ['sermon_replacement' => ['replace' => true, 'sermon_id' => $sermon->id]]]);
        $this->job(new CreateSermonRecord($run));
        $this->job(new PublishWeeklySermon($run->refresh()));

        app(ProcessingRunFailureHandler::class)->handle($run->processing_id, new \RuntimeException('No email'), ProcessingRunFailureHandler::PROFILE_AUDIO);

        $this->assertSame($run->source_file_path, $sermon->fresh()?->audio_file_path);
        $this->assertSame($sermon->id, $run->refresh()->sermon_id);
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

        $this->get(route('admin.recordings.sermon-segment', $run->processing_id))->assertOk()->assertSee('You kept the sermon');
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

    #[Test]
    public function a_choice_the_queue_refuses_can_be_made_again(): void
    {
        $sermon = $this->publicSermon();
        $run = $this->runOf($this->upload());
        Bus::shouldReceive('chain')->once()->andThrow(new \RuntimeException('Queue unavailable'));

        $this->asAdmin(SermonSegmentReview::class, ['processingLog' => $run])
            ->call('replaceSermon', $sermon->id)
            ->assertDispatched('notify', type: 'error')
            ->assertSee('Replace this sermon');

        $this->assertHeld($run);
        $this->assertStringContainsString($sermon->title, (string) $run->error_message);
    }

    /** The check that stops a much shorter sermon replacing a longer one was skipped with two sermons. */
    #[Test]
    public function the_length_check_measures_the_chosen_one_of_two_sermons(): void
    {
        $this->publicSermon();
        $chosen = $this->publicSermon(['audio_file_path' => 'sermons/chosen.mp3']);
        $run = $this->newRun('livestream', ['processing_metadata' => ['sermon_replacement' => ['replace' => true, 'sermon_id' => $chosen->id]]]);

        $this->assertSame($chosen->id, app(FlagSermonRecutShortening::class)->measureIncumbent($run)['sermon_id'] ?? null);
    }

    /** A queued step that runs twice must not be stopped by the sermon it made the first time. */
    #[Test]
    public function a_repeated_step_is_not_held_for_the_runs_own_sermon(): void
    {
        $run = $this->runOf($this->upload());
        $this->publicSermon([
            'publication_state' => SermonPublicationState::Quarantined,
            'recording_metadata' => ['publication_gate' => ['state' => 'awaiting', 'processing_id' => $run->processing_id]],
        ]);

        $this->job(new CreateSermonRecord($run));

        $this->assertNotNull($run->refresh()->sermon_id);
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

    /** A talk published before the sermon is cut does not make the public sermon the run's to replace (32823). */
    #[Test]
    public function a_run_that_has_only_published_a_talk_still_waits_before_replacing_the_public_sermon(): void
    {
        $livestream = $this->newRun('livestream', ['audio_file_path' => 'sermons/new.mp3', 'sermon_start_time' => 100, 'sermon_end_time' => 1900]);
        $sermon = $this->publicSermon();
        $talk = $this->publicSermon([
            'audio_file_path' => 'sermons/talk.mp3',
            'content_type' => TalkType::PartnerUpdate,
            'livestream_processing_id' => $livestream->processing_id,
        ]);

        $this->job(new SubmitToProcessing($livestream));

        $this->assertHeld($livestream);
        $this->assertEquals($sermon->getAttributes(), $sermon->fresh()?->getAttributes());
        $this->assertEquals($talk->getAttributes(), $talk->fresh()?->getAttributes());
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

    #[Test]
    #[TestWith(['audio'])]
    #[TestWith(['livestream'])]
    public function a_sermon_that_is_not_public_is_asked_about_before_any_work_too(string $type): void
    {
        $sermon = $this->privateSermon();
        $run = $this->newRun($type);

        app(ProcessingRunOrchestrator::class)->start($run);

        $this->assertHeld($run);
        Bus::assertNothingDispatched();
        Bus::assertNothingBatched();
        Mail::assertQueued(ManualReviewRequired::class, 1);
        $this->assertEquals($sermon->getAttributes(), $sermon->fresh()?->getAttributes());
        $this->asAdmin(SermonSegmentReview::class, ['processingLog' => $run])
            ->assertSee('Not on the website')
            ->assertSee('Replace this sermon')
            ->assertSee('Keep the current sermon');
    }

    #[Test]
    public function a_person_says_which_of_two_sermons_that_are_not_public_is_meant(): void
    {
        $first = $this->privateSermon(['title' => 'The First Sermon']);
        $second = $this->privateSermon(['title' => 'The Second Sermon']);
        $run = $this->runOf($this->upload());

        $this->assertHeld($run);
        $this->asAdmin(SermonSegmentReview::class, ['processingLog' => $run])
            ->assertSee('The First Sermon')
            ->call('replaceSermon')
            ->assertDispatched('notify', type: 'error')
            ->call('replaceSermon', $second->id)
            ->assertDispatched('notify', type: 'success');
        $this->job(new CreateSermonRecord($run->refresh()));

        $this->assertSame($run->source_file_path, $second->fresh()?->audio_file_path);
        $this->assertSame('sermons/public.mp3', $first->fresh()?->audio_file_path);
    }

    /** With no sermon yet, the question is about the recording itself. */
    #[Test]
    #[TestWith([ProcessingStatus::Completed, 'completed'])]
    #[TestWith([ProcessingStatus::Failed, 'manual_review_required'])]
    public function a_recording_with_no_sermon_is_asked_about_before_any_work(ProcessingStatus $status, string $step): void
    {
        $this->newRun('livestream', ['status' => $status, 'current_step' => $step, 'original_filename' => 'first.mp4']);
        $run = $this->runOf($this->upload());

        $this->assertHeld($run);
        Bus::assertNothingDispatched();
        $this->asAdmin(SermonSegmentReview::class, ['processingLog' => $run])
            ->assertSee('first.mp4')
            ->assertSee('Keep the other recording')
            ->call('replaceSermon')
            ->assertDispatched('notify', type: 'success');

        $this->assertSame(ProcessingStatus::Pending, $run->refresh()->status);
        Bus::assertDispatched(ValidateAudioFile::class);
    }

    #[Test]
    public function a_person_can_keep_the_other_recording(): void
    {
        $other = $this->newRun('livestream', ['status' => ProcessingStatus::Completed]);
        $run = $this->runOf($this->upload());

        $this->asAdmin(SermonSegmentReview::class, ['processingLog' => $run])->call('keepSermon')->assertDispatched('notify', type: 'success');

        $this->assertSame(ProcessingStatus::Cancelled, $run->refresh()->status);
        $this->assertSame($other->id, $run->superseded_by_processing_log_id);
    }

    /** The first upload goes on, and could write to the sermon after the one chosen over it. */
    #[Test]
    #[TestWith([false])]
    #[TestWith([true])]
    public function a_recording_still_being_processed_is_finished_or_cancelled_before_another_is_chosen(bool $hasSermon): void
    {
        $sermon = $hasSermon ? $this->privateSermon() : null;
        $first = $this->newRun('audio', ['status' => ProcessingStatus::Processing, 'sermon_id' => $sermon?->id]);
        $run = $this->runOf($this->upload());

        $this->assertHeld($run);
        $page = $this->asAdmin(SermonSegmentReview::class, ['processingLog' => $run])
            ->assertSee('still being processed')
            ->call('replaceSermon', $sermon?->id)
            ->assertDispatched('notify', type: 'error');
        $this->assertHeld($run);

        $first->update(['status' => ProcessingStatus::Cancelled]);
        $page->call('replaceSermon', $sermon?->id)->assertDispatched('notify', type: 'success');
    }

    /** A kind of recording no longer decides: the trimmed video a person chose replaces a livestream's sermon whole. */
    #[Test]
    public function a_chosen_video_replaces_a_sermon_cut_from_a_livestream(): void
    {
        $first = $this->newRun('livestream', ['status' => ProcessingStatus::Completed]);
        $sermon = $this->privateSermon([
            'video_file_path' => 'sermons/old.mp4',
            'livestream_processing_id' => $first->processing_id,
            'source_type' => SermonSourceType::Livestream,
            'segment_start_time' => 100,
            'segment_end_time' => 1900,
            'recording_metadata' => ['publication_gate' => ['state' => 'awaiting', 'processing_id' => $first->processing_id]],
        ]);
        Storage::disk('local')->put('temp/new.mp4', 'new video');
        $run = $this->newRun('video', [
            'audio_file_path' => 'sermons/new.mp3',
            'video_file_path' => 'temp/new.mp4',
            'processing_metadata' => ['sermon_replacement' => ['replace' => true, 'sermon_id' => $sermon->id]],
        ]);

        $this->job(new CreateSermonRecord($run));

        $now = $sermon->fresh();
        $this->assertSame('sermons/new.mp3', $now?->audio_file_path);
        $this->assertStringContainsString($run->processing_id, (string) $now->video_file_path);
        $this->assertSame(SermonSourceType::VideoUpload, $now->source_type);
        $this->assertNull($now->livestream_processing_id);
        $this->assertNull($now->segment_start_time);
        $this->assertSame($run->processing_id, $now->recording_metadata['publication_gate']['processing_id'] ?? null);

        $this->job(new PublishWeeklySermon($run->refresh()));
        $this->assertSame(SermonPublicationState::Published, $sermon->fresh()?->publication_state);
    }

    #[Test]
    public function a_retry_of_the_first_recording_cannot_take_back_a_sermon_given_to_another(): void
    {
        $sermon = $this->privateSermon();
        $first = $this->newRun('audio', ['status' => ProcessingStatus::Failed, 'current_step' => 'creating_sermon_record', 'sermon_id' => $sermon->id]);
        $this->runOf($this->upload());
        $chosen = MediaProcessingLog::query()->latest('id')->firstOrFail();
        $this->asAdmin(SermonSegmentReview::class, ['processingLog' => $chosen])->call('replaceSermon', $sermon->id);
        $this->job(new CreateSermonRecord($chosen->refresh()));
        $chosen->update(['status' => ProcessingStatus::Completed]);
        $sermon->refresh()->forceFill(['publication_state' => SermonPublicationState::Published])->save();
        $before = $sermon->fresh()?->getAttributes();

        $this->assertFalse(app(ProcessingRunOrchestrator::class)->retry($first)->success);

        $this->assertHeld($first);
        $this->assertEquals($before, $sermon->fresh()?->getAttributes());
    }

    #[Test]
    #[TestWith(['audio'])]
    #[TestWith(['livestream'])]
    public function a_choice_counts_before_the_chosen_recording_has_reached_the_sermon(string $type): void
    {
        $first = $this->newRun($type, ['status' => ProcessingStatus::Failed, 'current_step' => 'transcribing_audio']);
        $sermon = $this->privateSermon([
            'livestream_processing_id' => $type === 'livestream' ? $first->processing_id : null,
            'recording_metadata' => ['publication_gate' => ['state' => 'awaiting', 'processing_id' => $first->processing_id]],
        ]);
        $first->update(['sermon_id' => $sermon->id]);
        $chosen = $this->runOf($this->upload());
        $this->asAdmin(SermonSegmentReview::class, ['processingLog' => $chosen])->call('replaceSermon', $sermon->id)->assertDispatched('notify', type: 'success');

        $this->assertFalse(app(ProcessingRunOrchestrator::class)->retry($first->refresh())->success);
        $this->assertHeld($first);

        app(ProcessingRunOrchestrator::class)->cancel($chosen->refresh());
        $this->assertTrue(app(ProcessingRunOrchestrator::class)->retry($first->refresh())->success);
    }

    /** Neither recording has a sermon yet, so only the choice itself says which one the service uses. */
    #[Test]
    #[TestWith([null])]
    #[TestWith([true])]
    public function a_retry_of_an_earlier_recording_asks_again_once_a_later_one_was_chosen(?bool $earlierAnswer): void
    {
        $first = $this->newRun('livestream', [
            'status' => ProcessingStatus::Failed,
            'current_step' => 'manual_review_required',
            'processing_metadata' => ['sermon_replacement' => ['replace' => $earlierAnswer, 'chosen_at' => now()->subHour()->toIso8601String()]],
        ]);
        $chosen = $this->runOf($this->upload());
        $this->asAdmin(SermonSegmentReview::class, ['processingLog' => $chosen])->call('replaceSermon')->assertDispatched('notify', type: 'success');
        Bus::fake();

        $this->assertFalse(app(ProcessingRunOrchestrator::class)->retry($first->refresh())->success);

        $this->assertHeld($first);
        Bus::assertNothingDispatched();
        Bus::assertNothingBatched();
        $this->asAdmin(SermonSegmentReview::class, ['processingLog' => $first])
            ->assertSee($chosen->original_filename)
            ->assertSee('still being processed');

        app(ProcessingRunOrchestrator::class)->cancel($chosen->refresh());
        $this->assertTrue(app(ProcessingRunOrchestrator::class)->retry($first->refresh())->success);
    }

    #[Test]
    public function an_earlier_recording_known_only_by_its_filename_is_asked_about(): void
    {
        $unnamed = ['status' => ProcessingStatus::Processing, 'extracted_date' => null, 'extracted_service' => null];
        $this->newRun('audio', [...$unnamed, 'original_filename' => '2026-12-20 PM.mp3']);
        $this->newRun('audio', [...$unnamed, 'original_filename' => 'sermon.mp3']);
        $this->travelTo(self::DATE);
        $this->assertSame(ProcessingStatus::Pending, $this->runOf($this->upload())->status);
        MediaProcessingLog::query()->delete();

        $this->newRun('audio', [...$unnamed, 'original_filename' => '2026-12-20 AM.mp3']);
        $this->assertHeld($this->runOf($this->upload()));
    }

    #[Test]
    public function a_sermon_held_by_the_archive_import_cannot_be_chosen(): void
    {
        $sermon = $this->privateSermon(['asset_disk' => 'historic_staging']);
        $run = $this->runOf($this->upload());

        $this->assertHeld($run);
        $this->asAdmin(SermonSegmentReview::class, ['processingLog' => $run])
            ->assertSee('part of the archive import')
            ->call('replaceSermon', $sermon->id)
            ->assertDispatched('notify', type: 'error');
        $this->assertHeld($run);
    }

    /** Sending the same file again on purpose is a choice, but only of what can be done. */
    #[Test]
    public function a_file_processed_again_that_cannot_replace_the_sermon_is_held_before_any_work(): void
    {
        $this->privateSermon(['video_file_path' => 'sermons/old.mp4']);

        $this->assertHeld($this->runOf($this->upload(options: ['process_again' => true, 'replace_sermon' => true])));
        Bus::assertNothingDispatched();
    }

    /** The picture decides only for a run that nobody can be asked about. */
    #[Test]
    public function a_better_picture_decides_nothing_for_a_run_that_asks_a_person(): void
    {
        $service = ChurchService::factory()->create(['date' => self::DATE, 'service' => SermonService::Morning]);
        $picture = static fn (int $height): array => ['format_details' => ['height' => $height, 'bit_rate' => 1000]];
        $better = $this->newRun('livestream', [...$this->identity($service), 'status' => ProcessingStatus::Completed, 'processing_metadata' => $picture(1080)]);
        $this->privateSermon(['livestream_processing_id' => $better->processing_id, 'duration' => 1800]);
        $asks = $this->newRun('livestream', [...$this->identity($service), 'processing_metadata' => [...$picture(720), 'sermon_replacement' => ['replace' => null]]]);
        $imported = $this->newRun('livestream', [...$this->identity($service), 'processing_metadata' => $picture(720)]);

        $this->assertNull(app(BetterSermonRecording::class)->holderFor($asks, 1800));
        $this->assertNotNull(app(BetterSermonRecording::class)->holderFor($imported, 1800));
    }

    /** @param array<string, mixed> $attributes */
    private function privateSermon(array $attributes = []): Sermon
    {
        return $this->publicSermon(['publication_state' => SermonPublicationState::Quarantined, ...$attributes]);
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
