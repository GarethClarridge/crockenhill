<?php

declare(strict_types=1);

namespace Tests\Integration\Services\HistoricMedia;

use App\Enums\ProcessingIntent;
use App\Enums\ProcessingStatus;
use App\Enums\RecordingAvailability;
use App\Enums\SermonService;
use App\Jobs\AnalyzeSegments;
use App\Models\MediaProcessingLog;
use App\Models\Sermon;
use App\Services\HistoricMedia\HistoricProcessingResultAssetRole;
use App\Services\HistoricMedia\HistoricProcessingResultBundle;
use App\Services\HistoricMedia\HistoricProcessingResultBundleImporter;
use App\Services\HistoricMedia\HistoricProcessingResultInventory;
use App\Services\HistoricMedia\HistoricProcessingResultReadinessService;
use App\Services\Media\Video\VideoSegmentationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Storage;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\CreatesHistoricImportOperations;
use Tests\TestCase;

/**
 * Review finding 5 (R2): exact silence that keeps a confirmed sermon's record exports and
 * imports that record; the exclusion stops speech analysis, not the record.
 */
class SilentSermonExportImportTest extends TestCase
{
    use CreatesHistoricImportOperations;
    use RefreshDatabase;

    #[Test]
    public function a_confirmed_silent_sermon_passes_readiness_and_imports_without_a_recording(): void
    {
        $rmsPath = 'service-transcripts/2009-06-14/evening-silent-run.rms.json';
        Storage::fake('local');
        Storage::fake('historic_staging');
        Storage::disk('historic_staging')->put('rms.json', 'rms');
        Storage::fake('historic_quarantine');
        config([
            'media-processing.storage.historic_staging_disk' => 'historic_staging',
            'media-processing.storage.historic_quarantine_disk' => 'historic_quarantine',
        ]);
        $run = MediaProcessingLog::factory()->audio()->processing()->create([
            'processing_id' => 'silent-run',
            'processing_intent' => ProcessingIntent::WholeService,
            'rms_log_path' => 'temp/rms.log',
            'historic_import_operation_id' => $this->createHistoricImportOperation()->id,
            'extracted_date' => '2009-06-14',
            'extracted_service' => SermonService::Evening,
            'processing_metadata' => [
                'historic_import' => ['editorial_facts' => ['title' => 'Faith Under Trial']],
                'service_artifacts' => [['kind' => 'rms', 'disk' => 'local', 'path' => $rmsPath]],
            ],
        ]);
        $analysis = Mockery::mock(VideoSegmentationService::class);
        $analysis->shouldReceive('analyzeSegments')->once()->andReturn([
            'segments' => [],
            'threshold_metadata' => ['method' => 'not_applicable', 'threshold' => 0.0],
            'silence_evidence' => ['frame_count' => 21012, 'rms_log_path' => 'temp/rms.log'],
        ]);
        $this->handleJob(new AnalyzeSegments($run), $analysis);
        $run->refresh()->forceFill(['status' => ProcessingStatus::Completed])->save();

        $readiness = app(HistoricProcessingResultReadinessService::class)->audit($run->fresh());
        $this->assertTrue($readiness->ready, implode("\n", $readiness->reasons));

        $graph = app(HistoricProcessingResultInventory::class)->build($run->fresh());
        Sermon::query()->delete();
        MediaProcessingLog::query()->delete();

        $bundle = app(HistoricProcessingResultBundle::class)->make(str_repeat('a', 64), ['version' => 1], [[
            'date' => '2009-06-14', 'service' => 'evening',
            'source_manifest_hash' => str_repeat('b', 64), 'evidence_set_hash' => str_repeat('c', 64),
            'pre_review_hash' => str_repeat('d', 64), 'media_graph' => $graph,
            'livestream_source_revision' => [], 'assets' => [[
                'path' => 'rms.json', 'size' => 3, 'sha256' => hash('sha256', 'rms'), 'kind' => 'artifact',
                'roles' => [HistoricProcessingResultAssetRole::serviceArtifact(['kind' => 'rms', 'path' => $rmsPath])],
            ]],
        ]]);
        Bus::fake();
        $importer = app(HistoricProcessingResultBundleImporter::class);
        $plan = $importer->prepareService($bundle);
        $this->assertSame('create', $plan->classification, $plan->reason);
        $imported = $importer->importService($bundle, $plan->planHash)['processing_log'];

        $sermon = Sermon::query()->sole();
        $this->assertSame('Faith Under Trial', $sermon->title);
        $this->assertSame(RecordingAvailability::NoRecording, $sermon->recording_availability);
        $this->assertNull($sermon->audio_file_path);
        $this->assertSame($sermon->id, $imported->sermon_id);
        $this->assertSame('exact_silence', $sermon->recording_metadata['no_recording']['reason'] ?? null, 'The reason travels on the record; the exclusion stays local.');
    }
}
