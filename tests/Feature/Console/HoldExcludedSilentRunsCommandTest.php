<?php

declare(strict_types=1);

namespace Tests\Feature\Console;

use App\Enums\ProcessingStatus;
use App\Enums\RecordingAvailability;
use App\Enums\SermonService;
use App\Jobs\AnalyzeSegments;
use App\Models\HistoricImportAlert;
use App\Models\HistoricImportJournalEntry;
use App\Models\HistoricImportOperation;
use App\Models\MediaProcessingLog;
use App\Models\Sermon;
use App\Services\HistoricMedia\HistoricRunExclusion;
use App\Services\Media\Video\VideoSegmentationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Mail;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\CreatesHistoricImportOperations;
use Tests\TestCase;

/** #1632: recordings already excluded as silent move to held for review, as a new one is held. */
class HoldExcludedSilentRunsCommandTest extends TestCase
{
    use CreatesHistoricImportOperations;
    use RefreshDatabase;

    private const array EVIDENCE = ['frame_count' => 21012, 'rms_log_path' => 'temp/rms.log', 'source_path' => null, 'source_sha256' => null];

    private HistoricImportOperation $operation;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->operation = $this->createHistoricImportOperation();
    }

    #[Test]
    public function a_dry_run_counts_them_and_changes_nothing(): void
    {
        $run = $this->excludedRun();
        $before = $run->getRawOriginal();

        $this->artisan('historic-import:hold-excluded-silent')
            ->expectsOutputToContain('To hold for review: 1')
            ->expectsOutputToContain('DRY RUN')
            ->assertSuccessful();

        $this->assertSame($before, $run->fresh()?->getRawOriginal());
        $this->assertSame(0, HistoricImportAlert::query()->count());
    }

    #[Test]
    public function an_excluded_run_ends_as_a_new_silent_one_does(): void
    {
        $excluded = $this->excludedRun();
        $new = MediaProcessingLog::factory()->livestream()->processing()->create($this->facts('2009-06-21'));
        $analysis = Mockery::mock(VideoSegmentationService::class);
        $analysis->shouldReceive('analyzeSegments')->once()->andReturn([
            'segments' => [],
            'threshold_metadata' => ['method' => 'not_applicable', 'threshold' => 0.0],
            'silence_evidence' => Arr::only(self::EVIDENCE, ['frame_count', 'rms_log_path']),
        ]);
        $this->handleJob(new AnalyzeSegments($new), $analysis);

        $this->artisan('historic-import:hold-excluded-silent', ['--apply' => true])
            ->expectsOutputToContain('Held for review: 1')
            ->assertSuccessful();

        $kept = ' This copy is kept for '.config('media-processing.processing.failed_recording_retention_days').' days.';
        $state = static function (MediaProcessingLog $run) use ($kept): array {
            $run->refresh();
            $review = Arr::except($run->manualReviewMetadata(), 'flagged_at');

            return [
                'status' => $run->status,
                'step' => $run->current_step,
                'completed' => $run->completed_at,
                'dedup' => $run->dedup_key,
                // The old run's working copy was deleted when it was excluded, so it is not said to be kept.
                'message' => str_replace($kept, '', (string) $run->error_message),
                'review' => [...$review, 'reason_message' => str_replace($kept, '', (string) $review['reason_message'])],
                'evidence' => $run->processing_metadata->toArray()['silent_source'],
                'excluded' => $run->isExcluded(),
                'held' => $run->requiresManualSermonReview(),
                'sermon' => $run->sermon?->only(['title', 'recording_availability', 'historic_import_operation_id']),
                'alerts' => HistoricImportAlert::query()->where('media_processing_log_id', $run->id)->pluck('kind')->all(),
            ];
        };

        $this->assertEquals($state($new), $state($excluded));
        $this->assertSame(ProcessingStatus::Failed, $excluded->status);
        $this->assertTrue($excluded->requiresManualSermonReview());
        $this->assertTrue($excluded->sermon?->hasNoRecording());
        $this->assertStringNotContainsString('kept for', (string) $excluded->error_message);
        $this->assertSame('source_audio_silent', $excluded->processing_metadata->toArray()['rescinded_exclusions'][0]['reason']);
        $this->assertTrue(MediaProcessingLog::query()->awaitingManualSermonReview()->whereKey($excluded->id)->exists());
        Mail::assertNothingQueued();
    }

    #[Test]
    public function a_second_run_changes_nothing_and_a_run_closed_by_hand_afterwards_stays_closed(): void
    {
        $run = $this->excludedRun();
        $this->artisan('historic-import:hold-excluded-silent', ['--apply' => true])->assertSuccessful();
        $held = $run->fresh()?->getRawOriginal();
        $journal = HistoricImportJournalEntry::query()->count();

        $this->artisan('historic-import:hold-excluded-silent', ['--apply' => true])
            ->expectsOutputToContain('Held for review: 0')
            ->assertSuccessful();

        $this->assertSame($held, $run->fresh()?->getRawOriginal());
        $this->assertSame($journal, HistoricImportJournalEntry::query()->count());

        $silent = MediaProcessingLog::EXCLUSION_REASON_SOURCE_AUDIO_SILENT;
        $exclusion = app(HistoricRunExclusion::class);
        $exclusion->apply($this->operation, $exclusion->inspect($this->operation, [$run->processing_id], $silent), $silent, 'There is no copy with sound.');

        $this->artisan('historic-import:hold-excluded-silent', ['--apply' => true])
            ->expectsOutputToContain('1 closed by a person')
            ->assertSuccessful();

        $this->assertTrue($run->fresh()?->isExcludedSilentAudio());
    }

    #[Test]
    public function what_a_person_confirmed_about_the_sermons_lost_file_is_kept(): void
    {
        $this->excludedRun();
        $sermon = Sermon::query()->whereDate('date', '2009-06-14')->sole();
        $sermon->forceFill([
            'recording_availability' => RecordingAvailability::NoRecording,
            'recording_metadata' => ['no_recording' => ['previous_audio_file_path' => 'sermons/old.mp3', 'confirmed' => ['note' => 'Listened to it.']]],
        ])->save();

        $this->artisan('historic-import:hold-excluded-silent', ['--apply' => true])->assertSuccessful();

        $record = $sermon->refresh()->recording_metadata['no_recording'];
        $this->assertSame('sermons/old.mp3', $record['previous_audio_file_path']);
        $this->assertSame(['note' => 'Listened to it.'], $record['confirmed']);
    }

    #[Test]
    public function other_exclusions_replaced_runs_and_unfinished_runs_are_left_alone(): void
    {
        $other = $this->excludedRun();
        $other->putExclusion(MediaProcessingLog::EXCLUSION_REASON_PRIVATE_OCCASION, ['recorded_by' => 'operator']);
        $replaced = $this->excludedRun(['superseded_at' => now()]);
        $unfinished = $this->excludedRun(['status' => ProcessingStatus::Processing]);
        $runs = [$other, $replaced, $unfinished];
        $before = array_map(static fn (MediaProcessingLog $run): ?array => $run->fresh()?->getRawOriginal(), $runs);

        $this->artisan('historic-import:hold-excluded-silent', ['--apply' => true])
            ->expectsOutputToContain('Held for review: 0')
            ->expectsOutputToContain('1 replaced, 1 not finished')
            ->expectsOutputToContain('Excluded for other reasons, not touched: 1')
            ->assertSuccessful();

        $this->assertSame($before, array_map(static fn (MediaProcessingLog $run): ?array => $run->fresh()?->getRawOriginal(), $runs));
    }

    #[Test]
    public function a_run_that_cannot_be_recorded_keeps_its_exclusion_and_the_rest_go_on(): void
    {
        $broken = $this->excludedRun();
        $broken->writeProcessingMetadata(static fn (array $metadata): array => [...$metadata, 'historic_import' => ['operation_id' => 'another-operation']]);
        $sound = $this->excludedRun();

        $this->artisan('historic-import:hold-excluded-silent', ['--apply' => true])
            ->expectsOutputToContain("Run {$broken->id} was not changed")
            ->assertFailed();

        $this->assertTrue($broken->refresh()->isExcludedSilentAudio());
        $this->assertSame(ProcessingStatus::Completed, $broken->status);
        $this->assertTrue($sound->refresh()->requiresManualSermonReview());
    }

    /** @param  array<string, mixed>  $attributes */
    private function excludedRun(array $attributes = []): MediaProcessingLog
    {
        $run = MediaProcessingLog::factory()->livestream()->completed()->create([...$this->facts('2009-06-14'), 'sermon_id' => null, 'current_step' => 'completed', ...$attributes]);
        $run->putExclusion(MediaProcessingLog::EXCLUSION_REASON_SOURCE_AUDIO_SILENT, self::EVIDENCE);

        return $run->refresh();
    }

    /** @return array<string, mixed> */
    private function facts(string $date): array
    {
        Sermon::query()->whereDate('date', $date)->exists() || Sermon::factory()->create([
            'date' => $date, 'service' => SermonService::Evening, 'title' => 'Faith Under Trial', 'audio_file_path' => null, 'video_file_path' => null,
        ]);

        return [
            'historic_import_operation_id' => $this->operation->id,
            'rms_log_path' => 'temp/rms.log',
            'extracted_date' => $date,
            'extracted_service' => SermonService::Evening,
        ];
    }
}
