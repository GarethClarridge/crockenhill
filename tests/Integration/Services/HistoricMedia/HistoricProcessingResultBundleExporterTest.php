<?php

declare(strict_types=1);

namespace Tests\Integration\Services\HistoricMedia;

use App\Data\HistoricStagingContext;
use App\Enums\ChurchServiceCanonicalFinalization;
use App\Enums\ChurchServiceSource;
use App\Enums\SermonService;
use App\Models\ChurchService;
use App\Models\ChurchServiceItemAssertion;
use App\Models\ChurchServiceReviewSession;
use App\Models\ChurchServiceSourceRecord;
use App\Models\HistoricImportOperation;
use App\Models\LivestreamSegment;
use App\Models\MediaProcessingLog;
use App\Models\Sermon;
use App\Services\ChurchService\ChurchServiceConvergenceBundleExporter;
use App\Services\ChurchService\ChurchServiceEvidenceSet;
use App\Services\ChurchService\CurrentEraChurchServiceReprojection;
use App\Services\HistoricMedia\HistoricProcessingFingerprint;
use App\Services\HistoricMedia\HistoricProcessingResultBundle;
use App\Services\HistoricMedia\HistoricProcessingResultBundleExporter;
use App\Services\HistoricMedia\HistoricProcessingThroughput;
use App\Services\HistoricMedia\HistoricStagingContextRegistry;
use App\Services\HistoricMedia\HistoricStagingGuard;
use App\Services\HistoricMedia\HistoricVideoPassPerformance;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\Concerns\CreatesHistoricImportOperations;
use Tests\TestCase;

class HistoricProcessingResultBundleExporterTest extends TestCase
{
    use CreatesHistoricImportOperations;
    use RefreshDatabase;

