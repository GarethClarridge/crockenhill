<?php

declare(strict_types=1);

namespace Tests\Integration\Jobs;

use App\Data\LivestreamSegment;
use App\Data\ServiceSourceMap;
use App\Enums\ProcessingIntent;
use App\Enums\ProcessingStatus;
use App\Enums\SermonService;
use App\Enums\TalkType;
use App\Jobs\AnalyzeSegments;
use App\Jobs\TranscribeFullService;
use App\Livewire\Admin\ChurchServices\ListHeldSermonRuns;
use App\Mail\ManualReviewRequired;
use App\Models\HistoricImportAlert;
use App\Models\MediaProcessingLog;
use App\Models\Sermon;
use App\Models\SermonProcessingStep;
use App\Models\User;
use App\Services\HistoricMedia\HistoricProcessingResultReadinessService;
use App\Services\Media\Video\VideoSegmentationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\CreatesHistoricImportOperations;
use Tests\TestCase;

/**
 * An uploaded recording with no usable audio is kept and held for the operator (#1504).
 *
 * A historic one is a first-class, terminal exclusion — not a failure. AnalyzeSegments must record the evidence,
 * skip TranscribeFullService and DetectServiceStructure (there is nothing
 * for them to read), and still release the run's staging bytes rather than
 * stranding them the way a thrown exception would.
 *
 * @see docs/archived-plans/SILENT-SOURCE-EXCLUSION-AND-ALERT-VISIBILITY-2026-09-01.md
 */
class AnalyzeSegmentsSilentSourceExclusionTest extends TestCase
{
    use CreatesHistoricImportOperations;
    use RefreshDatabase;

    #[Test]
    public function it_excludes_a_silent_run_and_still_releases_its_staging_bytes(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('temp/source-silent.mp4', 'not really a video');

        $processingLog = MediaProcessingLog::factory()->livestream()->processing()->create([
            'rms_log_path' => 'temp/rms.log',
            'historic_import_operation_id' => $this->createHistoricImportOperation()->id,
            'source_file_path' => 'temp/source-silent.mp4',
            'sermon_start_time' => null,
            'sermon_end_time' => null,
        ]);

        $mockService = Mockery::mock(VideoSegmentationService::class);
        $mockService->shouldReceive('analyzeSegments')
            ->once()
            ->andReturn([
                'segments' => [],
                'threshold_metadata' => ['method' => 'not_applicable', 'threshold' => 0.0],
                'silence_evidence' => ['frame_count' => 21012, 'rms_log_path' => 'temp/rms.log'],
            ]);

        $job = new AnalyzeSegments($processingLog);
        $job->handle($mockService);

        $processingLog->refresh();

        // Terminal disposition: excluded runs complete (there is nothing to
        // extract), never fail — and never touch Whisper or the LLM.
        $this->assertSame(ProcessingStatus::Completed, $processingLog->status);
        $this->assertTrue($processingLog->isExcludedSilentAudio());
        $this->assertEquals(
            ['frame_count' => 21012, 'rms_log_path' => 'temp/rms.log', 'source_path' => null, 'source_sha256' => null],
            $processingLog->silentAudioExclusionEvidence(),
        );
        $this->assertNull($processingLog->sermon_start_time);
        $this->assertNull($processingLog->sermon_end_time);

        $this->assertSame(
            ProcessingStatus::Completed,
            SermonProcessingStep::query()
                ->where('processing_id', $processingLog->processing_id)
                ->where('step', 'analyzing_segments')
                ->value('status'),
        );

        // The chain was cleared rather than left to run through jobs that
        // assume a resolvable sermon baseline or authoritative sections.
        $this->assertSame([], $job->chained);

        // CleanupTemporaryFiles is dispatched directly (QUEUE_CONNECTION=sync
        // in tests runs it inline) and actually released the staged source —
        // the constraint the plan exists to prove, not just the disposition.
        Storage::disk('local')->assertMissing('temp/source-silent.mp4');
    }

