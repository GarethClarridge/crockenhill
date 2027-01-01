<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Enums\ApiTokenAbility;
use App\Enums\MediaType;
use App\Enums\ProcessingIntent;
use App\Enums\ProcessingStatus;
use App\Enums\SermonService;
use App\Models\MediaProcessingLog;
use App\Models\User;
use App\Services\Processing\ProcessingRunOrchestrator;
use App\Services\Processing\UnifiedMediaProcessor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Symfony\Component\Process\Process;
use Tests\TestCase;
use Tests\Traits\BuildsTestScenarios;

/**
 * A service recorded in more than one part (two sides of a tape, a restarted
 * recorder) is uploaded as its parts in playing order and cut as one service.
 */
class WholeServicePartsUploadTest extends TestCase
{
    use BuildsTestScenarios;
    use RefreshDatabase;

    private User $admin;

    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();

        Config::set('media-processing.ffmpeg.ffprobe_path', '/usr/bin/ffprobe');
        Config::set('media-processing.ffmpeg.ffmpeg_path', '/usr/bin/ffmpeg');
        $this->fakeMediaDisks(['local', 'public']);
        $this->admin = $this->createVerifiedAdmin();
        $this->directory = sys_get_temp_dir().'/service-parts-'.uniqid();
        mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->directory.'/*') ?: []);
        rmdir($this->directory);

        parent::tearDown();
    }

    #[Test]
    public function the_parts_are_joined_in_order_into_one_working_source_with_its_joins_recorded(): void
    {
        Bus::fake();

        $this->upload(['parts' => [$this->wav('side-a.wav', 440, 2.0), $this->wav('side-b.wav', 880, 1.5)]])
            ->assertStatus(202);

        $run = MediaProcessingLog::query()->sole();
        $this->assertSame(MediaType::Audio, $run->processing_type);
        $this->assertSame(ProcessingIntent::WholeService, $run->processing_intent);
        $this->assertSame('service_audio', $run->processingPipelineProfile());

        $map = $run->serviceSourceMap();
        $this->assertNotNull($map);
        $this->assertSame(['side-a.wav', 'side-b.wav'], array_column($map->parts, 'source_key'));
        $this->assertSame([2.0], $map->joinSeconds());
        $this->assertEqualsWithDelta(3.5, $map->durationSeconds(), 0.001);

        $source = Storage::disk('local')->path((string) $run->source_file_path);
        $this->assertStringEndsWith('.flac', $source);
        $this->assertSame($map->workingSha256, hash_file('sha256', $source));
        $this->assertSame([basename($source)], array_map('basename', Storage::disk('local')->files('livestream/temp')));
        $this->assertTrue($run->sourceCapabilities()?->hasAudio);
        $this->assertEqualsWithDelta(3.5, (float) $run->duration, 0.05);
        Bus::assertBatched(fn ($batch): bool => true);
    }

    #[Test]
    public function the_dedup_key_is_the_ordered_membership_so_the_same_parts_in_another_order_are_another_service(): void
    {
        Bus::fake();
        $a = $this->wav('side-a.wav', 440, 1.0);
        $b = $this->wav('side-b.wav', 880, 1.0);

        $this->upload(['parts' => [$a, $b]])->assertStatus(202);
        $first = MediaProcessingLog::query()->sole();

        $this->upload(['parts' => [$this->wav('side-a.wav', 440, 1.0), $this->wav('side-b.wav', 880, 1.0)]])
            ->assertStatus(202)
            ->assertJsonFragment(['processing_id' => $first->processing_id]);
        $this->assertDatabaseCount('media_processing_logs', 1);

        $this->upload(['parts' => [$this->wav('side-b.wav', 880, 1.0), $this->wav('side-a.wav', 440, 1.0)]])
            ->assertStatus(202);
        $this->assertDatabaseCount('media_processing_logs', 2);

        $this->assertStringEndsWith(':whole_service', (string) $first->dedup_key);
        $this->assertNotSame(hash_file('sha256', $a->getPathname()), $first->file_hash);
    }

    #[Test]
    public function parts_that_have_been_processed_are_joined_again_only_when_asked(): void
    {
        Bus::fake();
        $parts = fn (): array => [$this->wav('side-a.wav', 440, 1.0), $this->wav('side-b.wav', 880, 1.0)];
        $this->upload(['parts' => $parts()])->assertStatus(202);
        $first = MediaProcessingLog::query()->sole();
        $first->update(['status' => ProcessingStatus::Completed, 'dedup_key' => null]);

        $this->upload(['parts' => $parts()])
            ->assertStatus(202)
            ->assertJson(['processing_id' => $first->processing_id, 'existing_run' => true]);
        $this->assertDatabaseCount('media_processing_logs', 1);

        $this->upload(['parts' => $parts(), 'process_again' => true])->assertStatus(202);
        $this->assertDatabaseCount('media_processing_logs', 2);
    }

    #[Test]
    public function a_historic_dispatch_keeps_its_own_job_key_and_names_the_service_date(): void
    {
        Bus::fake();
        $jobKey = str_repeat('f', 64);

        $result = app(UnifiedMediaProcessor::class)->processServiceParts(
            [$this->wav('side-a.wav', 440, 1.0), $this->wav('side-b.wav', 880, 1.0)],
            options: ['dedup_key' => $jobKey],
            serviceOverride: SermonService::Evening,
            serviceDateOverride: '2005-11-20',
        );

        $run = MediaProcessingLog::query()->where('processing_id', $result->processingId)->sole();
        $this->assertSame($jobKey, $run->dedup_key);
        $this->assertSame('2005-11-20', $run->extracted_date?->toDateString());
        $this->assertSame(SermonService::Evening, $run->extracted_service);
    }

    #[Test]
    public function parts_are_only_accepted_for_a_whole_service(): void
    {
        $this->withToken($this->token())
            ->postJson('/api/media/audio', ['parts' => [$this->wav('a.wav', 440, 1.0), $this->wav('b.wav', 880, 1.0)]])
            ->assertStatus(422)
            ->assertJsonValidationErrors('parts');
    }

    #[Test]
    public function a_service_in_parts_needs_at_least_two_and_not_a_file_beside_them(): void
    {
        $this->upload(['parts' => [$this->wav('a.wav', 440, 1.0)]])
            ->assertStatus(422)
            ->assertJsonValidationErrors('parts');

        $this->upload(['file' => $this->wav('c.wav', 440, 1.0), 'parts' => [$this->wav('a.wav', 440, 1.0), $this->wav('b.wav', 880, 1.0)]])
            ->assertStatus(422)
            ->assertJsonValidationErrors('file');
    }

    #[Test]
    public function a_part_without_sound_fails_the_upload_and_leaves_nothing_behind(): void
    {
        Bus::fake();
        $this->upload(['parts' => [$this->wav('a.wav', 440, 1.0), $this->headerOnlyWav('empty.wav')]])
            ->assertStatus(500);

        $this->assertDatabaseCount('media_processing_logs', 0);
        $this->assertSame([], Storage::disk('local')->allFiles('livestream/temp'));
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    /**
     * Review finding 8: the run was persisted before its chain was dispatched, and a dispatch
     * failure deleted the assembled source it names; the resubmission then deduplicated to a
     * pending row with nothing to process. The run owns the source once it names it.
     */
    #[Test]
    public function a_dispatch_failure_leaves_the_run_its_working_source_for_the_resubmission_and_retry(): void
    {
        $orchestrator = $this->mock(ProcessingRunOrchestrator::class);
        $orchestrator->shouldReceive('start')->once()->andThrow(new RuntimeException('Queue unavailable'));
        $parts = fn (): array => ['parts' => [$this->wav('side-a.wav', 440, 1.0), $this->wav('side-b.wav', 880, 1.0)]];

        $this->upload($parts())->assertServerError();

        $run = MediaProcessingLog::query()->sole();
        $this->assertNotNull($run->source_file_path);
        Storage::disk('local')->assertExists((string) $run->source_file_path);

        $this->assertStringContainsString($run->processing_id, (string) $this->upload($parts())->assertSuccessful()->getContent());
        $this->assertSame(1, MediaProcessingLog::query()->count(), 'The resubmission resolves to the pending run.');

        $orchestrator->shouldReceive('start')->once()->with(Mockery::on(fn (MediaProcessingLog $log): bool => $log->is($run)));
        app(ProcessingRunOrchestrator::class)->start($run->fresh());
        Storage::disk('local')->assertExists((string) $run->fresh()->source_file_path);
    }

    private function upload(array $payload): TestResponse
    {
        return $this->withToken($this->token())
            ->post('/api/media/audio', ['processing_intent' => 'whole_service', ...$payload], ['Accept' => 'application/json']);
    }

    private function token(): string
    {
        return $this->admin->createToken('test', [ApiTokenAbility::MediaProcess->value])->plainTextToken;
    }

    /** A WAV with a valid header and no samples: the right type, but nothing to decode. */
    private function headerOnlyWav(string $name): UploadedFile
    {
        $path = $this->directory.'/'.uniqid().'-'.$name;
        file_put_contents($path, 'RIFF'.pack('V', 36).'WAVEfmt '.pack('VvvVVvv', 16, 1, 1, 8000, 16000, 2, 16).'data'.pack('V', 0));

        return new UploadedFile($path, $name, 'audio/wav', null, true);
    }

    private function wav(string $name, int $frequency, float $seconds): UploadedFile
    {
        $path = $this->directory.'/'.uniqid().'-'.$name;
        $process = new Process([
            '/usr/bin/ffmpeg', '-v', 'error', '-nostdin', '-y', '-f', 'lavfi',
            '-i', "sine=frequency={$frequency}:sample_rate=8000:duration={$seconds}",
            '-ac', '1', '-c:a', 'pcm_s16le', $path,
        ]);
        $process->mustRun();

        return new UploadedFile($path, $name, 'audio/wav', null, true);
    }
}
