<?php

declare(strict_types=1);

namespace Tests\Feature\Livewire;

use App\Data\RecordedParts;
use App\Enums\MediaType;
use App\Enums\ProcessingIntent;
use App\Enums\ProcessingStatus;
use App\Enums\UploadState;
use App\Jobs\JoinRecordedParts;
use App\Livewire\Admin\ChurchServices\ShowChurchService;
use App\Livewire\Admin\MediaUpload;
use App\Livewire\Admin\SermonSegmentReview;
use App\Models\ChurchService;
use App\Models\MediaProcessingLog;
use App\Models\User;
use App\Services\Import\ImportIngressGate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\RecordingFixture;
use Tests\TestCase;

/**
 * A service in more than one file: the upload page takes them together, shows their order and says what is
 * missing, on the page itself and wherever the service is reviewed.
 */
class MediaUploadPartsTest extends TestCase
{
    use RefreshDatabase;

    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'media-processing.ffmpeg.ffmpeg_path' => RecordingFixture::FFMPEG,
            'media-processing.ffmpeg.ffprobe_path' => '/usr/bin/ffprobe',
        ]);
        Storage::fake('local');
        Storage::fake('public');
        Storage::disk('local')->makeDirectory('livewire-tmp');
        Bus::fake();
        $this->actingAs(User::factory()->crockenhillAdmin()->create());
        $this->directory = sys_get_temp_dir().'/upload-parts-'.uniqid();
        mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->directory);

        parent::tearDown();
    }

    #[Test]
    public function parts_are_offered_only_for_a_whole_service(): void
    {
        Livewire::test(MediaUpload::class)
            ->set('mediaType', 'video')->assertDontSee('Recorded in parts')
            ->set('mediaType', 'audio')->assertDontSee('Recorded in parts')
            ->set('wholeService', true)->assertSee('Recorded in parts')
            ->set('inParts', true)->assertSeeHtml('multiple')
            ->set('wholeService', false)->assertSet('inParts', false)->assertDontSeeHtml('multiple')
            ->set('mediaType', 'livestream')->assertSee('Recorded in parts')
            ->set('inParts', true)
            ->set('mediaType', 'video')->assertSet('inParts', false);
    }

    #[Test]
    public function parts_whose_times_settle_the_order_are_shown_with_their_gap_then_joined_as_one_run(): void
    {
        $page = $this->upload(['2026-02-22 10-32-02.wav', '2026-02-22 10-30-00.wav'])
            ->assertSet('status', UploadState::CheckingParts)
            ->assertHasNoErrors()
            ->assertSeeInOrder(['2026-02-22 10-30-00.wav', 'About 2 minutes were missed here.', '2026-02-22 10-32-02.wav'])
            ->assertDontSee('The order is not certain');

        // Nothing has been started: the person has not agreed to the order.
        $this->assertDatabaseCount('media_processing_logs', 0);
        $this->assertCount(0, Storage::disk('local')->files('livewire-tmp'));

        $page->call('joinParts')->assertSet('status', UploadState::Processing);

        $run = MediaProcessingLog::query()->sole();
        $this->assertSame(MediaType::Audio, $run->processing_type);
        $this->assertSame(ProcessingIntent::WholeService, $run->processing_intent);
        $this->assertSame(RecordedParts::ORDER_FROM_TIMES, $run->recordedParts()?->order);
        $this->assertSame('2026-02-22 10-30-00.wav', $run->original_filename);
        $this->assertSame([], Storage::disk('local')->files('temp/livewire-upload'));
        $this->assertCount(2, Storage::disk('local')->files('livestream/temp'));
        Bus::assertChained([JoinRecordedParts::class]);

        // A second press, from a page that has not caught up, starts nothing.
        $page->call('joinParts');
        $this->assertDatabaseCount('media_processing_logs', 1);
    }

    #[Test]
    public function an_order_nothing_settles_must_be_set_and_confirmed(): void
    {
        $page = $this->upload(['first.wav', 'second.wav'])
            ->assertSee('The order is not certain')
            ->assertSee('The files do not say when they were recorded.')
            ->call('joinParts')
            ->assertHasErrors('orderConfirmed')
            ->assertSet('status', UploadState::CheckingParts);
        $this->assertDatabaseCount('media_processing_logs', 0);

        $page->set('orderConfirmed', true)
            ->call('movePart', 0, 1)
            ->assertSet('orderConfirmed', false)
            ->assertSeeInOrder(['1. second.wav', '2. first.wav'])
            ->set('orderConfirmed', true)
            ->call('joinParts')
            ->assertSet('status', UploadState::Processing);

        $parts = MediaProcessingLog::query()->sole()->recordedParts();
        $this->assertSame(['second.wav', 'first.wav'], array_column($parts?->toArray()['parts'] ?? [], 'name'));
        $this->assertSame(RecordedParts::ORDER_FROM_OPERATOR, $parts?->order);
    }

    #[Test]
    public function changing_a_settled_order_asks_for_it_to_be_confirmed(): void
    {
        $this->upload(['part 1.wav', 'part 2.wav'])
            ->assertDontSee('The order is not certain')
            ->call('movePart', 1, -1)
            ->assertSee('You have changed the order.')
            ->call('joinParts')
            ->assertHasErrors('orderConfirmed')
            // Out of range, and more than one place, change nothing.
            ->call('movePart', 0, -1)
            ->call('movePart', 0, 5)
            ->assertSeeInOrder(['1. part 2.wav', '2. part 1.wav']);
    }

    #[Test]
    public function files_that_cannot_be_one_service_are_refused_and_not_kept(): void
    {
        $same = RecordingFixture::audio($this->directory.'/same.wav', 1);

        $this->partsPage()
            ->set('mediaFile', [$this->fileFrom($same, 'part 1.wav'), $this->fileFrom($same, 'part 2.wav')])
            ->call('uploadComplete')
            ->assertSet('status', UploadState::Failed)
            ->assertSee('are the same recording')
            ->assertSee('Drop all the files here')
            ->assertSet('inParts', true);

        $this->assertSame([], Storage::disk('local')->allFiles());
        $this->assertDatabaseCount('media_processing_logs', 0);
        Bus::assertNothingDispatched();
    }

    #[Test]
    public function one_file_or_the_wrong_kind_of_file_is_refused(): void
    {
        $this->upload(['part 1.wav'])->assertHasErrors('mediaFile')->assertSee('Only one file was sent');

        $this->partsPage()
            ->set('mediaFile', [
                $this->fileFrom(RecordingFixture::audio($this->directory.'/a.wav', 1), 'part 1.wav'),
                UploadedFile::fake()->create('notes.pdf', 5, 'application/pdf'),
            ])
            ->call('uploadComplete')
            ->assertHasErrors('mediaFile.1')
            ->assertSee('Invalid file type');

        $this->assertDatabaseCount('media_processing_logs', 0);
    }

    #[Test]
    public function parts_that_have_been_processed_ask_before_they_are_processed_again(): void
    {
        $this->upload(['part 1.wav', 'part 2.wav'])->call('joinParts');
        $first = MediaProcessingLog::query()->sole();
        $first->update(['status' => ProcessingStatus::Completed, 'dedup_key' => null]);

        $page = $this->upload(['part 1.wav', 'part 2.wav'])
            ->call('joinParts')
            ->assertSet('status', UploadState::AlreadyProcessed)
            ->assertSet('existingProcessingId', $first->processing_id);
        $this->assertDatabaseCount('media_processing_logs', 1);

        $page->call('processAgain')->assertSet('status', UploadState::Processing);
        $this->assertDatabaseCount('media_processing_logs', 2);
        $this->assertSame([], Storage::disk('local')->files('temp/livewire-upload'));
    }

    #[Test]
    public function choosing_other_files_removes_the_ones_held(): void
    {
        $this->upload(['part 1.wav', 'part 2.wav'])
            ->call('retryUpload')
            ->assertSet('status', UploadState::Idle)
            ->assertSet('heldParts', null);

        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    #[Test]
    public function parts_are_not_started_while_an_import_has_paused_uploads(): void
    {
        $page = $this->upload(['part 1.wav', 'part 2.wav']);
        app(ImportIngressGate::class)->block('historic-import-1', 'Historic archive import window');

        $page->call('joinParts')->assertSee('Your recording was not accepted.');

        $this->assertDatabaseCount('media_processing_logs', 0);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    #[Test]
    public function the_held_files_cannot_be_changed_from_the_browser(): void
    {
        $this->expectException(CannotUpdateLockedPropertyException::class);

        $this->upload(['part 1.wav', 'part 2.wav'])->set('heldParts', []);
    }

    #[Test]
    public function the_service_page_and_the_review_page_say_what_is_missing(): void
    {
        $service = ChurchService::factory()->create(['date' => '2026-02-22', 'service' => 'morning']);
        $this->upload(['2026-02-22 10-32-02.wav', '2026-02-22 10-30-00.wav'])
            ->call('movePart', 0, 1)->call('movePart', 0, 1)
            ->set('orderConfirmed', true)
            ->call('joinParts');
        $run = MediaProcessingLog::query()->sole();
        $this->app->call([new JoinRecordedParts($run), 'handle']);
        $run->refresh()->update(['church_service_id' => $service->id, 'extracted_date' => '2026-02-22', 'extracted_service' => 'morning']);

        foreach ([
            Livewire::test(ShowChurchService::class, ['churchService' => $service]),
            Livewire::test(SermonSegmentReview::class, ['processingLog' => $run]),
        ] as $page) {
            $page->assertSee('This service was recorded in 2 parts, so some of it may be missing')
                ->assertSee('Join at 0:01.')
                ->assertSee('About 2 minutes were missed here.')
                ->assertSee('The order of the parts was set by hand.');
        }

        $whole = MediaProcessingLog::factory()->livestream()->create();
        Livewire::test(SermonSegmentReview::class, ['processingLog' => $whole])->assertDontSee('This service was recorded in');
    }

    /** @param  list<string>  $names  recordings of a second each, as they were chosen */
    private function upload(array $names): Testable
    {
        return $this->partsPage()
            ->set('mediaFile', array_map(fn (string $name): UploadedFile => $this->fileFrom(
                RecordingFixture::audio($this->directory.'/'.$name, 1, 300 + 10 * (int) preg_replace('/\D/', '', substr($name, -6)) + strlen($name)),
                $name,
            ), $names))
            ->call('uploadComplete');
    }

    private function partsPage(): Testable
    {
        return Livewire::test(MediaUpload::class)
            ->set('mediaType', 'audio')
            ->set('wholeService', true)
            ->set('inParts', true);
    }

    private function fileFrom(string $path, string $name): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, (string) file_get_contents($path));
    }
}
