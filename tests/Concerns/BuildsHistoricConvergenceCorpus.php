<?php

declare(strict_types=1);

namespace Tests\Concerns;

use App\Actions\IngestChurchServiceSourceRevision;
use App\Data\ChurchServiceSourceRevision;
use App\Enums\ChurchServiceEvidenceKind;
use App\Enums\ChurchServiceSource;
use App\Models\ChurchService;
use App\Models\ChurchServiceReviewSession;
use App\Models\ChurchServiceSourceRecord;
use App\Models\User;
use App\Services\ChurchService\ChurchServiceAssertionNormalizer;
use App\Services\ChurchService\ChurchServiceConvergenceBundleExporter;
use App\Services\ChurchService\ChurchServiceEvidenceSet;
use App\Services\ChurchService\ChurchServiceProjectionPersister;
use App\Services\ChurchService\ChurchServiceProjector;
use App\Services\HistoricMedia\HistoricProcessingResultBundle;
use App\Services\HistoricMedia\HistoricProcessingResultBundleImporter;
use App\Services\HistoricMedia\HistoricProcessingResultInventory;
use App\Support\CanonicalJson;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * A matched Bundle A/Bundle B pair over a production state that has not imported it yet, for tests of
 * the historic convergence operation. The including test fakes the `historic_staging` and `local` disks.
 */
trait BuildsHistoricConvergenceCorpus
{
    private const PUBLICATION_BIBLE_ID = 'de4e12af7f28f599-02';

    /**
     * Build a matched Bundle A/Bundle B pair and leave production in the state
     * it is in before the import: machine evidence only.
     *
     * @param  list<string>  $dates
     * @param  array<string, mixed>  $publicationOverrides
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}
     */
    private function corpus(
        array $dates = ['2026-08-02'],
        bool $withPublication = false,
        array $publicationOverrides = [],
    ): array {
        $batchHash = str_repeat('6', 64);
        $fingerprint = ['pipeline_version' => 1];
        $reviewer = User::factory()->create(['email' => 'reviewer@example.com']);
        $mediaServices = [];
        $serviceIds = [];

        foreach ($dates as $date) {
            [$serviceId, $mediaService] = $this->buildService(
                $date,
                $reviewer,
                count($dates) > 1,
                $batchHash,
                $fingerprint,
                $withPublication,
                $publicationOverrides,
            );
            $serviceIds[] = $serviceId;
            $mediaServices[] = $mediaService;
        }

        $mediaBundle = app(HistoricProcessingResultBundle::class)->make($batchHash, $fingerprint, $mediaServices);
        $convergenceBundle = app(ChurchServiceConvergenceBundleExporter::class)->export(
            $serviceIds,
            $batchHash,
            $mediaBundle['bundle_hash'],
            $fingerprint,
        );

        foreach ($serviceIds as $serviceId) {
            $this->rollProductionBack(ChurchService::query()->findOrFail($serviceId));
        }

        return [$mediaBundle, $convergenceBundle];
    }

