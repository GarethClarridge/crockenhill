<?php

declare(strict_types=1);

namespace Tests\Feature\Console;

use App\Actions\IngestChurchServiceSourceRevision;
use App\Data\ChurchServiceSourceRevision;
use App\Enums\ChurchServiceEvidenceKind;
use App\Enums\ChurchServiceItemSource;
use App\Enums\ChurchServiceProposalStatus;
use App\Enums\ChurchServiceSource;
use App\Enums\SermonService;
use App\Models\ChurchService;
use App\Models\ChurchServiceItem;
use App\Models\ChurchServiceMergeProposal;
use App\Models\ChurchServiceSourceRecord;
use App\Models\MediaProcessingLog;
use App\Models\ServiceSection;
use App\Services\ChurchService\ChurchServiceAssertionNormalizer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ReconcileSelfProjectedMergeProposalsCommandTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function it_retires_a_proposal_the_run_raised_against_its_own_items(): void
    {
        $proposal = $this->proposal(itemLinkedToRun: true);

        $this->artisan('service:reconcile-self-projected-proposals', ['--apply' => true])
            ->assertSuccessful();

        $this->assertSame(
            ChurchServiceProposalStatus::Stale,
            $proposal->refresh()->status,
        );
    }

    /**
     * The rule the pilot tripped is still doing real work: fourteen of the
     * twenty-one pending proposals stand on services that already held
     * evidence-free items before the pilot touched them.
     */
    #[Test]
    public function it_leaves_a_proposal_standing_on_a_genuine_legacy_item(): void
    {
        $proposal = $this->proposal(itemLinkedToRun: false);

        $this->artisan('service:reconcile-self-projected-proposals', ['--apply' => true])
            ->assertSuccessful();

        $this->assertSame(
            ChurchServiceProposalStatus::Pending,
            $proposal->refresh()->status,
        );
    }

    /**
     * A run's section also links to a planned OpenLP item it merged into. That item is
     * not the run's own, so the proposal protecting it stands (service 391, 2026-12-09:
     * accepting it would replace OpenLP's "1 Chronicles 17:16-27" with "David's prayer").
     */
    #[Test]
    public function it_leaves_a_proposal_standing_on_an_openlp_item_the_run_merged_into(): void
    {
        $proposal = $this->proposal(itemLinkedToRun: true, itemSource: ChurchServiceItemSource::OpenLp);

        $this->artisan('service:reconcile-self-projected-proposals', ['--apply' => true])
            ->assertSuccessful();

        $this->assertSame(
            ChurchServiceProposalStatus::Pending,
            $proposal->refresh()->status,
        );
    }

    /**
     * The same planned item once the OpenLP archive it came from is on record as evidence. An
     * OpenLP upload onto a service with a livestream records the evidence without projecting
     * (the compatibility merge), so retiring the proposal is what settles it; the next projection
     * rebuilds the row from that evidence and keeps its reference.
     */
    #[Test]
    public function it_retires_a_proposal_once_the_openlp_item_it_protects_is_evidenced_by_openlp(): void
    {
        $proposal = $this->proposal(itemLinkedToRun: true, itemSource: ChurchServiceItemSource::OpenLp);
        app(IngestChurchServiceSourceRevision::class)->execute(
            $proposal->churchService,
            new ChurchServiceSourceRevision(
                source: ChurchServiceSource::OpenLp,
                sourceKey: '22-mar-20 am.osz',
                inputHash: str_repeat('a', 64),
                assertions: app(ChurchServiceAssertionNormalizer::class)->normalize(
                    [['position' => 1, 'type' => 'custom', 'title' => 'Opening prayer', 'assertion_key' => 'opening-prayer-1']],
                    ChurchServiceEvidenceKind::Planned,
                ),
                processingFingerprint: ['format' => 'openlp-osz', 'version' => 1],
            ),
            project: false,
        );

        $this->artisan('service:reconcile-self-projected-proposals', ['--apply' => true])
            ->assertSuccessful();

        $this->assertSame(ChurchServiceProposalStatus::Stale, $proposal->refresh()->status);
    }

    #[Test]
    public function it_changes_nothing_without_apply(): void
    {
        $proposal = $this->proposal(itemLinkedToRun: true);
        $proposal->churchService->forceFill(['needs_review' => true, 'review_reason' => 'projection_requires_review'])->save();

        $this->artisan('service:reconcile-self-projected-proposals')
            ->expectsOutputToContain('1 of 1 proposals are self-inflicted, on 1 services; 1 of those services would have no other reason for review.')
            ->assertSuccessful();

        $this->assertSame(ChurchServiceProposalStatus::Pending, $proposal->refresh()->status);
        $this->assertTrue((bool) $proposal->churchService->refresh()->needs_review);
    }

    /** Retiring the only reason the service was flagged for settles the service's question too. */
    #[Test]
    public function it_clears_the_service_flag_when_the_retired_proposal_was_its_only_reason(): void
    {
        $proposal = $this->proposal(itemLinkedToRun: true);
        $proposal->churchService->forceFill(['needs_review' => true, 'review_reason' => 'projection_requires_review'])->save();

        $this->artisan('service:reconcile-self-projected-proposals', ['--apply' => true])
            ->expectsOutputToContain('Retired 1 self-inflicted proposals on 1 services; 0 services stay flagged for another reason.')
            ->assertSuccessful();

        $churchService = $proposal->churchService->refresh();
        $this->assertFalse((bool) $churchService->needs_review);
        $this->assertNull($churchService->review_reason);
    }

    /**
     * A distinct conflict survives retirement of an unrelated proposal: a flagged section, or a
     * recorded review reason such as service 391's "Incoming service data conflicted with existing items."
     */
    #[Test]
    public function it_keeps_the_service_flagged_for_an_independent_reason(): void
    {
        $flaggedSection = $this->proposal(itemLinkedToRun: true);
        $flaggedSection->churchService->forceFill(['needs_review' => true, 'review_reason' => 'projection_requires_review'])->save();
        ServiceSection::query()->where('media_processing_log_id', $flaggedSection->churchService->mediaProcessingLogs()->value('id'))
            ->update(['needs_manual_review' => true]);
        $recordedReason = $this->proposal(itemLinkedToRun: true, date: '2020-03-29', processingId: 'reconcile-run-2');
        $recordedReason->churchService->forceFill(['needs_review' => true, 'review_reason' => 'Incoming service data conflicted with existing items.'])->save();

        $this->artisan('service:reconcile-self-projected-proposals')
            ->expectsOutputToContain('stays: 1 section flagged for review')
            ->expectsOutputToContain('stays: review reason: Incoming service data conflicted with existing items.')
            ->assertSuccessful();
        $this->artisan('service:reconcile-self-projected-proposals', ['--apply' => true])
            ->expectsOutputToContain('Retired 2 self-inflicted proposals on 2 services; 2 services stay flagged for another reason.')
            ->assertSuccessful();

        $this->assertSame(ChurchServiceProposalStatus::Stale, $flaggedSection->refresh()->status);
        $this->assertTrue((bool) $flaggedSection->churchService->refresh()->needs_review);
        $this->assertTrue((bool) $recordedReason->churchService->refresh()->needs_review);
        $this->assertSame('Incoming service data conflicted with existing items.', $recordedReason->churchService->review_reason);
    }

    /** Another pending proposal on the same service is its own question: the flag stays for it. */
    #[Test]
    public function it_keeps_the_service_flagged_while_another_proposal_waits(): void
    {
        $proposal = $this->proposal(itemLinkedToRun: true);
        $proposal->churchService->forceFill(['needs_review' => true, 'review_reason' => 'projection_requires_review'])->save();
        $fieldConflict = ChurchServiceMergeProposal::factory()->create([
            'church_service_id' => $proposal->church_service_id,
            'trigger_source_record_id' => $proposal->trigger_source_record_id,
            'status' => ChurchServiceProposalStatus::Pending,
            'conflicts' => [['kind' => 'field_conflict', 'reason' => 'The sources disagree on a title.']],
        ]);

        $this->artisan('service:reconcile-self-projected-proposals', ['--apply' => true])->assertSuccessful();

        $this->assertSame(ChurchServiceProposalStatus::Stale, $proposal->refresh()->status);
        $this->assertSame(ChurchServiceProposalStatus::Pending, $fieldConflict->refresh()->status);
        $churchService = $proposal->churchService->refresh();
        $this->assertTrue((bool) $churchService->needs_review);
        $this->assertSame('projection_requires_review', $churchService->review_reason);
    }

    #[Test]
    public function it_leaves_a_proposal_carrying_another_conflict_alone(): void
    {
        $proposal = $this->proposal(itemLinkedToRun: true);
        $proposal->forceFill([
            'conflicts' => [
                ['kind' => 'unnormalized_legacy_items', 'reason' => 'Legacy items.'],
                ['kind' => 'reviewed_service', 'reason' => 'A person reviewed this service.'],
            ],
        ])->save();

        $this->artisan('service:reconcile-self-projected-proposals', ['--apply' => true])
            ->assertSuccessful();

        $this->assertSame(
            ChurchServiceProposalStatus::Pending,
            $proposal->refresh()->status,
        );
    }

    private function proposal(
        bool $itemLinkedToRun,
        ChurchServiceItemSource $itemSource = ChurchServiceItemSource::Livestream,
        string $date = '2020-03-22',
        string $processingId = 'reconcile-run',
    ): ChurchServiceMergeProposal {
        $churchService = ChurchService::factory()->create([
            'date' => $date,
            'service' => SermonService::Morning->value,
            'needs_review' => false,
            'review_reason' => null,
            'pending_structure_merge_source' => null,
            'source' => 'manual',
        ]);
        $item = ChurchServiceItem::factory()->create([
            'church_service_id' => $churchService->id,
            'title' => 'Opening prayer',
            'type' => 'custom',
            'position' => 1,
            'source' => $itemSource,
            'metadata' => [],
        ]);
        $log = MediaProcessingLog::factory()->livestream()->completed()->create([
            'processing_id' => $processingId,
            'church_service_id' => $churchService->id,
        ]);
        ServiceSection::factory()->create([
            'media_processing_log_id' => $log->id,
            'church_service_item_id' => $itemLinkedToRun ? $item->id : null,
            'section_order' => 1,
            'source_segment_ids' => [],
        ]);
        $record = ChurchServiceSourceRecord::factory()->create([
            'church_service_id' => $churchService->id,
            'source' => ChurchServiceSource::Livestream,
            'source_key' => $processingId.'|v1',
        ]);

        return ChurchServiceMergeProposal::factory()->create([
            'church_service_id' => $churchService->id,
            'trigger_source_record_id' => $record->id,
            'status' => ChurchServiceProposalStatus::Pending,
            'conflicts' => [
                ['kind' => 'unnormalized_legacy_items', 'reason' => 'Legacy items.'],
            ],
        ]);
    }
}
