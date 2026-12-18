<?php

declare(strict_types=1);

namespace Tests\Integration\Services\ChurchService;

use App\Actions\IngestChurchServiceSourceRevision;
use App\Data\ChurchServiceSourceRevision;
use App\Data\PortableChurchServiceSourceRevision;
use App\Enums\ChurchServiceCanonicalFinalization;
use App\Enums\ChurchServiceEvidenceKind;
use App\Enums\ChurchServiceProposalStatus;
use App\Enums\ChurchServiceSource;
use App\Models\ChurchService;
use App\Models\ChurchServiceMergeProposal;
use App\Models\ChurchServiceSourceRecord;
use App\Models\LivestreamSegment;
use App\Models\MediaProcessingLog;
use App\Models\User;
use App\Services\ChurchService\ChurchServiceAssertionNormalizer;
use App\Services\ChurchService\ChurchServiceConvergenceAuditor;
use App\Services\ChurchService\ChurchServiceConvergenceBundle;
use App\Services\ChurchService\ChurchServiceConvergenceBundleExporter;
use App\Services\ChurchService\ChurchServiceConvergenceBundleImporter;
use App\Services\ChurchService\ChurchServiceEvidenceSet;
use App\Services\ChurchService\ChurchServiceProjector;
use App\Services\ChurchService\OwnRunStructureFinalisation;
use App\Support\CanonicalJson;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ChurchServiceConvergenceBundleExporterTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function it_exports_a_conflict_free_automatic_finalisation_without_manual_review(): void
    {
        $service = ChurchService::factory()->create([
            'date' => '2026-08-03',
            'service' => 'morning',
        ]);
        $assertions = app(ChurchServiceAssertionNormalizer::class)->normalize([[
            'position' => 1,
            'type' => 'custom',
            'title' => 'Welcome',
        ]], ChurchServiceEvidenceKind::Planned);

        app(IngestChurchServiceSourceRevision::class)->execute($service, new ChurchServiceSourceRevision(
            source: ChurchServiceSource::Email,
            sourceKey: 'email-automatic',
            inputHash: CanonicalJson::hash($assertions),
            assertions: $assertions,
            processingFingerprint: ['format' => 'test-media', 'version' => 1],
        ));

        $service = $service->fresh() ?? $service;
        $this->assertSame(ChurchServiceCanonicalFinalization::Automatic, $service->canonical_finalization);
        $this->assertNull($service->reviewed_canonical_revision);
        $this->assertSame(ChurchServiceProjector::PROJECTION_POLICY_VERSION, $service->projection_policy_version);
        $this->assertSame(0, $service->reviewSessions()->count());

        $bundle = app(ChurchServiceConvergenceBundleExporter::class)->export(
            [$service->id],
            str_repeat('1', 64),
            str_repeat('2', 64),
            ['format' => 'test-media', 'version' => 1],
        );
        $payload = $bundle['services'][0];

        $this->assertSame('automatic', $payload['finalization']);
        $this->assertSame(
            ['format' => ChurchServiceProjector::PROJECTION_POLICY_FORMAT, 'version' => ChurchServiceProjector::PROJECTION_POLICY_VERSION],
            $payload['projection_policy'],
        );
        $this->assertNull($payload['manual_revision']);
        $this->assertNull($payload['review']);
        $this->assertSame($service->canonical_hash, $payload['pre_review_hash']);
        $this->assertSame($service->canonical_hash, $payload['resulting_canonical_hash']);
        app(ChurchServiceConvergenceBundle::class)->validate($bundle);

        $audit = app(ChurchServiceConvergenceAuditor::class)->audit($bundle);

        $this->assertTrue($audit['passed']);
    }

    /**
     * Stage C part 4 (12-02): a service finalised to its run's structure (register G19) keeps the projection's
     * metadata on its manual revision, including the run's segments by local row id and the run's own id,
     * which Bundle B refused. The segments travel as the run's segment keys; the run id is left out, as
     * Bundle A leaves it out; a segment that no longer exists fails the export.
     */
    #[Test]
    public function a_finalised_services_manual_revision_carries_its_runs_segments_as_keys(): void
    {
        $operator = User::factory()->create(['is_admin' => true]);
        $service = ChurchService::factory()->create([
            'date' => '2004-09-26', 'service' => 'evening', 'needs_review' => true,
            'review_reason' => 'projection_requires_review', 'projection_policy_version' => ChurchServiceProjector::PROJECTION_POLICY_VERSION,
            'canonical_revision' => 1, 'canonical_hash' => str_repeat('c', 64),
        ]);
        $run = MediaProcessingLog::factory()->audio()->completed()->create(['processing_id' => 'g19-run', 'church_service_id' => $service->id]);
        $segment = LivestreamSegment::factory()->create(['media_processing_log_id' => $run->id, 'segment_index' => 3]);
        $record = ChurchServiceSourceRecord::factory()->create(['church_service_id' => $service->id, 'source' => ChurchServiceSource::Livestream, 'source_key' => 'g19-run|v1']);
        $sourceMetadata = [
            'livestream_processing_id' => 'g19-run',
            'livestream_projection' => ['confidence_level' => 'high', 'source_segment_ids' => [$segment->id], 'needs_manual_review' => false],
        ];
        $assertions = app(ChurchServiceAssertionNormalizer::class)->normalize([[
            'position' => 1, 'type' => 'custom', 'title' => 'Sermon', 'metadata' => $sourceMetadata,
        ]], ChurchServiceEvidenceKind::Observed);
        $record->assertions()->createMany($assertions);
        $projection = app(ChurchServiceProjector::class)->project(collect([$record->load('assertions.sourceRecord')]));
        $proposal = ChurchServiceMergeProposal::factory()->create([
            'church_service_id' => $service->id, 'trigger_source_record_id' => $record->id,
            'included_source_hashes' => [$record->revision_hash], 'proposed_hash' => $projection->hash,
            'field_decisions' => [['match_tier' => 1]],
            'conflicts' => [['kind' => 'unnormalized_legacy_items', 'canonical_identity' => 'custom:sermon']],
            'proposed_items' => [[
                'canonical_identity' => 'custom:sermon', 'position' => 1, 'type' => 'custom', 'title' => 'Sermon',
                'source' => 'livestream', 'section_type' => 'sermon', 'occurrence_state' => 'observed_only',
                'metadata' => $sourceMetadata,
            ]],
        ]);
        $finalisation = app(OwnRunStructureFinalisation::class);
        $finalisation->apply($service, $finalisation->plan($service), $operator->id);

        $bundle = app(ChurchServiceConvergenceBundleExporter::class)->export([$service->id], str_repeat('1', 64), str_repeat('2', 64), ['format' => 'test-media', 'version' => 1]);
        $metadata = $bundle['services'][0]['manual_revision']['assertions'][0]['metadata'];

        $this->assertSame(['g19-run:segment:3'], $metadata['livestream_projection']['source_segment_keys']);
        $this->assertArrayNotHasKey('source_segment_ids', $metadata['livestream_projection']);
        $this->assertArrayNotHasKey('livestream_processing_id', $metadata);

        $portableMetadata = [
            'livestream_processing_key' => 'g19-run',
            'livestream_projection' => ['confidence_level' => 'high', 'source_segment_keys' => ['g19-run:segment:3'], 'needs_manual_review' => false],
        ];
        $media = [[
            'date' => '2004-09-26', 'service' => 'evening',
            'media_graph' => ['processing_key' => 'g19-run'],
            'livestream_source_revision' => PortableChurchServiceSourceRevision::seal(ChurchServiceSource::Livestream, [
                'source_key' => $record->source_key, 'revision_hash' => $record->revision_hash,
                'assertions' => [[...$assertions[0], 'metadata' => $portableMetadata]],
            ]),
        ]];
        $portable = app(ChurchServiceConvergenceBundleExporter::class)->export([$service->id], str_repeat('1', 64), str_repeat('2', 64), ['format' => 'test-media', 'version' => 1], $media);
        $review = $portable['services'][0]['review'];
        $disposition = $review['proposal_dispositions'][0];
        $this->assertStringEndsWith($proposal->proposed_hash, $disposition['source_proposal_identity']);
        $this->assertNotSame($disposition['source_proposal_identity'], $disposition['proposal_identity']);
        $this->assertContains($disposition['proposal_identity'], $review['decision_rules'][0]['proposal_identities']);

        $segment->delete();
        $this->expectExceptionMessage('segment that no longer exists');

        app(ChurchServiceConvergenceBundleExporter::class)->export([$service->id], str_repeat('1', 64), str_repeat('2', 64), ['format' => 'test-media', 'version' => 1]);
    }

    #[Test]
    public function it_exports_a_service_whose_source_lineage_has_been_superseded(): void
    {
        $service = ChurchService::factory()->create([
            'date' => '2026-08-17',
            'service' => 'morning',
        ]);

        foreach (['Welcome', 'Welcome Everyone'] as $title) {
            $this->ingestEmail($service, $title, 'email-corrected');
        }

        $service = $service->fresh() ?? $service;
        $this->assertSame(2, $service->sourceRecords()->count());

        $bundle = app(ChurchServiceConvergenceBundleExporter::class)->export(
            [$service->id],
            str_repeat('1', 64),
            str_repeat('2', 64),
            ['format' => 'test-media', 'version' => 1],
        );

        // Only the active leaf may stand behind the exported evidence set.
        $this->assertSame(
            app(ChurchServiceEvidenceSet::class)->hash($service->sourceRecords()->get()),
            $bundle['services'][0]['evidence_set_hash'],
        );
        $this->assertTrue(app(ChurchServiceConvergenceAuditor::class)->audit($bundle)['passed']);
    }

    #[Test]
    public function an_automatic_bundle_round_trips_through_the_importer(): void
    {
        $service = ChurchService::factory()->create([
            'date' => '2026-08-24',
            'service' => 'morning',
        ]);
        $this->ingestEmail($service, 'Welcome', 'email-roundtrip');
        $service = $service->fresh() ?? $service;

        $bundle = app(ChurchServiceConvergenceBundleExporter::class)->export(
            [$service->id],
            str_repeat('1', 64),
            str_repeat('2', 64),
            ['format' => 'test-media', 'version' => 1],
        );

        $importer = app(ChurchServiceConvergenceBundleImporter::class);
        $plan = $importer->prepareService($bundle);

        $this->assertSame('already_present', $plan->classification);
        $this->assertNull($plan->reviewer);

        $imported = $importer->persistPreparedService($plan, $plan->planHash);

        $this->assertSame($service->canonical_hash, $imported->canonical_hash);
        $this->assertSame(ChurchServiceCanonicalFinalization::Automatic, $imported->canonical_finalization);
        $this->assertSame(0, $imported->reviewSessions()->count());
    }

    #[Test]
    public function an_automatic_import_is_blocked_when_production_evidence_differs(): void
    {
        $service = ChurchService::factory()->create([
            'date' => '2026-08-31',
            'service' => 'morning',
        ]);
        $this->ingestEmail($service, 'Welcome', 'email-blocked');
        $service = $service->fresh() ?? $service;

        $bundle = app(ChurchServiceConvergenceBundleExporter::class)->export(
            [$service->id],
            str_repeat('1', 64),
            str_repeat('2', 64),
            ['format' => 'test-media', 'version' => 1],
        );

        $this->ingestEmail($service, 'Welcome and notices', 'email-blocked');

        $plan = app(ChurchServiceConvergenceBundleImporter::class)->prepareService($bundle);

        $this->assertSame('blocked_difference', $plan->classification);
    }

    #[Test]
    public function a_conflicting_source_reopens_an_automatic_service_for_review(): void
    {
        $service = ChurchService::factory()->create();
        $normalizer = app(ChurchServiceAssertionNormalizer::class);
        $emailAssertions = $normalizer->normalize([
            ['position' => 1, 'type' => 'custom', 'title' => 'Prayer'],
            ['position' => 2, 'type' => 'custom', 'title' => 'Prayer'],
        ], ChurchServiceEvidenceKind::Planned);

        app(IngestChurchServiceSourceRevision::class)->execute($service, new ChurchServiceSourceRevision(
            source: ChurchServiceSource::Email,
            sourceKey: 'email-automatic',
            inputHash: CanonicalJson::hash($emailAssertions),
            assertions: $emailAssertions,
            processingFingerprint: ['format' => 'test-media', 'version' => 1],
        ));

        $openLpAssertions = $normalizer->normalize([
            ['position' => 1, 'type' => 'custom', 'title' => 'Prayer'],
        ], ChurchServiceEvidenceKind::Planned);
        app(IngestChurchServiceSourceRevision::class)->execute($service, new ChurchServiceSourceRevision(
            source: ChurchServiceSource::OpenLp,
            sourceKey: 'openlp-automatic',
            inputHash: CanonicalJson::hash($openLpAssertions),
            assertions: $openLpAssertions,
            processingFingerprint: ['format' => 'test-media', 'version' => 1],
        ));

        $service = $service->fresh() ?? $service;

        $this->assertNull($service->canonical_finalization);
        $this->assertTrue($service->needs_review);
        $this->assertSame(ChurchServiceProposalStatus::Pending, $service->mergeProposals()->sole()->status);
    }

    private function ingestEmail(ChurchService $service, string $title, string $sourceKey): void
    {
        $assertions = app(ChurchServiceAssertionNormalizer::class)->normalize([[
            'position' => 1,
            'type' => 'custom',
            'title' => $title,
        ]], ChurchServiceEvidenceKind::Planned);

        app(IngestChurchServiceSourceRevision::class)->execute($service, new ChurchServiceSourceRevision(
            source: ChurchServiceSource::Email,
            sourceKey: $sourceKey,
            inputHash: CanonicalJson::hash($assertions),
            assertions: $assertions,
            processingFingerprint: ['format' => 'test-media', 'version' => 1],
        ));
    }
}