    /**
     * A real Bundle A carries the inventory of a run the local machine holds,
     * not a hand-written approximation of it. Persist the seed graph on a
     * savepoint, take the inventory the exporter would have taken, then discard
     * the rows and destination copies so the corpus is still unimported.
     *
     * Only the asset paths are put back: the bundle references its staged
     * sources, and production allocates its own destinations on import. Paths
     * are excluded from both the logical hash and the audit, so restoring them
     * changes nothing either side compares.
     *
     * @param  array<string, mixed>  $seedGraph
     * @param  array<string, mixed>  $fingerprint
     * @return array<string, mixed>
     */
    private function probeGraph(
        array $seedGraph,
        string $stagedAudioPath,
        string $batchHash,
        array $fingerprint,
    ): array {
        $seed = [
            'date' => '2026-08-02',
            'service' => 'morning',
            'source_manifest_hash' => str_repeat('1', 64),
            'evidence_set_hash' => str_repeat('2', 64),
            'pre_review_hash' => str_repeat('3', 64),
            'media_graph' => $seedGraph,
            'livestream_source_revision' => [],
            'assets' => [[
                'role' => 'run_audio_file_path',
                'path' => $stagedAudioPath,
                'size' => strlen((string) Storage::disk('historic_staging')->get($stagedAudioPath)),
                'sha256' => hash('sha256', (string) Storage::disk('historic_staging')->get($stagedAudioPath)),
            ]],
        ];
        $probe = app(HistoricProcessingResultBundle::class)->make($batchHash, $fingerprint, [$seed]);
        $importer = app(HistoricProcessingResultBundleImporter::class);
        DB::beginTransaction();

        try {
            $plan = $importer->prepareService($probe);
            $result = $importer->persistPreparedService($plan, $plan->planHash);
            $graph = app(HistoricProcessingResultInventory::class)
                ->build($result['processing_log']->fresh() ?? $result['processing_log']);
        } finally {
            DB::rollBack();
            Storage::fake('local');
        }

        $graph['run']['audio_file_path'] = $stagedAudioPath;

        return $graph;
    }

    /**
     * @param  array<string, mixed>  $fingerprint
     * @param  array<string, mixed>  $publicationOverrides
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function buildService(
        string $date,
        User $reviewer,
        bool $suffixRun,
        string $batchHash,
        array $fingerprint,
        bool $withPublication = false,
        array $publicationOverrides = [],
    ): array {
        $processingId = $suffixRun ? "imported-run-{$date}" : 'imported-run';
        $assetPath = "historic/{$date}/audio.mp3";
        Storage::disk('historic_staging')->put($assetPath, "audio-{$date}");
        $mediaGraph = $this->probeGraph(
            $this->mediaGraph($processingId, "{$processingId}:section:1:seed", $date, $withPublication),
            $assetPath,
            $batchHash,
            $fingerprint,
        );

        /**
         * Applied to the probed graph rather than the seed: the probe persists
         * the seed for real to derive destination-shaped keys, so a deliberately
         * malformed publication would be refused there instead of reaching the
         * bundle under test.
         */
        if ($publicationOverrides !== [] && isset($mediaGraph['publications'][0])) {
            $mediaGraph['publications'][0] = [
                ...$mediaGraph['publications'][0],
                ...$publicationOverrides,
            ];
        }
        $sectionKey = $mediaGraph['sections'][0]['section_key'];
        $service = ChurchService::factory()->create([
            'date' => $date,
            'service' => 'morning',
            'canonical_revision' => 0,
            'canonical_hash' => null,
        ]);
        $normalizer = app(ChurchServiceAssertionNormalizer::class);
        $ingest = app(IngestChurchServiceSourceRevision::class);

        /** Machine evidence production already holds. */
        $emailAssertions = $normalizer->normalize([[
            'position' => 1,
            'type' => 'custom',
            'title' => 'Planned item',
        ]], ChurchServiceEvidenceKind::Planned);
        $ingest->execute($service, new ChurchServiceSourceRevision(
            source: ChurchServiceSource::Email,
            sourceKey: "email-{$date}",
            inputHash: CanonicalJson::hash($emailAssertions),
            assertions: $emailAssertions,
            processingFingerprint: ['version' => 1],
        ));

        /** Livestream evidence only the local machine has, as Bundle A will carry it. */
        $livestreamAssertions = array_map(
            fn (array $assertion): array => [
                ...$assertion,
                'metadata' => ['livestream_processing_id' => $processingId],
            ],
            $normalizer->normalize([[
                'position' => 1,
                'type' => 'custom',
                'title' => 'Sung item',
            ]], ChurchServiceEvidenceKind::Observed),
        );
        $livestreamContent = ['summary' => null, 'notices' => [], 'chapter_markers' => []];
        $livestream = $ingest->execute($service, new ChurchServiceSourceRevision(
            source: ChurchServiceSource::Livestream,
            sourceKey: "livestream-{$processingId}",
            inputHash: CanonicalJson::hash($livestreamAssertions),
            assertions: $livestreamAssertions,
            processingFingerprint: ['format' => 'livestream-projection', 'version' => 1],
            serviceContent: $livestreamContent,
            batchHash: str_repeat('6', 64),
            payloadComplete: true,
        ));
        $service = $service->fresh() ?? $service;
        $preReviewHash = (string) $service->canonical_hash;
        $evidenceSetHash = app(ChurchServiceEvidenceSet::class)->hash($service->sourceRecords);