    /** #1504: it used to be deleted, and the run listed as finished, with nobody told. */
    #[Test]
    public function an_uploaded_silent_recording_is_kept_and_held_and_the_operator_is_told_once(): void
    {
        Mail::fake();
        Storage::fake('local');
        Storage::disk('local')->put('livestream/temp/silent.mp4', 'silent recording');
        $processingLog = MediaProcessingLog::factory()->livestream()->processing()->create([
            'rms_log_path' => 'temp/rms.log',
            'source_file_path' => 'livestream/temp/silent.mp4',
        ]);
        $job = (new AnalyzeSegments($processingLog))->chain([new TranscribeFullService($processingLog)]);

        $job->handle($this->silentAnalysis());

        $processingLog->refresh();
        Storage::disk('local')->assertExists('livestream/temp/silent.mp4');
        $this->assertSame(ProcessingStatus::Failed, $processingLog->status);
        $this->assertStringContainsString('silent from start to end', (string) $processingLog->error_message);
        $this->assertSame([], $job->chained);
        Mail::assertQueuedCount(1);
        Mail::assertQueued(ManualReviewRequired::class);

        $this->actingAs(User::factory()->admin()->create());
        Livewire::test(ListHeldSermonRuns::class)
            ->assertSee('Silent recording')
            ->assertSee('silent from start to end');

        // Nothing can be cut from it, so the hold keeps it no longer than a failed run's recording.
        $this->artisan('media:cleanup-temp-files')->assertSuccessful();
        Storage::disk('local')->assertExists('livestream/temp/silent.mp4');
        $this->travel(15)->days();
        $this->artisan('media:cleanup-temp-files')->assertSuccessful();
        Storage::disk('local')->assertMissing('livestream/temp/silent.mp4');
    }

    #[Test]
    public function a_service_recorded_in_parts_names_every_part_in_its_silence_evidence(): void
    {
        Storage::fake('local');
        $processingLog = MediaProcessingLog::factory()->audio()->processing()->create([
            'processing_intent' => ProcessingIntent::WholeService,
            'historic_import_operation_id' => $this->createHistoricImportOperation()->id,
            'rms_log_path' => 'temp/rms.log',
        ]);
        $map = new ServiceSourceMap([
            ['ordinal' => 1, 'source_key' => 'side-a', 'sha256' => str_repeat('a', 64), 'bytes' => 10, 'decoded_samples' => 100, 'source_sample_rate' => 100, 'axis_start_sample' => 0, 'axis_end_sample' => 100],
            ['ordinal' => 2, 'source_key' => 'side-b', 'sha256' => str_repeat('b', 64), 'bytes' => 10, 'decoded_samples' => 50, 'source_sample_rate' => 100, 'axis_start_sample' => 100, 'axis_end_sample' => 150],
        ], 100, 1, 150, null, null);
        $processingLog->putServiceSourceMap($map);

        $mockService = Mockery::mock(VideoSegmentationService::class);
        $mockService->shouldReceive('analyzeSegments')->once()->andReturn([
            'segments' => [],
            'threshold_metadata' => ['method' => 'not_applicable', 'threshold' => 0.0],
            'silence_evidence' => ['frame_count' => 15, 'rms_log_path' => 'temp/rms.log'],
        ]);

        (new AnalyzeSegments($processingLog->fresh()))->handle($mockService);

        $evidence = $processingLog->fresh()->silentAudioExclusionEvidence();
        $this->assertSame($map->sha256(), $evidence['source_map_sha256'] ?? null);
        $this->assertSame(['side-a', 'side-b'], array_column($evidence['source_parts'] ?? [], 'source_key'));
    }