    #[Test]
    public function it_exports_the_same_set_to_the_same_logical_bundle(): void
    {
        $fakeRoot = Storage::fake('local')->path('');
        // Staging reopens the disk from configuration after discarding the fake adapter.
        config()->set('filesystems.disks.local.root', $fakeRoot);
        config()->set('media-processing.storage.sermon_disk', 'local');
        config()->set('media-processing.storage.historic_quarantine_disk', 'local');
        config()->set('media-processing.storage.transcript_disk', 'local');
        config()->set('media-processing.storage.temp_disk', 'local');
        config()->set('media-processing.storage.historic_staging_disk', 'local');
        config()->set('thumbnail-generation.storage.disk', 'local');
        config()->set('thumbnail-generation.processing.temp_disk', 'local');

        $stagingContext = app(HistoricStagingGuard::class)->contextForApprovedPlan(
            str_repeat('2', 64),
            str_repeat('1', 64),
        );
        $processingFingerprint = app(HistoricProcessingFingerprint::class)->forStagingContext($stagingContext);

        $service = ChurchService::factory()->create([
            'date' => '2026-08-02',
            'service' => 'morning',
            'canonical_hash' => str_repeat('9', 64),
            'canonical_revision' => 3,
            'reviewed_canonical_revision' => 3,
        ]);
        ChurchServiceReviewSession::factory()->create([
            'church_service_id' => $service->id,
            'base_canonical_hash' => str_repeat('8', 64),
            'completed_at' => now(),
        ]);
        $predecessor = ChurchServiceSourceRecord::factory()->create([
            'church_service_id' => $service->id,
            'source' => ChurchServiceSource::Livestream,
            'source_key' => 'historic-processing|v1',
            'revision_hash' => str_repeat('3', 64),
            'captured_at' => now()->subMinute(),
        ]);
        $source = ChurchServiceSourceRecord::factory()->create([
            'church_service_id' => $service->id,
            'source' => ChurchServiceSource::Livestream,
            'source_key' => 'historic-processing|v1',
            'revision_hash' => str_repeat('7', 64),
            'supersedes_id' => $predecessor->id,
            'captured_at' => now(),
            'input_hash' => str_repeat('6', 64),
            'processing_fingerprint' => ['format' => 'livestream-projection', 'version' => 1],
            'service_content' => ['summary' => 'Reviewed locally', 'notices' => [], 'chapter_markers' => []],
        ]);
        ChurchServiceItemAssertion::factory()->create([
            'source_record_id' => $source->id,
            'assertion_key' => 'historic-processing:section:1',
        ]);
        $sermon = Sermon::factory()->create([
            'audio_file_path' => 'shared/full-service.mp3',
            'video_file_path' => 'historic-staging/sermon/video.mp4',
            'transcript_file_path' => 'historic-staging/sermon/transcript.txt',
            'thumbnail_file_path' => 'historic-staging/sermon/thumbnail.webp',
        ]);
        $run = MediaProcessingLog::factory()->livestream()->completed()->create([
            'processing_id' => 'historic-processing',
            'church_service_id' => $service->id,
            'sermon_id' => $sermon->id,
            'audio_file_path' => 'shared/full-service.mp3',
            'processing_metadata' => [
                'historic_import' => [
                    'tag' => 'livestream',
                    'sources' => [['path' => '/Volumes/archive/video.mkv', 'size' => 5, 'sha256' => str_repeat('5', 64)]],
                    'staging_context' => $stagingContext->toArray(),
                ],
                'processing_fingerprint' => $processingFingerprint,
                'service_artifacts' => [
                    ['kind' => 'rms', 'path' => 'service-transcripts/historic/rms.json', 'sha256' => hash('sha256', 'rms')],
                ],
            ],
        ]);

        app(HistoricStagingContextRegistry::class)->within($stagingContext, function () use ($stagingContext, $fakeRoot, $sermon, $run): void {
            $this->assertSame($fakeRoot.$stagingContext->batchRoot.'/'.$run->audio_file_path, Storage::disk('local')->path($run->audio_file_path));
            Storage::disk('local')->put($sermon->video_file_path, 'video');
            if (is_string($sermon->audio_file_path)) {
                Storage::disk('local')->put($sermon->audio_file_path, 'audio');
            }
            Storage::disk('local')->put($sermon->transcript_file_path, 'transcript');
            Storage::disk('local')->put($sermon->thumbnail_file_path, 'thumbnail');
            Storage::disk('local')->put($run->audio_file_path, 'full service audio');
            Storage::disk('local')->put('service-transcripts/historic/rms.json', 'rms');
        });

        File::ensureDirectoryExists(storage_path('scratch'));
        $path = storage_path('scratch/historic-processing-export-test-'.bin2hex(random_bytes(8)).'.json');
        $exporter = app(HistoricProcessingResultBundleExporter::class);

        try {
            $first = $exporter->export(
                [$run->processing_id],
                $stagingContext->manifestHash,
                $path,
            );
            $second = $exporter->export(
                [$run->processing_id],
                $stagingContext->manifestHash,
                $path,
            );

            $this->assertSame($first['bundle_hash'], $second['bundle_hash']);
            $this->assertSame(1, $first['service_count']);
            $this->assertFileExists($path);
            $this->assertSame(0600, fileperms($path) & 0777);

            $json = File::get($path);
            $bundle = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
            app(HistoricProcessingResultBundle::class)->decode($json);
            $this->assertSame(
                app(ChurchServiceEvidenceSet::class)->hash($service->sourceRecords()->get()),
                $bundle['services'][0]['evidence_set_hash'],
            );
            $this->assertSame($processingFingerprint['source_manifest_hash'], $bundle['processing_fingerprint']['source_manifest_hash']);
            $this->assertArrayNotHasKey('throughput', $bundle['processing_fingerprint']);
            $sharedAsset = collect($bundle['services'][0]['assets'])
                ->sole(fn (array $asset): bool => $asset['path'] === 'shared/full-service.mp3');

            $this->assertSame([
                'publication:historic-processing:main:sermon:audio_file_path',
                'run_audio_file_path',
            ], $sharedAsset['roles']);
            $this->assertStringNotContainsString('/Volumes/', $json);
            $this->assertStringNotContainsString('owner_user_id', $json);
        } finally {
            File::delete($path);
        }
    }