        /** The human review that Bundle B carries. */
        $manualAssertions = $normalizer->normalize([[
            'position' => 1,
            'type' => 'custom',
            'title' => 'Reviewed title',
        ]], ChurchServiceEvidenceKind::Manual);
        $manual = $ingest->execute($service, new ChurchServiceSourceRevision(
            source: ChurchServiceSource::Manual,
            sourceKey: "review:portable-review-{$date}",
            inputHash: CanonicalJson::hash($manualAssertions),
            assertions: $manualAssertions,
            processingFingerprint: ['format' => 'manual-review', 'version' => 1],
            serviceContent: ['summary' => null, 'notices' => [], 'chapter_markers' => []],
            createdByUserId: $reviewer->id,
        ));
        $service = $service->fresh() ?? $service;
        $service->forceFill(['reviewed_canonical_revision' => $service->canonical_revision])->saveQuietly();
        ChurchServiceReviewSession::factory()->create([
            'church_service_id' => $service->id,
            'review_uuid' => "portable-review-{$date}",
            'base_canonical_revision' => $service->canonical_revision - 1,
            'base_canonical_hash' => $preReviewHash,
            'included_proposal_ids' => [],
            'proposal_dispositions' => [],
            'manual_source_record_id' => $manual->sourceRecord->id,
            'resulting_canonical_revision' => $service->canonical_revision,
            'resulting_canonical_hash' => $service->canonical_hash,
            'reviewed_by_user_id' => $reviewer->id,
            'completed_at' => now(),
        ]);