    #[Test]
    public function it_records_the_exclusion_through_the_historic_alert_channel(): void
    {
        Storage::fake('local');

        $operation = $this->createHistoricImportOperation();
        $processingLog = MediaProcessingLog::factory()->livestream()->processing()->create([
            'historic_import_operation_id' => $operation->id,
            'rms_log_path' => 'temp/rms.log',
            'processing_metadata' => [
                'historic_import' => [
                    'operation_id' => $operation->operation_id,
                    'sources' => [
                        ['path' => '2026-04-02-evening/source.webm', 'size' => 183_569_962, 'mtime' => 1_700_000_000, 'sha256' => str_repeat('d', 64)],
                    ],
                ],
            ],
        ]);

        $mockService = Mockery::mock(VideoSegmentationService::class);
        $mockService->shouldReceive('analyzeSegments')
            ->once()
            ->andReturn([
                'segments' => [],
                'threshold_metadata' => ['method' => 'not_applicable', 'threshold' => 0.0],
                'silence_evidence' => ['frame_count' => 21012, 'rms_log_path' => 'temp/rms.log'],
            ]);

        (new AnalyzeSegments($processingLog))->handle($mockService);

        $processingLog->refresh();

        $this->assertSame(
            str_repeat('d', 64),
            $processingLog->silentAudioExclusionEvidence()['source_sha256'] ?? null,
        );

        $this->assertDatabaseHas('historic_import_alerts', [
            'historic_import_operation_id' => $operation->id,
            'kind' => 'excluded_source_audio_silent',
            'severity' => 'warning',
        ]);

        // No email: historic notification_mode is external_disabled, and the
        // alert channel is the only durable record of why the run stopped.
        $alert = HistoricImportAlert::query()
            ->where('historic_import_operation_id', $operation->id)
            ->where('kind', 'excluded_source_audio_silent')
            ->firstOrFail();

        $this->assertSame(21012, $alert->payload['facts']['frame_count']);
        $this->assertSame('2026-04-02-evening/source.webm', $alert->payload['facts']['source_path']);
    }

    /**
     * R2: a silent recording of a sermon the records confirm keeps that sermon's record, with no
     * media, so the gap in its series shows. With nothing to confirm a sermon, nothing is made.
     */
    #[Test]
    public function a_silent_recording_of_a_confirmed_sermon_keeps_its_record(): void
    {
        Storage::fake('local');
        $processingLog = MediaProcessingLog::factory()->audio()->processing()->create([
            'processing_intent' => ProcessingIntent::WholeService,
            'rms_log_path' => 'temp/rms.log',
            'historic_import_operation_id' => $this->createHistoricImportOperation()->id,
            'extracted_date' => '2009-06-14',
            'extracted_service' => SermonService::Evening,
            'processing_metadata' => ['historic_import' => ['editorial_facts' => ['title' => 'Faith Under Trial', 'speaker' => 'Pastor Example']]],
        ]);

        (new AnalyzeSegments($processingLog))->handle($this->silentAnalysis());

        $sermon = Sermon::query()->whereDate('date', '2009-06-14')->sole();
        $this->assertSame('Faith Under Trial', $sermon->title);
        $this->assertTrue($sermon->hasNoRecording());
        $this->assertSame('exact_silence', $sermon->recording_metadata['no_recording']['reason']);
        $this->assertSame($sermon->id, $processingLog->fresh()->sermon_id);

        // Review finding 5: the exclusion that stops speech analysis does not stop the record's export.
        $reasons = app(HistoricProcessingResultReadinessService::class)->audit($processingLog->fresh())->reasons;
        $this->assertSame([], array_values(array_filter($reasons, static fn (string $reason): bool => str_contains($reason, 'excluded'))), implode("\n", $reasons));
        $this->assertSame([], array_values(array_filter($reasons, static fn (string $reason): bool => str_starts_with($reason, 'Main sermon'))), implode("\n", $reasons));
    }

    /**
     * Review finding 15 (2026-11-23): on a paired tape the occasion holds two sermons, and the record went to whichever
     * came first. It goes to the survivor the identity binding names.
     */
    #[Test]
    public function a_silent_paired_tape_keeps_the_record_on_its_bound_survivor(): void
    {
        Storage::fake('local');
        $absorbed = Sermon::factory()->create(['date' => '2009-06-14', 'service' => SermonService::Evening, 'content_type' => TalkType::Sermon, 'audio_file_path' => null]);
        $survivor = Sermon::factory()->create(['date' => '2009-06-14', 'service' => SermonService::Evening, 'content_type' => TalkType::Sermon, 'audio_file_path' => null]);
        $processingLog = MediaProcessingLog::factory()->audio()->processing()->create([
            'processing_intent' => ProcessingIntent::WholeService, 'rms_log_path' => 'temp/rms.log',
            'extracted_date' => '2009-06-14', 'extracted_service' => SermonService::Evening,
            'processing_metadata' => ['sermon_binding' => ['main_sermon_id' => $survivor->id, 'absorbed_sermon_ids' => [$absorbed->id]]],
        ]);

        (new AnalyzeSegments($processingLog))->handle($this->silentAnalysis());

        $this->assertTrue($survivor->fresh()->hasNoRecording());
        $this->assertFalse($absorbed->fresh()->hasNoRecording());
        $this->assertSame($survivor->id, $processingLog->fresh()->sermon_id);
    }

