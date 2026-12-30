<?php

declare(strict_types=1);

namespace Tests\Feature\Console;

use App\Enums\MediaType;
use App\Enums\ProcessingIntent;
use App\Enums\ProcessingStatus;
use App\Enums\SermonPublicationState;
use App\Enums\ServiceSectionPublicationStatus;
use App\Enums\ServiceSectionType;
use App\Jobs\ExtractSermon;
use App\Jobs\PrepareSectionPublicationCandidates;
use App\Models\MediaProcessingLog;
use App\Models\Sermon;
use App\Models\ServiceSection;
use App\Services\ChurchService\SectionPublication\TalkPublicationHandler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class RecutSectionCandidatesCommandTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        config(['media-processing.storage.temp_disk' => 'local']);
        Bus::fake();
    }

    /** 10-24: the sermon re-cut was 82 of the 95 minutes nineteen songs' recorded starts took. */
    #[Test]
    public function it_re_cuts_the_clips_without_re_cutting_the_sermon(): void
    {
        $run = $this->finishedRun();

        $this->artisan('sections:recut', ['processing_ids' => [$run->processing_id]])
            ->expectsOutputToContain('re-cut dispatched')
            ->assertExitCode(0);

        Bus::assertDispatched(PrepareSectionPublicationCandidates::class, static fn (PrepareSectionPublicationCandidates $job): bool => $job->standalone
            && $job->processingLog->is($run));
        Bus::assertNotDispatched(ExtractSermon::class);
    }

    #[Test]
    public function it_re_cuts_the_clips_of_a_service_recorded_as_sound(): void
    {
        $run = $this->finishedRun();
        $run->forceFill(['processing_type' => MediaType::Audio, 'processing_intent' => ProcessingIntent::WholeService])->save();

        $this->artisan('sections:recut', ['processing_ids' => [$run->processing_id]])
            ->expectsOutputToContain('re-cut dispatched')
            ->assertExitCode(0);
    }

    #[Test]
    public function a_dry_run_dispatches_nothing(): void
    {
        $run = $this->finishedRun();

        $this->artisan('sections:recut', ['processing_ids' => [$run->processing_id], '--dry-run' => true])
            ->expectsOutputToContain('would re-cut')
            ->assertExitCode(0);

        Bus::assertNothingDispatched();
    }

    #[Test]
    public function it_names_the_sections_to_cut_even_though_their_cut_has_not_moved(): void
    {
        $run = $this->finishedRun();
        $other = $this->finishedRun();
        $section = $run->serviceSections()->sole();

        $this->artisan('sections:recut', ['processing_ids' => [$run->processing_id, $other->processing_id], '--section' => [(string) $section->id]])
            ->assertExitCode(0);

        Bus::assertDispatched(PrepareSectionPublicationCandidates::class, static fn (PrepareSectionPublicationCandidates $job): bool => $job->processingLog->is($run) && $job->recutSectionIds === [$section->id]);
        Bus::assertDispatched(PrepareSectionPublicationCandidates::class, static fn (PrepareSectionPublicationCandidates $job): bool => $job->processingLog->is($other) && $job->recutSectionIds === []);
    }

    #[Test]
    public function it_refuses_a_named_section_that_is_not_a_clip_of_the_runs_given(): void
    {
        $run = $this->finishedRun();
        $elsewhere = $this->finishedRun()->serviceSections()->sole();
        $sermon = ServiceSection::factory()->create(['media_processing_log_id' => $run->id, 'section_type' => ServiceSectionType::Sermon->value]);

        foreach ([(string) $elsewhere->id, (string) $sermon->id, 'x'] as $id) {
            $this->artisan('sections:recut', ['processing_ids' => [$run->processing_id], '--section' => [$id]])
                ->expectsOutputToContain("Section {$id} is not a song or talk of these runs")
                ->assertExitCode(1);
        }

        Bus::assertNothingDispatched();
    }

    /** {@see TalkPublicationHandler::refreshPublished()} never replaces a talk the public can hear. */
    #[Test]
    public function it_refuses_a_named_talk_that_is_already_public(): void
    {
        $run = $this->finishedRun();
        $talk = Sermon::factory()->create(['publication_state' => SermonPublicationState::Published]);
        $section = $run->serviceSections()->sole();
        $section->update(['section_type' => ServiceSectionType::ShortTalk->value, 'published_sermon_id' => $talk->id, 'publication_status' => ServiceSectionPublicationStatus::Published->value, 'published_at' => now(), 'extracted_at' => now(), 'extracted_video_path' => 'talk.mp4', 'extracted_audio_path' => 'talk.mp3']);

        $this->artisan('sections:recut', ['processing_ids' => [$run->processing_id], '--section' => [(string) $section->id]])
            ->expectsOutputToContain('already public')
            ->assertExitCode(1);

        Bus::assertNothingDispatched();
    }

    #[Test]
    public function it_refuses_a_run_whose_source_is_gone(): void
    {
        $run = $this->finishedRun(withSource: false);

        $this->artisan('sections:recut', ['processing_ids' => [$run->processing_id]])
            ->expectsOutputToContain('source media is gone')
            ->assertExitCode(1);

        Bus::assertNothingDispatched();
    }

    #[Test]
    public function it_refuses_a_run_still_processing(): void
    {
        $run = $this->finishedRun();
        $run->forceFill(['status' => ProcessingStatus::Processing])->save();

        $this->artisan('sections:recut', ['processing_ids' => [$run->processing_id]])
            ->expectsOutputToContain('still processing')
            ->assertExitCode(1);

        Bus::assertNothingDispatched();
    }

    #[Test]
    public function it_refuses_a_run_without_sections(): void
    {
        $run = MediaProcessingLog::factory()->livestream()->completed()->create();

        $this->artisan('sections:recut', ['processing_ids' => [$run->processing_id]])
            ->expectsOutputToContain('no service sections')
            ->assertExitCode(1);
    }

    /** One refusal does not stop the others in a batch, but the command reports the failure. */
    #[Test]
    public function it_dispatches_the_rest_of_a_batch_past_an_unknown_run(): void
    {
        $run = $this->finishedRun();

        $this->artisan('sections:recut', ['processing_ids' => ['no-such-run', $run->processing_id]])
            ->expectsOutputToContain('no processing run has this ID')
            ->expectsOutputToContain('re-cut dispatched')
            ->assertExitCode(1);

        Bus::assertDispatchedTimes(PrepareSectionPublicationCandidates::class, 1);
    }

    private function finishedRun(bool $withSource = true): MediaProcessingLog
    {
        $sourcePath = 'livestream/temp/source.mkv';

        if ($withSource) {
            Storage::disk('local')->put($sourcePath, 'video-bytes');
        }

        $run = MediaProcessingLog::factory()->livestream()->completed()->create(['source_file_path' => $sourcePath]);
        ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id,
            'section_type' => ServiceSectionType::Song->value,
            'start_time' => 258.0,
            'end_time' => 480.0,
        ]);

        return $run;
    }
}
