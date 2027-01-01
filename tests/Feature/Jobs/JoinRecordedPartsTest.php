<?php

declare(strict_types=1);

namespace Tests\Feature\Jobs;

use App\Actions\DeleteLivestreamUpload;
use App\Data\ProcessingResult;
use App\Data\RecordedParts;
use App\Enums\MediaType;
use App\Enums\ProcessingIntent;
use App\Enums\ProcessingStatus;
use App\Enums\SermonService;
use App\Exceptions\RecordingPartsException;
use App\Jobs\CleanupTemporaryFiles;
use App\Jobs\JoinRecordedParts;
use App\Models\MediaProcessingLog;
use App\Models\User;
use App\Services\Media\RecordedPartInspector;
use App\Services\Media\Video\RecordingConcatenator;
use App\Services\Media\Video\VideoStorageService;
use App\Services\Processing\ProcessingRunOrchestrator;
use App\Services\Processing\UnifiedMediaProcessor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Tests\Support\RecordingFixture;
use Tests\TestCase;

class JoinRecordedPartsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'media-processing.ffmpeg.ffmpeg_path' => RecordingFixture::FFMPEG,
            'media-processing.ffmpeg.ffprobe_path' => '/usr/bin/ffprobe',
        ]);
        Storage::fake('local');
        Storage::fake('public');
        Storage::disk('local')->makeDirectory('temp/livewire-upload');
        Bus::fake();
        $this->actingAs(User::factory()->crockenhillAdmin()->create());
    }

    #[Test]
    public function the_parts_make_one_run_that_only_joins_until_it_has_its_recording(): void
    {
        $run = $this->startVideoRun();

        $this->assertDatabaseCount('media_processing_logs', 1);
        $this->assertSame(MediaType::Livestream, $run->processing_type);
        $this->assertNull($run->source_file_path);
        $this->assertTrue($run->awaitsJoiningOfParts());
        $this->assertSame('2026-02-22', $run->extracted_date?->toDateString());
        $this->assertSame(SermonService::Morning, $run->extracted_service);
        Bus::assertChained([JoinRecordedParts::class]);
        Bus::assertNothingBatched();
    }

    #[Test]
    public function the_joined_recording_carries_each_part_at_its_place_and_the_parts_are_unchanged(): void
    {
        $run = $this->startVideoRun();
        $hashes = $this->partHashes($run);

        $this->join($run);

        $run->refresh();
        $joined = Storage::disk('local')->path((string) $run->source_file_path);
        $this->assertStringEndsWith('.mkv', $joined);
        $this->assertFalse($run->awaitsJoiningOfParts());

        $map = $run->serviceSourceMap();
        $this->assertNotNull($map);
        $this->assertEqualsWithDelta(3.0, $map->joinSeconds()[0], 0.05);
        $this->assertEqualsWithDelta(5.0, (float) $run->duration, 0.1);
        $this->assertSame(['2026-02-22 10-30-00.mp4', '2026-02-22 10-32-03.mp4'], array_column($map->parts, 'source_key'));

        // Silent red, then sounding blue: picture and sound change at the join the map records.
        $join = $map->joinSeconds()[0];
        $this->assertSame('red', RecordingFixture::colourAt($joined, $join - 0.2));
        $this->assertSame('blue', RecordingFixture::colourAt($joined, $join + 0.2));
        $this->assertFalse(RecordingFixture::hasSoundBetween($joined, $join - 0.6, $join - 0.1));
        $this->assertTrue(RecordingFixture::hasSoundBetween($joined, $join + 0.1, $join + 0.6));

        $this->assertSame($hashes, $this->partHashes($run));
        $this->assertEqualsWithDelta(120, $run->recordedParts()?->gaps()[0], 0.1);
        // The run goes on as any livestream does.
        Bus::assertBatchCount(1);
        $this->assertDatabaseCount('media_processing_logs', 1);
    }

    #[Test]
    public function parts_in_different_formats_are_encoded_as_one(): void
    {
        $run = $this->startVideoRun(secondPart: ['-ar', '44100', '-ac', '1']);

        $this->join($run);

        $run->refresh();
        $joined = Storage::disk('local')->path((string) $run->source_file_path);
        $this->assertStringEndsWith('.mp4', $joined);
        $join = (float) $run->serviceSourceMap()?->joinSeconds()[0];
        $this->assertSame('red', RecordingFixture::colourAt($joined, $join - 0.2));
        $this->assertSame('blue', RecordingFixture::colourAt($joined, $join + 0.2));
        $this->assertTrue(RecordingFixture::hasSoundBetween($joined, $join + 0.1, $join + 0.6));
    }

    /**
     * MP4 and MKV count time in different units, so copying one after the other would misplace the second.
     */
    #[Test]
    #[TestWith(['mp4', 'mkv'])]
    #[TestWith(['mkv', 'mp4'])]
    public function parts_of_one_format_in_different_containers_keep_their_timing(string $first, string $second): void
    {
        $run = $this->start(MediaType::Livestream, [
            "part 1.{$first}" => fn (string $path): string => RecordingFixture::video($path, 3, volume: 0),
            "part 2.{$second}" => fn (string $path): string => RecordingFixture::video($path, 4, 'blue'),
        ]);

        $this->join($run);

        $run->refresh();
        $this->assertNotNull($run->source_file_path);
        $joined = Storage::disk('local')->path($run->source_file_path);
        $this->assertStringEndsWith('.mp4', $joined);
        $this->assertEqualsWithDelta(7.0, (float) $run->duration, 0.1);
        $join = (float) $run->serviceSourceMap()?->joinSeconds()[0];
        $this->assertEqualsWithDelta(3.0, $join, 0.05);
        $this->assertSame('red', RecordingFixture::colourAt($joined, $join - 0.2));
        $this->assertSame('blue', RecordingFixture::colourAt($joined, $join + 0.2));
        $this->assertSame('blue', RecordingFixture::colourAt($joined, 6.7));
        $this->assertFalse(RecordingFixture::hasSoundBetween($joined, $join - 0.6, $join - 0.1));
        $this->assertTrue(RecordingFixture::hasSoundBetween($joined, 6.4, 6.9));
    }

    #[Test]
    public function sound_alone_is_joined_and_processed_as_a_whole_service(): void
    {
        $run = $this->start(MediaType::Audio, [
            'side A.wav' => fn (string $path): string => RecordingFixture::audio($path, 2),
            'side B.wav' => fn (string $path): string => RecordingFixture::audio($path, 1.5, 880),
        ]);
        $this->assertSame(ProcessingIntent::WholeService, $run->processing_intent);

        $this->join($run);

        $run->refresh();
        $this->assertStringEndsWith('.flac', (string) $run->source_file_path);
        $this->assertSame([2.0], $run->serviceSourceMap()?->joinSeconds());
        $this->assertTrue($run->sourceCapabilities()?->hasAudio);
        $this->assertSame([null], $run->recordedParts()?->gaps());
        Bus::assertBatchCount(1);
    }

    #[Test]
    public function an_interrupted_join_leaves_nothing_behind_and_a_retry_joins_again(): void
    {
        $run = $this->startVideoRun();
        $this->mock(RecordingConcatenator::class)->shouldReceive('copy')->once()
            ->andReturnUsing(function (array $files, string $output): void {
                file_put_contents($output, 'half');

                throw new RuntimeException('FFmpeg concat did not finish in time.');
            });

        try {
            $this->join($run);
            $this->fail('The failure should reach the queue.');
        } catch (RuntimeException $exception) {
            $this->assertSame('FFmpeg concat did not finish in time.', $exception->getMessage());
        }

        $run->refresh();
        $this->assertNull($run->source_file_path);
        $this->assertTrue($run->awaitsJoiningOfParts());
        $this->assertCount(2, Storage::disk('local')->files('livestream/temp'), 'Only the parts are left.');
        Bus::assertNothingBatched();

        $this->app->forgetInstance(RecordingConcatenator::class);
        $run->update(['status' => ProcessingStatus::Failed]);
        Bus::fake();
        $this->assertTrue($this->app->make(ProcessingRunOrchestrator::class)->retry($run->fresh())->success);
        Bus::assertChained([JoinRecordedParts::class]);
        $this->join($run->fresh());

        $this->assertFalse($run->fresh()->awaitsJoiningOfParts());
        Bus::assertBatchCount(1);
    }

    #[Test]
    public function a_part_that_has_gone_fails_the_run_with_the_reason_and_starts_nothing(): void
    {
        $run = $this->startVideoRun();
        Storage::disk('local')->delete($run->recordedParts()?->paths()[1] ?? '');

        $job = (new JoinRecordedParts($run))->withFakeQueueInteractions();
        $this->app->call([$job, 'handle']);

        $job->assertFailedWith(RecordingPartsException::class);
        $this->assertNull($run->fresh()->source_file_path);
        Bus::assertNothingBatched();
    }

    #[Test]
    public function a_joined_recording_of_the_wrong_length_is_not_used(): void
    {
        $run = $this->startVideoRun();
        $this->mock(RecordingConcatenator::class)->shouldReceive('copy')->once()
            ->andReturnUsing(fn (array $files, string $output): bool => copy($files[1], $output));

        $job = (new JoinRecordedParts($run))->withFakeQueueInteractions();
        $this->app->call([$job, 'handle']);

        $job->assertFailedWith(RecordingPartsException::class);
        $this->assertNull($run->fresh()->source_file_path);
        $this->assertCount(2, Storage::disk('local')->files('livestream/temp'));
        Bus::assertNothingBatched();
    }

    #[Test]
    public function a_run_cancelled_during_the_join_stays_cancelled(): void
    {
        $run = $this->startVideoRun();
        $this->mock(RecordingConcatenator::class)->shouldReceive('copy')->once()
            ->andReturnUsing(function (array $files, string $output) use ($run): void {
                (new RecordingConcatenator)->copy($files, $output);
                MediaProcessingLog::query()->whereKey($run->id)->update(['status' => ProcessingStatus::Cancelled]);
            });

        $this->join($run);

        $this->assertSame(ProcessingStatus::Cancelled, $run->fresh()->status);
        $this->assertNull($run->fresh()->source_file_path);
        $this->assertCount(2, Storage::disk('local')->files('livestream/temp'));
        Bus::assertNothingBatched();
    }

    #[Test]
    public function an_attempt_cut_short_after_the_join_only_starts_the_run(): void
    {
        $run = $this->startVideoRun();
        $this->join($run);
        $source = $run->fresh()->source_file_path;
        $this->mock(RecordingConcatenator::class)->shouldNotReceive('copy');

        $this->join($run);

        $this->assertSame($source, $run->fresh()->source_file_path);
    }

    #[Test]
    public function what_another_step_records_during_the_join_is_kept(): void
    {
        $run = $this->startVideoRun();
        $this->mock(RecordingConcatenator::class)->shouldReceive('copy')->once()
            ->andReturnUsing(function (array $files, string $output) use ($run): void {
                (new RecordingConcatenator)->copy($files, $output);
                MediaProcessingLog::query()->findOrFail($run->id)
                    ->writeProcessingMetadata(static fn (array $metadata): array => [...$metadata, 'recorded_meanwhile' => true]);
            });

        $this->join($run);

        $this->assertTrue(data_get($run->fresh()->processing_metadata?->toArray(), 'recorded_meanwhile'));
        $this->assertNotNull($run->fresh()->serviceSourceMap());
    }

    #[Test]
    public function the_same_parts_are_not_processed_twice(): void
    {
        $run = $this->startVideoRun();
        Bus::fake();

        $again = $this->submit(MediaType::Livestream, $run->recordedParts()?->at($this->heldCopies($run)));

        $this->assertTrue($again->existingRun);
        $this->assertSame($run->processing_id, $again->processingId);
        $this->assertDatabaseCount('media_processing_logs', 1);
        Bus::assertNothingDispatched();
    }

    #[Test]
    public function parts_in_no_settled_order_are_refused(): void
    {
        $run = $this->startVideoRun();
        $parts = $run->recordedParts()?->at($this->heldCopies($run))->withMoved(0, 1);

        $this->expectException(RecordingPartsException::class);

        $this->submit(MediaType::Livestream, $parts);
    }

    #[Test]
    public function the_parts_are_kept_as_long_as_the_recording_a_review_needs(): void
    {
        $run = $this->startVideoRun();
        $this->join($run);
        $run->refresh()->update(['status' => ProcessingStatus::Failed, 'current_step' => 'manual_review_required']);
        $kept = [(string) $run->source_file_path, ...($run->recordedParts()?->paths() ?? [])];
        $this->handleJob(new CleanupTemporaryFiles($run), app(VideoStorageService::class));
        Storage::disk('local')->assertExists($kept);

        foreach ($kept as $path) {
            touch(Storage::disk('local')->path($path), now()->subDays(30)->timestamp);
        }

        MediaProcessingLog::query()->whereKey($run->id)->update(['updated_at' => now()->subDays(30), 'completed_at' => now()->subDays(30)]);
        $this->artisan('media:cleanup-temp-files')->assertSuccessful();
        Storage::disk('local')->assertExists($kept);

        $run->fresh()->update(['status' => ProcessingStatus::Completed, 'current_step' => 'completed']);
        $this->handleJob(new CleanupTemporaryFiles($run->fresh()), app(VideoStorageService::class));
        Storage::disk('local')->assertMissing($kept);
    }

    #[Test]
    public function deleting_the_upload_deletes_its_parts(): void
    {
        $run = $this->startVideoRun();
        $this->join($run);

        $run->fresh()->update(['status' => ProcessingStatus::Cancelled]);
        app(DeleteLivestreamUpload::class)->execute($run->fresh());

        $this->assertDatabaseCount('media_processing_logs', 0);
        $this->assertSame([], Storage::disk('local')->files('livestream/temp'));
    }

    /** @param  list<string>  $secondPart  extra output arguments that change its format */
    private function startVideoRun(array $secondPart = []): MediaProcessingLog
    {
        return $this->start(MediaType::Livestream, [
            '2026-02-22 10-32-03.mp4' => fn (string $path): string => RecordingFixture::video($path, 2, 'blue', arguments: $secondPart),
            '2026-02-22 10-30-00.mp4' => fn (string $path): string => RecordingFixture::video($path, 3, volume: 0),
        ]);
    }

    /** @param  array<string, callable(string): string>  $recordings  in the order they were chosen */
    private function start(MediaType $type, array $recordings): MediaProcessingLog
    {
        $files = [];

        foreach ($recordings as $name => $make) {
            $path = 'temp/livewire-upload/'.count($files).'.'.pathinfo($name, PATHINFO_EXTENSION);
            $files[] = ['name' => $name, 'path' => $path, 'full_path' => $make(Storage::disk('local')->path($path))];
        }

        $result = $this->submit($type, app(RecordedPartInspector::class)->inspect($files, $type));
        $this->assertTrue($result->success);
        Storage::disk('local')->deleteDirectory('temp/livewire-upload');

        return MediaProcessingLog::query()->where('processing_id', $result->processingId)->sole();
    }

    private function submit(MediaType $type, ?RecordedParts $parts): ProcessingResult
    {
        $this->assertNotNull($parts);

        return app(UnifiedMediaProcessor::class)->processRecordedParts($type, $parts, serviceOverride: SermonService::Morning);
    }

    private function join(MediaProcessingLog $run): void
    {
        $this->app->call([new JoinRecordedParts($run), 'handle']);
    }

    /** @return list<string> */
    private function heldCopies(MediaProcessingLog $run): array
    {
        return array_map(static function (string $path): string {
            $held = 'temp/livewire-upload/'.basename($path);
            Storage::disk('local')->copy($path, $held);

            return $held;
        }, $run->recordedParts()?->paths() ?? []);
    }

    /** @return list<string|false> */
    private function partHashes(MediaProcessingLog $run): array
    {
        return array_map(static fn (string $path): string|false => hash_file('sha256', Storage::disk('local')->path($path)), $run->recordedParts()?->paths() ?? []);
    }
}
