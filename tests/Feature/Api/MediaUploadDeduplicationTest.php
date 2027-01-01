<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Data\SourceMediaCapabilities;
use App\Enums\ApiTokenAbility;
use App\Enums\MediaType;
use App\Enums\ProcessingIntent;
use App\Enums\ProcessingStatus;
use App\Models\MediaProcessingLog;
use App\Models\User;
use App\Services\Media\SourceMediaCapabilityProbe;
use App\Services\Media\Video\VideoSegmentationService;
use App\Services\Processing\ProcessingInitiator;
use App\Services\Processing\UnifiedMediaProcessor;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Testing\TestResponse;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\MediaUploadScenario;
use Tests\Support\ProcessingLogScenario;
use Tests\TestCase;
use Tests\Traits\BuildsTestScenarios;

class MediaUploadDeduplicationTest extends TestCase
{
    use BuildsTestScenarios;
    use RefreshDatabase;

    /** SHA-256 of the shared audio file content used across all audio dedup tests. */
    private const AUDIO_CONTENT = 'fake dedup audio content';

    private const VIDEO_CONTENT = 'fake dedup video content';

    private const LIVESTREAM_CONTENT = 'fake dedup livestream content';

    private const SHARED_CONTENT = 'fake dedup shared content for cross-pipeline tests';

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->fakeMediaDisks(['local', 'public']);