        return [$service->id, [
            'date' => $date,
            'service' => 'morning',
            'source_manifest_hash' => str_repeat('1', 64),
            'evidence_set_hash' => $evidenceSetHash,
            'pre_review_hash' => $preReviewHash,
            'media_graph' => $mediaGraph,
            'livestream_source_revision' => [
                'source_key' => "livestream-{$processingId}",
                'revision_hash' => $livestream->sourceRecord->revision_hash,
                'input_hash' => $livestream->sourceRecord->input_hash,
                'batch_hash' => $livestream->sourceRecord->batch_hash,
                'processing_fingerprint' => ['format' => 'livestream-projection', 'version' => 1],
                'service_content' => $livestreamContent,
                'payload_complete' => true,
                'captured_at' => $livestream->sourceRecord->captured_at?->toISOString(),
                /**
                 * Bundle A carries the portable form: no local song identity,
                 * and the section referenced by its portable key. The importer
                 * re-resolves both against the run it has just created.
                 */
                'assertions' => array_map(
                    function (array $assertion) use ($sectionKey): array {
                        unset($assertion['song_id']);

                        return [
                            ...$assertion,
                            'metadata' => ['livestream_service_section_key' => $sectionKey],
                        ];
                    },
                    $livestreamAssertions,
                ),
            ],
            'assets' => [[
                'role' => 'run_audio_file_path',
                'path' => $assetPath,
                'size' => strlen("audio-{$date}"),
                'sha256' => hash('sha256', "audio-{$date}"),
            ]],
        ]];
    }

    /** @return array<string, mixed> */
    private function mediaGraph(
        string $processingId,
        string $sectionKey,
        string $date,
        bool $withPublication = false,
    ): array {
        return [
            'processing_key' => $processingId,
            'run' => [
                'processing_id' => $processingId,
                'processing_type' => 'livestream',
                'status' => 'completed',
                'current_step' => 'completed',
                'original_filename' => "{$date}.mp4",
                'file_hash' => hash('sha256', $processingId),
                'file_size' => 5,
                'duration' => 60.0,
                'extracted_date' => $date,
                'extracted_service' => 'morning',
                'audio_file_path' => "historic/{$date}/audio.mp3",
                'video_file_path' => null,
                'transcript_file_path' => null,
                'rms_log_path' => null,
                'sermon_start_time' => 10.0,
                'sermon_end_time' => 50.0,
                'threshold_method' => 'rms',
                'adaptive_threshold' => 0.2,
                'rms_stats' => [],
                'started_at' => "{$date}T10:00:00+00:00",
                'completed_at' => "{$date}T11:00:00+00:00",
                'is_degraded_completion' => false,
            ],
            'steps' => [[
                'step' => 'transcription',
                'status' => 'completed',
                'message' => null,
                'started_at' => "{$date}T10:00:00+00:00",
                'completed_at' => "{$date}T10:30:00+00:00",
            ]],
            'segments' => [[
                'segment_key' => "{$processingId}:segment:4",
                'segment_index' => 4,
                'start_time' => 0.0,
                'end_time' => 60.0,
                'duration' => 60.0,
                'classification' => 'speech',
                'avg_rms' => 0.2,
                'peak_rms' => 0.4,
                'is_sermon_candidate' => true,
                'is_sermon_segment' => true,
                'segment_order' => 1,
                'metadata' => [],
            ]],
            'sections' => [[
                'section_key' => $sectionKey,
                'section_order' => 1,
                'section_type' => 'sermon',
                'title' => 'Sermon',
                'summary' => null,
                'start_time' => 0.0,
                'end_time' => 60.0,
                'duration' => 60.0,
                'confidence' => 0.9,
                'status' => 'identified',
                'needs_manual_review' => false,
                'source_segment_keys' => ["{$processingId}:segment:4"],
                'song_match_type' => null,
                'publication_status' => 'not_applicable',
                'extracted_video_path' => null,
                'extracted_audio_path' => null,
                'published_at' => null,
            ]],
            'publications' => $withPublication ? [[
                'section_key' => 'main',
                'title' => "Sermon for {$date}",
                'date' => $date,
                'service' => 'morning',
                'content_type' => 'sermon',
                'slug' => "sermon-{$date}",
                'filetype' => 'mp3',
                'reference' => 'John 3:16',
                'source_type' => 'livestream',
                'video_quality_status' => 'unassessed',
                'video_visibility_override' => 'default',
                'preacher' => ['name' => 'Mark Drury', 'slug' => 'mark-drury', 'aliases' => []],
                'scripture_passage' => [
                    'bible_id' => self::PUBLICATION_BIBLE_ID,
                    'normalized_reference' => 'John 3:16',
                ],
                'scripture_passage_outcome' => ['status' => 'linked'],
            ]] : [],
            'song_videos' => [],
            'metadata' => [],
            'logical_hash' => str_repeat('b', 64),
        ];
    }

    /**
     * Return the service to the shape a production database holds before the
     * import: the machine evidence it always had, no Livestream revision, no
     * review and no run.
     */
    private function rollProductionBack(ChurchService $service): void
    {
        $service->reviewSessions()->delete();

        $removable = $service->sourceRecords()
            ->whereIn('source', [ChurchServiceSource::Manual->value, ChurchServiceSource::Livestream->value])
            ->get();

        foreach ($removable as $record) {
            $record->assertions()->delete();
            $record->delete();
        }

        $service->items()->delete();
        $service->forceFill([
            'canonical_revision' => 0,
            'canonical_hash' => null,
            'reviewed_canonical_revision' => null,
            'needs_review' => false,
        ])->saveQuietly();

        $records = $service->sourceRecords()->with(['assertions', 'assertions.sourceRecord'])->get();
        app(ChurchServiceProjectionPersister::class)->apply(
            $service,
            app(ChurchServiceProjector::class)->project($records),
        );

        self::assertSame(
            0,
            ChurchServiceSourceRecord::query()
                ->where('church_service_id', $service->id)
                ->where('source', ChurchServiceSource::Livestream->value)
                ->count(),
        );
    }
}