    /**
     * The manifest is immutable for the life of a batch. Amending it mid-pass
     * re-hashes the plan and moves the batch root, so the runs from before and
     * after the amendment are two approved batches and export as two bundles.
     * The refusal has to name which runs belong to which, or the operator has no
     * way to act on it.
     */
    #[Test]
    public function it_names_the_plan_hashes_when_an_amended_manifest_splits_a_batch(): void
    {
        config()->set('media-processing.storage.historic_staging_disk', 'local');

        $original = $this->stagingContextForPlan(str_repeat('1', 64));
        $amended = $this->stagingContextForPlan(str_repeat('7', 64));

        $before = MediaProcessingLog::factory()->livestream()->completed()->create([
            'processing_id' => 'run-before-amendment',
            'processing_metadata' => [
                'historic_import' => ['staging_context' => $original],
                'processing_fingerprint' => ['format' => 'test'],
            ],
        ]);
        $after = MediaProcessingLog::factory()->livestream()->completed()->create([
            'processing_id' => 'run-after-amendment',
            'processing_metadata' => [
                'historic_import' => ['staging_context' => $amended],
                'processing_fingerprint' => ['format' => 'test'],
            ],
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('span 2 of them');

        try {
            app(HistoricProcessingResultBundleExporter::class)->export(
                [$before->processing_id, $after->processing_id],
                str_repeat('2', 64),
                storage_path('scratch/split-batch.json'),
            );
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('run-before-amendment', $exception->getMessage());
            $this->assertStringContainsString('run-after-amendment', $exception->getMessage());
            $this->assertStringContainsString('export each plan hash as its own Bundle A', $exception->getMessage());

            throw $exception;
        }
    }

    #[Test]
    public function it_exports_mixed_legacy_and_new_width_profiles_with_one_fingerprint(): void
    {
        config()->set('filesystems.disks.local.root', Storage::fake('local')->path(''));
        config()->set('media-processing.storage.sermon_disk', 'local');
        config()->set('media-processing.storage.historic_quarantine_disk', 'local');
        config()->set('media-processing.storage.transcript_disk', 'local');
        config()->set('media-processing.storage.temp_disk', 'local');
        config()->set('media-processing.storage.historic_staging_disk', 'local');
        config()->set('thumbnail-generation.storage.disk', 'local');
        config()->set('thumbnail-generation.processing.temp_disk', 'local');

        $operation = $this->createHistoricImportOperation();
        $stagingContext = app(HistoricStagingGuard::class)->contextForApprovedPlan(
            str_repeat('2', 64),
            str_repeat('1', 64),
        );
        $fingerprint = app(HistoricProcessingFingerprint::class)->forStagingContext($stagingContext);
        $profile = app(HistoricProcessingThroughput::class)->executionProfile();
        $legacyProfile = $profile;
        $legacyProfile['ffmpeg']['worker_width'] = 1;
        $newProfile = $profile;
        $newProfile['ffmpeg']['worker_width'] = 2;

        $legacy = $this->createMinimalExportableRun(
            $operation,
            $stagingContext,
            'legacy-width-one',
            '2026-08-03',
            $fingerprint + ['throughput' => $legacyProfile],
            $legacyProfile,
        );
        $new = $this->createMinimalExportableRun(
            $operation,
            $stagingContext,
            'new-width-two',
            '2026-08-04',
            $fingerprint,
            $newProfile,
        );

        File::ensureDirectoryExists(storage_path('scratch'));
        $path = storage_path('scratch/m12-mixed-width-export-'.uniqid().'.json');

        try {
            $bundle = app(HistoricProcessingResultBundleExporter::class)->export(
                [$legacy->processing_id, $new->processing_id],
                $stagingContext->manifestHash,
                $path,
            );

            $payload = json_decode(File::get($path), true, flags: JSON_THROW_ON_ERROR);
            $this->assertEquals($fingerprint, $payload['processing_fingerprint']);
            $this->assertArrayNotHasKey('throughput', $payload['processing_fingerprint']);

            $performance = app(HistoricVideoPassPerformance::class)->report(
                $operation,
                ['legacy-width-one', 'new-width-two'],
            );
            $profiles = array_column($performance['runs'], 'execution_profile', 'item_key');

            $this->assertSame(1, $profiles['legacy-width-one']['ffmpeg']['worker_width']);
            $this->assertSame(2, $profiles['new-width-two']['ffmpeg']['worker_width']);
            $this->assertSame(2, $bundle['service_count']);
        } finally {
            File::delete($path);
        }
    }

    /**
     * Stage C part 4 (12-02): the export sorted whole run rows by id after a `processing_id` lookup, and
     * runs carry 100–425 KB of metadata, so MySQL's default 256 KB sort buffer ran out on 20 canary runs
     * ("Out of sort memory", 1038). Production has the same default. The rows are walked in key order.
     */
    #[Test]
    public function it_exports_runs_whose_metadata_outgrows_the_sort_buffer(): void
    {
        config()->set('filesystems.disks.local.root', Storage::fake('local')->path(''));
        foreach (['media-processing.storage.sermon_disk', 'media-processing.storage.historic_quarantine_disk', 'media-processing.storage.transcript_disk', 'media-processing.storage.temp_disk', 'media-processing.storage.historic_staging_disk', 'thumbnail-generation.storage.disk', 'thumbnail-generation.processing.temp_disk'] as $key) {
            config()->set($key, 'local');
        }

        $operation = $this->createHistoricImportOperation();
        $stagingContext = app(HistoricStagingGuard::class)->contextForApprovedPlan(str_repeat('2', 64), str_repeat('1', 64));
        $fingerprint = app(HistoricProcessingFingerprint::class)->forStagingContext($stagingContext);
        $profile = app(HistoricProcessingThroughput::class)->executionProfile();
        $runs = [];

        foreach (['a1-bulky' => '2026-08-03', 'b2-bulky' => '2026-08-04', 'c3-bulky' => '2026-08-05'] as $itemKey => $date) {
            $run = $this->createMinimalExportableRun($operation, $stagingContext, $itemKey, $date, $fingerprint, $profile);
            // The structure draws are local review state the export drops; here they only make the row large.
            $run->forceFill(['processing_metadata' => [...$run->processing_metadata->toArray(), 'service_structure_ensemble' => ['draws' => str_repeat('x', 200_000)]]])->saveQuietly();
            $runs[] = $run->processing_id;
        }

        // Enough other runs that MySQL looks the three up by `processing_id`, as on the canary's 21,000.
        foreach (array_chunk(range(1, 2000), 500) as $chunk) {
            DB::table('media_processing_logs')->insert(array_map(static fn (int $n): array => [
                'processing_id' => "filler-{$n}", 'original_filename' => "filler-{$n}.mp4", 'processing_type' => 'livestream',
            ], $chunk));
        }
        DB::statement('ANALYZE TABLE media_processing_logs');
        $plan = DB::selectOne("EXPLAIN FORMAT=TRADITIONAL SELECT * FROM media_processing_logs WHERE processing_id IN ('a1-bulky', 'b2-bulky') ORDER BY id");
        $this->assertSame('media_processing_logs_processing_id_unique', $plan->key, 'the lookup this test needs the optimizer to choose');

        DB::statement('SET SESSION sort_buffer_size = 32768');
        File::ensureDirectoryExists(storage_path('scratch'));
        $path = storage_path('scratch/bulky-export-'.uniqid().'.json');

        try {
            $bundle = app(HistoricProcessingResultBundleExporter::class)->export($runs, $stagingContext->manifestHash, $path);

            $this->assertSame(3, $bundle['service_count']);
        } finally {
            DB::statement('SET SESSION sort_buffer_size = DEFAULT');
            File::delete($path);
        }
    }

    /**
     * Stage C part 4 (12-02): promotion moves a run's sermon files into private quarantine and the row
     * records it (`asset_disk`), but the export read every asset from staging, so no promoted run (451
     * video sermons, the canary's 17) could be exported. An asset is read from quarantine exactly when
     * one of the run's own rows records that path there.
     */
    #[Test]
    public function it_reads_a_promoted_sermons_files_from_the_quarantine_its_row_records(): void
    {
        config()->set('filesystems.disks.local.root', Storage::fake('local')->path(''));
        Storage::fake('quarantine_private');
        config()->set('filesystems.disks.quarantine_private.visibility', 'private');
        foreach (['media-processing.storage.sermon_disk', 'media-processing.storage.transcript_disk', 'media-processing.storage.temp_disk', 'media-processing.storage.historic_staging_disk', 'thumbnail-generation.storage.disk', 'thumbnail-generation.processing.temp_disk'] as $key) {
            config()->set($key, 'local');
        }
        config()->set('media-processing.storage.historic_quarantine_disk', 'quarantine_private');

        $operation = $this->createHistoricImportOperation();
        $stagingContext = app(HistoricStagingGuard::class)->contextForApprovedPlan(str_repeat('2', 64), str_repeat('1', 64));
        $run = $this->createMinimalExportableRun(
            $operation, $stagingContext, 'd4-promoted', '2026-08-06',
            app(HistoricProcessingFingerprint::class)->forStagingContext($stagingContext),
            app(HistoricProcessingThroughput::class)->executionProfile(),
        );
        $sermon = Sermon::query()->where('slug', 'd4-promoted')->firstOrFail();
        $sermon->forceFill(['asset_disk' => 'quarantine_private'])->saveQuietly();
        // As on the canary, the run row names the same delivered audio as its sermon.
        $run->forceFill(['audio_file_path' => $sermon->audio_file_path])->saveQuietly();

        app(HistoricStagingContextRegistry::class)->within($stagingContext, function () use ($sermon): void {
            foreach (['video_file_path', 'audio_file_path', 'transcript_file_path', 'thumbnail_file_path'] as $field) {
                Storage::disk('quarantine_private')->put((string) $sermon->{$field}, Storage::disk('local')->get((string) $sermon->{$field}));
                Storage::disk('local')->delete((string) $sermon->{$field});
            }
        });

        File::ensureDirectoryExists(storage_path('scratch'));
        $path = storage_path('scratch/promoted-export-'.uniqid().'.json');

        try {
            app(HistoricProcessingResultBundleExporter::class)->export([$run->processing_id], $stagingContext->manifestHash, $path);
            $payload = json_decode(File::get($path), true, flags: JSON_THROW_ON_ERROR);
            $assets = collect($payload['services'][0]['assets'])->keyBy('path');

            $this->assertSame(hash('sha256', 'd4-promoted audio'), $assets[(string) $sermon->audio_file_path]['sha256']);
        } finally {
            File::delete($path);
        }
    }

    /**
     * Stage C part 4 (12-02): a projection's assertions record the run's segments they came from by local
     * row id (`livestream_projection.source_segment_ids`), which the bundle refused. They travel as the
     * graph's segment keys; a segment outside the run fails the export.
     */
    #[Test]
    public function an_assertions_source_segments_travel_as_the_runs_segment_keys(): void
    {
        config()->set('filesystems.disks.local.root', Storage::fake('local')->path(''));
        foreach (['media-processing.storage.sermon_disk', 'media-processing.storage.historic_quarantine_disk', 'media-processing.storage.transcript_disk', 'media-processing.storage.temp_disk', 'media-processing.storage.historic_staging_disk', 'thumbnail-generation.storage.disk', 'thumbnail-generation.processing.temp_disk'] as $key) {
            config()->set($key, 'local');
        }

        $operation = $this->createHistoricImportOperation();
        $stagingContext = app(HistoricStagingGuard::class)->contextForApprovedPlan(str_repeat('2', 64), str_repeat('1', 64));
        $run = $this->createMinimalExportableRun(
            $operation, $stagingContext, 'f6-segments', '2026-08-08',
            app(HistoricProcessingFingerprint::class)->forStagingContext($stagingContext),
            app(HistoricProcessingThroughput::class)->executionProfile(),
        );
        $segment = LivestreamSegment::factory()->create(['media_processing_log_id' => $run->id, 'segment_index' => 4]);
        $record = ChurchServiceSourceRecord::query()->where('source_key', 'f6-segments|v1')->firstOrFail();
        $assertion = ChurchServiceItemAssertion::factory()->create([
            'source_record_id' => $record->id,
            // The run's own id; convergence at the destination writes it again from the imported run.
            'metadata' => ['livestream_processing_id' => 'f6-segments', 'livestream_projection' => ['confidence_level' => 'high', 'source_segment_ids' => [$segment->id], 'needs_manual_review' => false]],
        ]);

        File::ensureDirectoryExists(storage_path('scratch'));
        $path = storage_path('scratch/segments-export-'.uniqid().'.json');

        try {
            app(HistoricProcessingResultBundleExporter::class)->export([$run->processing_id], $stagingContext->manifestHash, $path);
            $payload = json_decode(File::get($path), true, flags: JSON_THROW_ON_ERROR);
            $projection = $payload['services'][0]['livestream_source_revision']['assertions'][0]['metadata']['livestream_projection'];

            $this->assertSame(['f6-segments:segment:4'], $projection['source_segment_keys']);
            $this->assertArrayNotHasKey('livestream_processing_id', $payload['services'][0]['livestream_source_revision']['assertions'][0]['metadata']);
            $this->assertArrayNotHasKey('source_segment_ids', $projection);
        } finally {
            File::delete($path);
        }

        $assertion->forceFill(['metadata' => ['livestream_projection' => ['source_segment_ids' => [$segment->id + 1000]]]])->saveQuietly();
        $this->expectExceptionMessage('outside its run');

        app(HistoricProcessingResultBundleExporter::class)->export([$run->processing_id], $stagingContext->manifestHash, storage_path('scratch/segments-export-'.uniqid().'.json'));
    }

    #[Test]
    public function an_automatically_finalised_service_exports_the_same_base_in_both_bundles(): void
    {
        config()->set('filesystems.disks.local.root', Storage::fake('local')->path(''));
        foreach (['media-processing.storage.sermon_disk', 'media-processing.storage.historic_quarantine_disk', 'media-processing.storage.transcript_disk', 'media-processing.storage.temp_disk', 'media-processing.storage.historic_staging_disk', 'thumbnail-generation.storage.disk', 'thumbnail-generation.processing.temp_disk'] as $key) {
            config()->set($key, 'local');
        }

        $stagingContext = app(HistoricStagingGuard::class)->contextForApprovedPlan(str_repeat('2', 64), str_repeat('1', 64));
        $run = $this->createMinimalExportableRun(
            $this->createHistoricImportOperation(), $stagingContext, 'a1-automatic', '2026-08-09',
            app(HistoricProcessingFingerprint::class)->forStagingContext($stagingContext),
            app(HistoricProcessingThroughput::class)->executionProfile(),
        );
        $service = $run->churchService()->firstOrFail();
        $service->update(['reviewed_canonical_revision' => null]);
        app(CurrentEraChurchServiceReprojection::class)->reproject($service, true);
        $service->refresh();
        $this->assertSame(ChurchServiceCanonicalFinalization::Automatic, $service->canonical_finalization);

        $path = storage_path('scratch/automatic-export-'.uniqid().'.json');
        File::ensureDirectoryExists(dirname($path));

        try {
            app(HistoricProcessingResultBundleExporter::class)->export([$run->processing_id], $stagingContext->manifestHash, $path);
            $media = app(HistoricProcessingResultBundle::class)->decode(File::get($path));
            $convergence = app(ChurchServiceConvergenceBundleExporter::class)->export(
                [$service->id], $media['batch_hash'], $media['bundle_hash'], $media['processing_fingerprint'], $media['services'],
            );

            $this->assertSame($service->canonical_hash, $media['services'][0]['pre_review_hash']);
            $this->assertSame($media['services'][0]['pre_review_hash'], $convergence['services'][0]['pre_review_hash']);
            $this->assertSame($media['services'][0]['evidence_set_hash'], $convergence['services'][0]['evidence_set_hash']);
            $this->assertSame('automatic', $convergence['services'][0]['finalization']);
        } finally {
            File::delete($path);
        }
    }

    /**
     * A path no row of the run records in quarantine is still read from staging only: quarantine is not
     * a second place to look for anything.
     */
    #[Test]
    public function a_file_only_in_quarantine_that_no_row_records_there_is_still_missing(): void
    {
        config()->set('filesystems.disks.local.root', Storage::fake('local')->path(''));
        Storage::fake('quarantine_private');
        config()->set('filesystems.disks.quarantine_private.visibility', 'private');
        foreach (['media-processing.storage.sermon_disk', 'media-processing.storage.transcript_disk', 'media-processing.storage.temp_disk', 'media-processing.storage.historic_staging_disk', 'thumbnail-generation.storage.disk', 'thumbnail-generation.processing.temp_disk'] as $key) {
            config()->set($key, 'local');
        }
        config()->set('media-processing.storage.historic_quarantine_disk', 'quarantine_private');

        $operation = $this->createHistoricImportOperation();
        $stagingContext = app(HistoricStagingGuard::class)->contextForApprovedPlan(str_repeat('2', 64), str_repeat('1', 64));
        $run = $this->createMinimalExportableRun(
            $operation, $stagingContext, 'e5-unrecorded', '2026-08-07',
            app(HistoricProcessingFingerprint::class)->forStagingContext($stagingContext),
            app(HistoricProcessingThroughput::class)->executionProfile(),
        );
        $sermon = Sermon::query()->where('slug', 'e5-unrecorded')->firstOrFail();

        app(HistoricStagingContextRegistry::class)->within($stagingContext, function () use ($sermon): void {
            Storage::disk('quarantine_private')->put((string) $sermon->audio_file_path, 'e5-unrecorded audio');
            Storage::disk('local')->delete((string) $sermon->audio_file_path);
        });

        $this->expectExceptionMessage('Staged asset is missing');

        app(HistoricProcessingResultBundleExporter::class)->export([$run->processing_id], $stagingContext->manifestHash, storage_path('scratch/unrecorded-export-'.uniqid().'.json'));
    }

    /** @return array<string, mixed> */
    private function stagingContextForPlan(string $planHash): array
    {
        return [
            'manifest_hash' => str_repeat('2', 64),
            'plan_hash' => $planHash,
            'staging_disk' => 'local',
            'batch_root' => "historic-batches/{$planHash}",
            'storage_identity' => [
                'driver' => 'local',
                'bucket' => null,
                'root_fingerprint' => hash('sha256', '/private/historic'),
                'prefix_fingerprint' => hash('sha256', ''),
            ],
        ];
    }

    /**
     * Build the smallest graph that the exporter is allowed to carry. The
     * two runs differ only in their execution profile/fingerprint schema; the
     * media graph remains exportable so this exercises the real Bundle A path.
     *
     * @param  array<string, mixed>  $processingFingerprint
     * @param  array<string, array{routing_fingerprint:string,worker_width:int}>  $executionProfile
     */
    private function createMinimalExportableRun(
        HistoricImportOperation $operation,
        HistoricStagingContext $stagingContext,
        string $itemKey,
        string $date,
        array $processingFingerprint,
        array $executionProfile,
    ): MediaProcessingLog {
        $service = ChurchService::factory()->create([
            'date' => $date,
            'service' => SermonService::Morning,
            'source' => 'livestream',
            'canonical_hash' => str_repeat($itemKey[0], 64),
            'canonical_revision' => 3,
            'reviewed_canonical_revision' => 3,
        ]);
        ChurchServiceReviewSession::factory()->create([
            'church_service_id' => $service->id,
            'base_canonical_hash' => str_repeat($itemKey[1], 64),
            'completed_at' => now(),
        ]);
        ChurchServiceSourceRecord::factory()->create([
            'church_service_id' => $service->id,
            'source' => ChurchServiceSource::Livestream,
            'source_key' => $itemKey.'|v1',
            'revision_hash' => hash('sha256', $itemKey.'|revision'),
            'input_hash' => hash('sha256', $itemKey.'|input'),
            'payload_complete' => true,
            'processing_fingerprint' => ['format' => 'livestream-projection', 'version' => 1],
            'service_content' => ['summary' => $itemKey, 'notices' => [], 'chapter_markers' => []],
        ]);

        $videoPath = "historic-staging/{$itemKey}.mp4";
        $audioPath = "historic-staging/{$itemKey}.mp3";
        $transcriptPath = "historic-staging/{$itemKey}.txt";
        $thumbnailPath = "historic-staging/{$itemKey}.webp";
        $artifactPath = "service-transcripts/{$date}/{$itemKey}.json";
        Sermon::factory()->create([
            'date' => $date,
            'service' => SermonService::Morning,
            'title' => $itemKey,
            'slug' => $itemKey,
            'video_file_path' => $videoPath,
            'audio_file_path' => $audioPath,
            'transcript_file_path' => $transcriptPath,
            'thumbnail_file_path' => $thumbnailPath,
        ]);
        $sermon = Sermon::query()->where('slug', $itemKey)->firstOrFail();
        $run = MediaProcessingLog::factory()->livestream()->completed()->create([
            'processing_id' => $itemKey,
            'historic_import_operation_id' => $operation->id,
            'church_service_id' => $service->id,
            'sermon_id' => $sermon->id,
            'audio_file_path' => null,
            'video_file_path' => null,
            'transcript_file_path' => null,
            'rms_log_path' => null,
            'started_at' => "{$date} 10:00:00",
            'completed_at' => "{$date} 10:01:00",
            'processing_metadata' => [
                'historic_import' => [
                    'manifest_item_key' => $itemKey,
                    'operation_id' => $operation->operation_id,
                    'staging_context' => $stagingContext->toArray(),
                    'tag' => 'livestream',
                    'sources' => [[
                        'path' => $itemKey.'.mp4',
                        'size' => 12,
                        'sha256' => hash('sha256', $itemKey.'|source'),
                    ]],
                    'execution_profile' => $executionProfile,
                ],
                'processing_fingerprint' => $processingFingerprint,
                'service_artifacts' => [[
                    'kind' => 'rms',
                    'path' => $artifactPath,
                    'sha256' => hash('sha256', $itemKey.'|artifact'),
                ]],
            ],
        ]);

        app(HistoricStagingContextRegistry::class)->within($stagingContext, function () use ($videoPath, $audioPath, $transcriptPath, $thumbnailPath, $artifactPath, $itemKey): void {
            Storage::disk('local')->put($videoPath, $itemKey.' video');
            Storage::disk('local')->put($audioPath, $itemKey.' audio');
            Storage::disk('local')->put($transcriptPath, $itemKey.' transcript');
            Storage::disk('local')->put($thumbnailPath, $itemKey.' thumbnail');
            Storage::disk('local')->put($artifactPath, $itemKey.' artifact');
        });

        return $run;
    }

    #[Test]
    public function it_refuses_public_or_unreviewed_exports(): void
    {
        File::ensureDirectoryExists(storage_path('scratch'));

        $this->expectException(RuntimeException::class);

        app(HistoricProcessingResultBundleExporter::class)->export(
            ['missing-run'],
            str_repeat('4', 64),
            storage_path('app/public/bundle.json'),
        );
    }
}