        $this->admin = $this->createVerifiedAdmin();
    }

    // -------------------------------------------------------------------------
    // Audio deduplication
    // -------------------------------------------------------------------------

    #[Test]
    public function it_returns_existing_processing_id_when_same_audio_file_is_uploaded_while_pending(): void
    {
        Bus::fake();

        $hash = hash('sha256', self::AUDIO_CONTENT);
        $existingLog = ProcessingLogScenario::audio()
            ->pending()
            ->withOwner($this->admin)
            ->state([
                'file_hash' => $hash,
                'dedup_key' => $this->dedupKey($hash, MediaType::Audio),
            ])
            ->create();

        $file = MediaUploadScenario::withContent('sermon.mp3', self::AUDIO_CONTENT, 'audio/mpeg');

        $this->withToken($this->tokenFor($this->admin))
            ->postJson('/api/media/audio', ['file' => $file])
            ->assertStatus(202)
            ->assertJsonFragment(['processing_id' => $existingLog->processing_id]);

        $this->assertDatabaseCount('media_processing_logs', 1);
    }

    #[Test]
    public function it_returns_existing_processing_id_when_same_audio_file_is_uploaded_while_processing(): void
    {
        Bus::fake();

        $hash = hash('sha256', self::AUDIO_CONTENT);
        $existingLog = ProcessingLogScenario::audio()
            ->processing()
            ->withOwner($this->admin)
            ->state([
                'file_hash' => $hash,
                'dedup_key' => $this->dedupKey($hash, MediaType::Audio),
            ])
            ->create();

        $file = MediaUploadScenario::withContent('sermon.mp3', self::AUDIO_CONTENT, 'audio/mpeg');

        $this->withToken($this->tokenFor($this->admin))
            ->postJson('/api/media/audio', ['file' => $file])
            ->assertStatus(202)
            ->assertJsonFragment(['processing_id' => $existingLog->processing_id]);

        $this->assertDatabaseCount('media_processing_logs', 1);
    }

    #[Test]
    public function it_creates_new_processing_run_when_previous_audio_processing_failed(): void
    {
        Bus::fake();

        ProcessingLogScenario::audio()
            ->failed()
            ->state(['file_hash' => hash('sha256', self::AUDIO_CONTENT)])
            ->create();

        $file = MediaUploadScenario::withContent('sermon.mp3', self::AUDIO_CONTENT, 'audio/mpeg');

        $response = $this->withToken($this->tokenFor($this->admin))
            ->postJson('/api/media/audio', ['file' => $file])
            ->assertStatus(202);

        $this->assertDatabaseCount('media_processing_logs', 2);
        $this->assertNotNull($response->json('processing_id'));
    }

    // -------------------------------------------------------------------------
    // Video deduplication
    // -------------------------------------------------------------------------

    #[Test]
    public function it_returns_existing_processing_id_when_same_video_file_is_uploaded_while_pending(): void
    {
        Bus::fake();

        $hash = hash('sha256', self::VIDEO_CONTENT);
        $existingLog = ProcessingLogScenario::video()
            ->pending()
            ->withOwner($this->admin)
            ->state([
                'file_hash' => $hash,
                'dedup_key' => $this->dedupKey($hash, MediaType::Video),
            ])
            ->create();

        $file = MediaUploadScenario::withContent('sermon.mp4', self::VIDEO_CONTENT, 'video/mp4');

        $this->withToken($this->tokenFor($this->admin))
            ->postJson('/api/media/video', ['file' => $file])
            ->assertStatus(202)
            ->assertJsonFragment(['processing_id' => $existingLog->processing_id]);

        $this->assertDatabaseCount('media_processing_logs', 1);
    }

    // -------------------------------------------------------------------------
    // Livestream deduplication
    // -------------------------------------------------------------------------

    /**
     * A whole service recorded as sound is uploaded as audio with the whole-service intent: it is
     * probed, stored where the service chain reads it, and cut by that chain.
     */
    #[Test]
    public function an_audio_upload_marked_as_a_whole_service_starts_a_service_run(): void
    {
        Bus::fake();
        $this->probeFindsSoundOnly();

        $file = MediaUploadScenario::withContent('service.mp3', self::AUDIO_CONTENT, 'audio/mpeg');

        $this->withToken($this->tokenFor($this->admin))
            ->postJson('/api/media/audio', ['file' => $file, 'processing_intent' => 'whole_service'])
            ->assertStatus(202);

        $run = MediaProcessingLog::query()->sole();
        $this->assertSame(MediaType::Audio, $run->processing_type);
        $this->assertSame(ProcessingIntent::WholeService, $run->processing_intent);
        $this->assertSame('service_audio', $run->processingPipelineProfile());
        $this->assertSame(SourceMediaCapabilities::PICTURE_ATTACHED_ONLY, $run->sourceCapabilities()?->picture);
        $this->assertStringEndsWith(':whole_service', (string) $run->dedup_key);
        Bus::assertBatched(fn ($batch): bool => true);
    }

    #[Test]
    public function the_same_file_uploaded_as_a_sermon_is_a_different_request_from_a_whole_service(): void
    {
        Bus::fake();
        $this->probeFindsSoundOnly();
        $hash = hash('sha256', self::AUDIO_CONTENT);
        ProcessingLogScenario::audio()->pending()->withOwner($this->admin)->state([
            'file_hash' => $hash,
            'processing_intent' => ProcessingIntent::WholeService,
            'dedup_key' => MediaProcessingLog::makeDedupKey($hash, MediaType::Audio, MediaProcessingLog::VIDEO_PROCESSING_MODE_FULL_VIDEO, $this->admin->id, ProcessingIntent::WholeService),
        ])->create();

        $this->withToken($this->tokenFor($this->admin))
            ->postJson('/api/media/audio', ['file' => MediaUploadScenario::withContent('sermon.mp3', self::AUDIO_CONTENT, 'audio/mpeg'), 'process_again' => true])
            ->assertStatus(202);

        $this->assertDatabaseCount('media_processing_logs', 2);
    }

    #[Test]
    public function only_an_audio_upload_can_be_marked_as_a_whole_service(): void
    {
        Bus::fake();

        $this->withToken($this->tokenFor($this->admin))
            ->postJson('/api/media/video', [
                'file' => MediaUploadScenario::withContent('talk.mp4', self::VIDEO_CONTENT, 'video/mp4'),
                'processing_intent' => 'whole_service',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('processing_intent');
    }

    private function probeFindsSoundOnly(): void
    {
        $this->mock(SourceMediaCapabilityProbe::class)->shouldReceive('probe')->andReturn(new SourceMediaCapabilities(
            hasAudio: true, audioStreamIndex: 0, audioCodec: 'mp3', audioSampleRate: 44100, audioChannels: 2,
            picture: SourceMediaCapabilities::PICTURE_ATTACHED_ONLY, pictureStreamIndex: 1, pictureCodec: 'mjpeg', durationSeconds: 2700.0,
        ));
        $this->ffprobeReads(['format_name' => 'mp3', 'width' => null, 'height' => null, 'codec' => null]);
    }

    /**
     * The uploads hold made-up content, which FFprobe can't read.
     *
     * @param  array{format_name: string, width: int|null, height: int|null, codec: string|null}  $file
     */
    private function ffprobeReads(array $file): void
    {
        $service = $this->partialMock(VideoSegmentationService::class);
        $service->shouldReceive('validateVideoFile')->andReturnTrue();
        $service->shouldReceive('getVideoMetadata')->andReturn(['duration' => 2700.0, 'size' => 1024000, 'bit_rate' => 128000, ...$file]);
    }

    #[Test]
    public function it_returns_existing_processing_id_when_same_livestream_file_is_uploaded_while_pending(): void
    {
        Bus::fake();

        $hash = hash('sha256', self::LIVESTREAM_CONTENT);
        $existingLog = ProcessingLogScenario::livestream()
            ->pending()
            ->withOwner($this->admin)
            ->state([
                'file_hash' => $hash,
                'dedup_key' => $this->dedupKey($hash, MediaType::Livestream),
            ])
            ->create();

        $file = MediaUploadScenario::withContent('recording.mp4', self::LIVESTREAM_CONTENT, 'video/mp4');

        $this->withToken($this->tokenFor($this->admin))
            ->postJson('/api/media/livestream', ['file' => $file])
            ->assertStatus(202)
            ->assertJsonFragment(['processing_id' => $existingLog->processing_id]);

        $this->assertDatabaseCount('media_processing_logs', 1);
    }

    #[Test]
    public function it_returns_existing_processing_id_when_same_livestream_file_is_uploaded_while_processing(): void
    {
        Bus::fake();

        $hash = hash('sha256', self::LIVESTREAM_CONTENT);
        $existingLog = ProcessingLogScenario::livestream()
            ->processing()
            ->withOwner($this->admin)
            ->state([
                'file_hash' => $hash,
                'dedup_key' => $this->dedupKey($hash, MediaType::Livestream),
            ])
            ->create();

        $file = MediaUploadScenario::withContent('recording.mp4', self::LIVESTREAM_CONTENT, 'video/mp4');

        $this->withToken($this->tokenFor($this->admin))
            ->postJson('/api/media/livestream', ['file' => $file])
            ->assertStatus(202)
            ->assertJsonFragment(['processing_id' => $existingLog->processing_id]);

        $this->assertDatabaseCount('media_processing_logs', 1);
    }

    // -------------------------------------------------------------------------
    // Hash stored on new records
    // -------------------------------------------------------------------------

    #[Test]
    public function it_stores_file_hash_on_new_media_processing_log(): void
    {
        Bus::fake();

        $file = MediaUploadScenario::withContent('sermon.mp3', self::AUDIO_CONTENT, 'audio/mpeg');

        $this->withToken($this->tokenFor($this->admin))
            ->postJson('/api/media/audio', ['file' => $file])
            ->assertStatus(202);

        $this->assertDatabaseHas('media_processing_logs', [
            'file_hash' => hash('sha256', self::AUDIO_CONTENT),
        ]);
    }

    // -------------------------------------------------------------------------
    // Cross-pipeline isolation
    // -------------------------------------------------------------------------

    #[Test]
    public function it_creates_separate_run_when_same_file_uploaded_to_audio_while_video_is_pending(): void
    {
        Bus::fake();

        $hash = hash('sha256', self::SHARED_CONTENT);

        ProcessingLogScenario::video()
            ->pending()
            ->withOwner($this->admin)
            ->state([
                'file_hash' => $hash,
                'dedup_key' => $this->dedupKey($hash, MediaType::Video),
            ])
            ->create();

        $file = MediaUploadScenario::withContent('sermon.mp3', self::SHARED_CONTENT, 'audio/mpeg');

        $response = $this->withToken($this->tokenFor($this->admin))
            ->postJson('/api/media/audio', ['file' => $file, 'process_again' => true])
            ->assertStatus(202);

        $this->assertDatabaseCount('media_processing_logs', 2);
        $this->assertNotNull($response->json('processing_id'));
    }

    #[Test]
    public function it_creates_separate_run_when_same_file_uploaded_to_video_while_livestream_is_pending(): void
    {
        Bus::fake();

        $hash = hash('sha256', self::SHARED_CONTENT);

        ProcessingLogScenario::livestream()
            ->pending()
            ->withOwner($this->admin)
            ->state([
                'file_hash' => $hash,
                'dedup_key' => $this->dedupKey($hash, MediaType::Livestream),
            ])
            ->create();

        $file = MediaUploadScenario::withContent('sermon.mp4', self::SHARED_CONTENT, 'video/mp4');

        $response = $this->withToken($this->tokenFor($this->admin))
            ->postJson('/api/media/video', ['file' => $file, 'process_again' => true])
            ->assertStatus(202);

        $this->assertDatabaseCount('media_processing_logs', 2);
        $this->assertNotNull($response->json('processing_id'));
    }

    // -------------------------------------------------------------------------
    // Video mode isolation
    // -------------------------------------------------------------------------

    #[Test]
    public function it_creates_separate_run_when_auto_trim_uploaded_while_full_video_is_pending(): void
    {
        Bus::fake();

        $hash = hash('sha256', self::VIDEO_CONTENT);

        ProcessingLogScenario::video()
            ->pending()
            ->withOwner($this->admin)
            ->state([
                'file_hash' => $hash,
                'dedup_key' => $this->dedupKey($hash, MediaType::Video),
            ])
            ->create();

        $file = MediaUploadScenario::withContent('sermon.mp4', self::VIDEO_CONTENT, 'video/mp4');

        $response = $this->withToken($this->tokenFor($this->admin))
            ->postJson('/api/media/video', ['file' => $file, 'process_again' => true, 'video_processing_mode' => 'auto_trim'])
            ->assertStatus(202);

        $this->assertDatabaseCount('media_processing_logs', 2);
        $this->assertNotNull($response->json('processing_id'));
    }

    // -------------------------------------------------------------------------
    // Cross-owner isolation
    // -------------------------------------------------------------------------

    #[Test]
    public function it_creates_separate_run_when_second_admin_uploads_identical_file_to_same_pipeline(): void
    {
        Bus::fake();

        $secondAdmin = $this->createVerifiedAdmin();
        $hash = hash('sha256', self::AUDIO_CONTENT);

        $existingLog = ProcessingLogScenario::audio()
            ->pending()
            ->withOwner($this->admin)
            ->state([
                'file_hash' => $hash,
                'dedup_key' => $this->dedupKey($hash, MediaType::Audio),
            ])
            ->create();

        $file = MediaUploadScenario::withContent('sermon.mp3', self::AUDIO_CONTENT, 'audio/mpeg');

        $response = $this->withToken($this->tokenFor($secondAdmin))
            ->postJson('/api/media/audio', ['file' => $file, 'process_again' => true])
            ->assertStatus(202);

        $this->assertNotSame($existingLog->processing_id, $response->json('processing_id'));
        $this->assertDatabaseCount('media_processing_logs', 2);
        $this->assertDatabaseHas('media_processing_logs', [
            'processing_id' => $response->json('processing_id'),
            'owner_user_id' => $secondAdmin->id,
            'dedup_key' => $this->dedupKey($hash, MediaType::Audio, owner: $secondAdmin),
        ]);
    }

    // -------------------------------------------------------------------------
    // Concurrent race: unique constraint violation path
    // -------------------------------------------------------------------------

    #[Test]
    public function it_returns_existing_run_when_unique_constraint_violation_occurs_during_concurrent_upload(): void
    {
        Bus::fake();

        $hash = hash('sha256', self::AUDIO_CONTENT);
        $dedupKey = $this->dedupKey($hash, MediaType::Audio);

        // Create the race winner's log without its hash or dedup_key so both preflight
        // checks pass (simulating both requests reading null simultaneously).
        $existingLog = ProcessingLogScenario::audio()
            ->pending()
            ->withOwner($this->admin)
            ->state([
                'file_hash' => null,
                'dedup_key' => null,
            ])
            ->create();

        // Mock ProcessingInitiator to: (1) set the dedup_key on the existing log
        // simulating the race winner committing, then (2) throw the constraint
        // violation as our insert conflicts with that committed row.
        $this->partialMock(
            ProcessingInitiator::class,
            function (MockInterface $mock) use ($existingLog, $hash, $dedupKey) {
                $mock->shouldReceive('initiateProcessing')
                    ->once()
                    ->andReturnUsing(function () use ($existingLog, $hash, $dedupKey) {
                        $existingLog->update(['file_hash' => $hash, 'dedup_key' => $dedupKey]);
                        throw new UniqueConstraintViolationException('test', 'INSERT INTO `media_processing_logs`', [], new \RuntimeException('Duplicate entry'));
                    });
            }
        );

        $file = MediaUploadScenario::withContent('sermon.mp3', self::AUDIO_CONTENT, 'audio/mpeg');

        $this->withToken($this->tokenFor($this->admin))
            ->postJson('/api/media/audio', ['file' => $file])
            ->assertStatus(202)
            ->assertJsonFragment(['processing_id' => $existingLog->processing_id]);

        $this->assertDatabaseCount('media_processing_logs', 1);
    }

    // -------------------------------------------------------------------------
    // A file that has been processed before (#1514)
    // -------------------------------------------------------------------------

    /**
     * @return array<string, array{MediaType, string, string}>
     */
    public static function kindsOfUpload(): array
    {
        return [
            'audio' => [MediaType::Audio, 'sermon.mp3', 'audio/mpeg'],
            'video' => [MediaType::Video, 'sermon.mp4', 'video/mp4'],
            'livestream' => [MediaType::Livestream, 'recording.mp4', 'video/mp4'],
        ];
    }

    #[Test]
    #[DataProvider('kindsOfUpload')]
    public function a_file_that_has_been_processed_is_not_processed_again(MediaType $type, string $name, string $mime): void
    {
        Bus::fake();

        // Another person's, sent as another kind, and long finished: it is still the same recording.
        $earlier = ProcessingLogScenario::livestream()
            ->completed()
            ->withOwner($this->createVerifiedAdmin())
            ->state(['file_hash' => hash('sha256', self::SHARED_CONTENT), 'dedup_key' => null])
            ->create();

        $this->withToken($this->tokenFor($this->admin))
            ->postJson("/api/media/{$type->value}", ['file' => MediaUploadScenario::withContent($name, self::SHARED_CONTENT, $mime)])
            ->assertStatus(202)
            ->assertJson(['processing_id' => $earlier->processing_id, 'existing_run' => true]);

        $this->assertDatabaseCount('media_processing_logs', 1);
        Bus::assertNothingDispatched();
        Bus::assertNothingBatched();
    }

    #[Test]
    public function a_file_that_is_still_being_processed_for_someone_else_is_not_started_again(): void
    {
        Bus::fake();

        $running = ProcessingLogScenario::video()
            ->processing()
            ->withOwner($this->createVerifiedAdmin())
            ->state(['file_hash' => hash('sha256', self::SHARED_CONTENT)])
            ->create();

        $this->withToken($this->tokenFor($this->admin))
            ->postJson('/api/media/audio', ['file' => MediaUploadScenario::withContent('sermon.mp3', self::SHARED_CONTENT, 'audio/mpeg')])
            ->assertStatus(202)
            ->assertJson(['processing_id' => $running->processing_id, 'existing_run' => true]);

        $this->assertDatabaseCount('media_processing_logs', 1);
    }

    #[Test]
    public function the_latest_result_is_given_when_a_file_was_processed_more_than_once(): void
    {
        Bus::fake();
        $hash = hash('sha256', self::AUDIO_CONTENT);
        ProcessingLogScenario::audio()->completed()->state(['file_hash' => $hash])->create();
        $latest = ProcessingLogScenario::audio()->completed()->state(['file_hash' => $hash])->create();
        ProcessingLogScenario::audio()->failed()->state(['file_hash' => $hash])->create();

        $this->withToken($this->tokenFor($this->admin))
            ->postJson('/api/media/audio', ['file' => MediaUploadScenario::withContent('sermon.mp3', self::AUDIO_CONTENT, 'audio/mpeg')])
            ->assertStatus(202)
            ->assertJson(['processing_id' => $latest->processing_id]);

        $this->assertDatabaseCount('media_processing_logs', 3);
    }

    #[Test]
    public function a_cancelled_run_does_not_stop_its_file_from_being_uploaded_again(): void
    {
        Bus::fake();
        ProcessingLogScenario::audio()->state(['file_hash' => hash('sha256', self::AUDIO_CONTENT), 'status' => ProcessingStatus::Cancelled])->create();

        $this->withToken($this->tokenFor($this->admin))
            ->postJson('/api/media/audio', ['file' => MediaUploadScenario::withContent('sermon.mp3', self::AUDIO_CONTENT, 'audio/mpeg')])
            ->assertStatus(202)
            ->assertJsonMissing(['existing_run' => true]);

        $this->assertDatabaseCount('media_processing_logs', 2);
    }

    #[Test]
    public function a_historic_import_is_not_stopped_by_an_earlier_run_of_the_same_file(): void
    {
        Bus::fake();
        ProcessingLogScenario::audio()->completed()->state(['file_hash' => hash('sha256', self::AUDIO_CONTENT)])->create();
        $jobKey = str_repeat('f', 64);

        $result = app(UnifiedMediaProcessor::class)->process(
            'audio',
            MediaUploadScenario::withContent('sermon.mp3', self::AUDIO_CONTENT, 'audio/mpeg'),
            options: ['dedup_key' => $jobKey],
        );

        $this->assertDatabaseCount('media_processing_logs', 2);
        $this->assertDatabaseHas('media_processing_logs', ['processing_id' => $result->processingId, 'dedup_key' => $jobKey]);
    }

    // -------------------------------------------------------------------------
    // Terminal state frees the dedup slot
    // -------------------------------------------------------------------------

    #[Test]
    public function it_creates_new_run_when_asked_to_process_a_completed_file_again(): void
    {
        Bus::fake();

        $hash = hash('sha256', self::AUDIO_CONTENT);

        // Completed run: dedup_key is NULL (cleared on completion)
        ProcessingLogScenario::audio()
            ->completed()
            ->state([
                'file_hash' => $hash,
                'dedup_key' => null,
            ])
            ->create();

        $file = MediaUploadScenario::withContent('sermon.mp3', self::AUDIO_CONTENT, 'audio/mpeg');

        $response = $this->withToken($this->tokenFor($this->admin))
            ->postJson('/api/media/audio', ['file' => $file, 'process_again' => true])
            ->assertStatus(202);

        $this->assertDatabaseCount('media_processing_logs', 2);
        $this->assertNotNull($response->json('processing_id'));

        // New log should have a dedup_key set
        $newLog = MediaProcessingLog::query()
            ->where('processing_id', $response->json('processing_id'))
            ->first();

        $this->assertNotNull($newLog);
        $this->assertSame($this->dedupKey($hash, MediaType::Audio), $newLog->dedup_key);
    }

    // -------------------------------------------------------------------------
    // A run waiting for a person has done its work
    // -------------------------------------------------------------------------

    #[Test]
    public function a_file_whose_run_is_waiting_for_a_person_is_processed_again_only_when_asked(): void
    {
        Bus::fake();
        $this->ffprobeReads(['format_name' => 'mov,mp4,m4a,3gp,3g2,mj2', 'width' => 1920, 'height' => 1080, 'codec' => 'h264']);

        $waiting = ProcessingLogScenario::livestream()
            ->failed()
            ->state([
                'file_hash' => hash('sha256', self::LIVESTREAM_CONTENT),
                'dedup_key' => null,
                'current_step' => 'manual_review_required',
            ])
            ->create();
        $upload = fn (array $extra = []): TestResponse => $this->withToken($this->tokenFor($this->admin))->postJson('/api/media/livestream', [
            'file' => MediaUploadScenario::withContent('recording.mp4', self::LIVESTREAM_CONTENT, 'video/mp4'),
            ...$extra,
        ]);

        $upload()->assertStatus(202)->assertJson(['processing_id' => $waiting->processing_id, 'existing_run' => true]);
        $this->assertDatabaseCount('media_processing_logs', 1);

        $this->travel(2)->minutes(); // One large upload a minute is allowed.
        $upload(['process_again' => true])->assertStatus(202)->assertJsonMissing(['existing_run' => true]);
        $this->assertDatabaseCount('media_processing_logs', 2);
    }

    // -------------------------------------------------------------------------
    // Retried run reclaims the dedup slot (P3)
    // -------------------------------------------------------------------------

    #[Test]
    public function it_blocks_duplicate_upload_while_a_retried_run_is_pending(): void
    {
        Bus::fake();

        $hash = hash('sha256', self::AUDIO_CONTENT);
        $dedupKey = $this->dedupKey($hash, MediaType::Audio);

        // Simulates a run that was failed, then retried: resetForRetry restores dedup_key
        $retriedLog = ProcessingLogScenario::audio()
            ->pending()
            ->withOwner($this->admin)
            ->state([
                'file_hash' => $hash,
                'dedup_key' => $dedupKey,
            ])
            ->create();

        $file = MediaUploadScenario::withContent('sermon.mp3', self::AUDIO_CONTENT, 'audio/mpeg');

        $this->withToken($this->tokenFor($this->admin))
            ->postJson('/api/media/audio', ['file' => $file])
            ->assertStatus(202)
            ->assertJsonFragment(['processing_id' => $retriedLog->processing_id]);

        $this->assertDatabaseCount('media_processing_logs', 1);
    }

    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

    private function dedupKey(
        string $hash,
        MediaType $type,
        string $videoMode = MediaProcessingLog::VIDEO_PROCESSING_MODE_FULL_VIDEO,
        ?User $owner = null
    ): string {
        return MediaProcessingLog::makeDedupKey($hash, $type, $videoMode, $owner?->id ?? $this->admin->id);
    }

    private function tokenFor(User $user): string
    {
        return $user->createToken('test', [ApiTokenAbility::MediaProcess->value])
            ->plainTextToken;
    }
}