    #[Test]
    public function a_silent_recording_of_an_occasion_with_two_unnamed_sermons_makes_no_record_and_says_why(): void
    {
        Storage::fake('local');
        $first = Sermon::factory()->create(['date' => '2009-06-14', 'service' => SermonService::Evening, 'content_type' => TalkType::Sermon, 'audio_file_path' => null]);
        $second = Sermon::factory()->create(['date' => '2009-06-14', 'service' => SermonService::Evening, 'content_type' => TalkType::Sermon, 'audio_file_path' => null]);
        $processingLog = MediaProcessingLog::factory()->audio()->processing()->create([
            'processing_intent' => ProcessingIntent::WholeService, 'rms_log_path' => 'temp/rms.log',
            'extracted_date' => '2009-06-14', 'extracted_service' => SermonService::Evening,
        ]);

        (new AnalyzeSegments($processingLog))->handle($this->silentAnalysis());

        $this->assertFalse($first->fresh()->hasNoRecording());
        $this->assertFalse($second->fresh()->hasNoRecording());
        $this->assertStringContainsString('name the surviving sermon', $processingLog->fresh()->processing_metadata->toArray()['no_recording_record']['skipped'] ?? '');
    }

    #[Test]
    public function a_silent_recording_with_nothing_confirming_a_sermon_makes_no_record(): void
    {
        Storage::fake('local');
        $processingLog = MediaProcessingLog::factory()->audio()->processing()->create([
            'processing_intent' => ProcessingIntent::WholeService,
            'historic_import_operation_id' => $this->createHistoricImportOperation()->id,
            'rms_log_path' => 'temp/rms.log',
            'extracted_date' => '2009-06-21',
            'extracted_service' => SermonService::Evening,
        ]);

        (new AnalyzeSegments($processingLog))->handle($this->silentAnalysis());

        $this->assertSame(0, Sermon::query()->count());
        $this->assertTrue($processingLog->fresh()->isExcludedSilentAudio());
        $this->assertSame(
            ['Processing run is excluded (source_audio_silent); it is not exported.'],
            app(HistoricProcessingResultReadinessService::class)->audit($processingLog->fresh())->reasons,
        );
    }

    private function silentAnalysis(): VideoSegmentationService
    {
        $mockService = Mockery::mock(VideoSegmentationService::class);
        $mockService->shouldReceive('analyzeSegments')->once()->andReturn([
            'segments' => [],
            'threshold_metadata' => ['method' => 'not_applicable', 'threshold' => 0.0],
            'silence_evidence' => ['frame_count' => 21012, 'rms_log_path' => 'temp/rms.log'],
        ]);

        return $mockService;
    }

    #[Test]
    public function a_non_silent_run_is_unaffected(): void
    {
        Storage::fake('local');

        $processingLog = MediaProcessingLog::factory()->livestream()->processing()->create([
            'rms_log_path' => 'temp/rms.log',
            'sermon_start_time' => null,
            'sermon_end_time' => null,
        ]);

        $mockService = Mockery::mock(VideoSegmentationService::class);
        $mockService->shouldReceive('analyzeSegments')
            ->once()
            ->andReturn([
                'segments' => [
                    new LivestreamSegment(
                        startTime: 0.0,
                        endTime: 600.0,
                        duration: 600.0,
                        classification: 'speech',
                        avgRms: -48.0,
                        peakRms: -38.0,
                        segmentOrder: 0,
                    ),
                ],
                'threshold_metadata' => ['method' => 'adaptive', 'threshold' => -45.0],
                'silence_evidence' => null,
            ]);

        (new AnalyzeSegments($processingLog))->handle($mockService);

        $processingLog->refresh();

        $this->assertFalse($processingLog->isExcludedSilentAudio());
        $this->assertNull($processingLog->silentAudioExclusionEvidence());
        $this->assertEqualsWithDelta(0.0, (float) $processingLog->sermon_start_time, 0.01);
        $this->assertEqualsWithDelta(600.0, (float) $processingLog->sermon_end_time, 0.01);
    }
}
