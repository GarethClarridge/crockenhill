<?php

declare(strict_types=1);

namespace Tests\Feature\MediaProcessing;

use App\Actions\HoldSectionForContentReview;
use App\Enums\ProcessingStatus;
use App\Enums\ServiceSectionPublicationStatus;
use App\Enums\ServiceSectionSongMatchType;
use App\Enums\ServiceSectionStatus;
use App\Enums\ServiceSectionType;
use App\Enums\TalkType;
use App\Jobs\AutoPublishServiceSection;
use App\Jobs\ExtractSermon;
use App\Models\ChurchService;
use App\Models\ChurchServiceItem;
use App\Models\MediaProcessingLog;
use App\Models\Sermon;
use App\Models\ServiceSection;
use App\Models\Song;
use App\Services\Media\ExtractedMediaDurationProbe;
use App\Services\Media\Video\ExtractedMedia;
use App\Services\Media\Video\VideoExtractionService;
use App\Services\Processing\ProcessingRunOrchestrator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Support\BanksNoWordOutputEdges;
use Tests\TestCase;

/**
 * #1505: a service with no sermon, such as a carol service, still has songs and talks to cut. Run 978
 * (the London City Mission evening of February 2024) matched "Amazing Grace" and ended with no clip.
 */
class SermonlessServiceTest extends TestCase
{
    use BanksNoWordOutputEdges;
    use RefreshDatabase;

    private const string SOURCE = 'livestreams/carols.mp4';

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Storage::fake('public');
        Queue::fake([AutoPublishServiceSection::class]);
        config([
            'media-processing.storage.temp_disk' => 'local',
            'media-processing.storage.sermon_disk' => 'public',
            'media-processing.section_publishing.enabled' => true,
            'media-processing.email.send_success_notifications' => true,
            'media-processing.email.admin_email' => 'admin@example.com',
        ]);

        Storage::disk('local')->put(self::SOURCE, 'source-video');

        $probe = $this->createStub(ExtractedMediaDurationProbe::class);
        $probe->method('durationOf')->willReturn(200.0);
        $this->instance(ExtractedMediaDurationProbe::class, $probe);

        $extractor = $this->createStub(VideoExtractionService::class);
        $extractor->method('extractMedia')->willReturnCallback(static function (): ExtractedMedia {
            Storage::disk('local')->put('temp/clip.mp4', 'song-clip');

            return new ExtractedMedia('temp/clip.mp4', null);
        });
        $this->instance(VideoExtractionService::class, $extractor);
    }

    #[Test]
    public function its_songs_are_cut_into_clips_and_the_run_finishes(): void
    {
        $run = $this->carolService();
        $song = $this->song($run, 100.0);
        $held = $this->song($run, 600.0, ['metadata' => ['review_flags' => [HoldSectionForContentReview::FLAG]], 'needs_manual_review' => true]);
        $this->bankNoWordOutputEdges($run);
        $this->expectOneNotification();

        app()->call([new ExtractSermon($run), 'handle']);

        $song->refresh();
        $this->assertNotNull($song->extracted_video_path, 'the song has its clip');
        Storage::disk('public')->assertExists((string) $song->extracted_video_path);

        // The checks of any other service still decide what may go public.
        $this->assertSame(ServiceSectionPublicationStatus::NotApplicable, $held->refresh()->publication_status);
        Queue::assertNotPushed(AutoPublishServiceSection::class, static fn (AutoPublishServiceSection $job): bool => $job->serviceSectionId === $held->id);

        $run->refresh();
        $this->assertSame(ProcessingStatus::Completed, $run->status);
        $this->assertNull($run->error_message);
        $this->assertNull($run->sermon_id);
        $this->assertSame(0, Sermon::query()->count());
        // Nobody has confirmed the absence yet, so the recording stays to be watched (D1).
        Storage::disk('local')->assertExists(self::SOURCE);
    }

    /**
     * A retry resumes the full service chain, whose later steps are sermon-shaped, and a talk the run
     * already published must not be taken for its sermon.
     */
    #[Test]
    #[TestWith(['extraction'])]
    #[TestWith(['preparing_section_publication_candidates'])]
    #[TestWith(['sending_notification'])]
    #[TestWith(['notification_failed'])]
    #[TestWith(['sermon_submitted'])]
    public function a_run_that_stopped_partway_finishes_when_it_is_retried(string $stoppedAt): void
    {
        $run = $this->carolService(['status' => ProcessingStatus::Failed, 'current_step' => $stoppedAt, 'error_message' => 'It stopped.']);
        $talk = Sermon::factory()->create([
            'content_type' => TalkType::ChildrensTalk,
            'livestream_processing_id' => $run->processing_id,
        ]);
        $song = $this->song($run, 100.0);
        $this->bankNoWordOutputEdges($run);
        $this->expectOneNotification();

        $result = app(ProcessingRunOrchestrator::class)->retry($run);

        $this->assertTrue($result->success, $result->message);
        $run->refresh();
        $this->assertSame(ProcessingStatus::Completed, $run->status);
        $this->assertNull($run->error_message);
        $this->assertNull($run->sermon_id);
        $this->assertSame($talk->audio_file_path, $talk->fresh()?->audio_file_path);
        // A run stopped at its notification had already prepared its clips.
        $this->assertSame(! str_contains($stoppedAt, 'notification'), $song->refresh()->extracted_video_path !== null);
    }

    private function expectOneNotification(): void
    {
        Mail::shouldReceive('raw')
            ->once()
            ->withArgs(static fn (string $message): bool => str_contains($message, 'Carols by candlelight.'));
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function carolService(array $attributes = []): MediaProcessingLog
    {
        return MediaProcessingLog::factory()->livestream()->processing()->create([
            'church_service_id' => ChurchService::factory()->create()->id,
            'source_file_path' => self::SOURCE,
            'sermon_id' => null,
            'processing_metadata' => [
                'service_structure' => [
                    'sections' => [],
                    'sermon_absence' => ['occasion' => 'carol_service', 'explanation' => 'Carols by candlelight.'],
                ],
            ],
            ...$attributes,
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function song(MediaProcessingLog $run, float $start, array $attributes = []): ServiceSection
    {
        return ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id,
            'church_service_item_id' => ChurchServiceItem::factory()->create([
                'church_service_id' => $run->church_service_id,
                'song_id' => Song::factory()->create()->id,
            ])->id,
            'section_type' => ServiceSectionType::Song,
            'status' => ServiceSectionStatus::Identified,
            'start_time' => $start,
            'end_time' => $start + 200.0,
            'duration' => 200.0,
            'needs_manual_review' => false,
            'publication_status' => ServiceSectionPublicationStatus::NotApplicable,
            'song_match_type' => ServiceSectionSongMatchType::Confirmed,
            'metadata' => ['confidence_level' => 'high'],
            ...$attributes,
        ]);
    }
}
