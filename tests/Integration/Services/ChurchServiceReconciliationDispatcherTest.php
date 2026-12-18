<?php

declare(strict_types=1);

namespace Tests\Integration\Services;

use App\Enums\ChurchServiceProposalStatus;
use App\Enums\ChurchServiceSource;
use App\Enums\ProcessingIntent;
use App\Enums\ProcessingStatus;
use App\Enums\SermonService;
use App\Events\ChurchServiceCanonicalListChanged;
use App\Jobs\ReconcileServiceSections;
use App\Models\ChurchService;
use App\Models\ChurchServiceItem;
use App\Models\ChurchServiceMergeProposal;
use App\Models\ChurchServiceSourceRecord;
use App\Models\MediaProcessingLog;
use App\Services\ChurchService\ChurchServiceReconciliationDispatcher;
use App\Services\ChurchService\Structure\EnsembleReviewGate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ChurchServiceReconciliationDispatcherTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function it_appends_reconciliation_trigger_history_without_clobbering_existing_entries(): void
    {
        Bus::fake();

        $churchService = ChurchService::factory()->create([
            'date' => '2026-03-15',
            'service' => SermonService::Morning->value,
        ]);

        $processingLog = MediaProcessingLog::factory()->livestream()->completed()->create([
            'status' => ProcessingStatus::Completed,
            'extracted_date' => $churchService->date,
            'extracted_service' => $churchService->service,
            'processing_metadata' => [
                'reconciliation_triggers' => [
                    [
                        'triggered_at' => '2026-03-15T08:30:00+00:00',
                        'event' => 'existing_trigger',
                    ],
                ],
            ],
        ]);

        $count = app(ChurchServiceReconciliationDispatcher::class)->dispatchForChurchService($churchService, [
            'event' => 'church_service_canonical_list_changed',
            'source' => 'openlp',
        ]);

        $processingLog->refresh();

        $history = $processingLog->processing_metadata['reconciliation_triggers'] ?? [];

        $this->assertSame(1, $count);
        $this->assertCount(2, $history);
        $this->assertSame('existing_trigger', $history[0]['event']);
        $this->assertSame('church_service_canonical_list_changed', $history[1]['event']);
        $this->assertSame('openlp', $history[1]['source']);
        $this->assertArrayHasKey('triggered_at', $history[1]);

        Bus::assertDispatched(ReconcileServiceSections::class, 1);
    }

    /**
     * Review finding 13: runs were chosen by media type, so a corrected order of service left a
     * completed audio service's sections and song links stale. Every whole-service run is chosen;
     * a sermon uploaded on its own is still not a service.
     */
    #[Test]
    public function a_changed_service_list_reconciles_a_completed_service_recorded_as_sound(): void
    {
        Bus::fake([ReconcileServiceSections::class]);
        $churchService = ChurchService::factory()->create(['date' => '2008-05-04', 'service' => SermonService::Morning->value]);
        $identity = ['extracted_date' => $churchService->date, 'extracted_service' => $churchService->service];
        $audioService = MediaProcessingLog::factory()->audio()->completed()->create([...$identity, 'processing_intent' => ProcessingIntent::WholeService]);
        MediaProcessingLog::factory()->audio()->completed()->create([...$identity, 'processing_intent' => ProcessingIntent::Sermon]);

        event(new ChurchServiceCanonicalListChanged($churchService->id, 'openlp', [['action' => 'reordered']]));

        Bus::assertDispatched(ReconcileServiceSections::class, 1);
        Bus::assertDispatched(ReconcileServiceSections::class, fn (ReconcileServiceSections $job): bool => $job->processingLog->is($audioService));
    }

    /**
     * Stage C part 4 (12-02): accepting a run's own projection as the service's list (register G19) changed
     * the list, so every finalised service re-detected its run's structure with paid ensemble calls, which
     * can only reproduce what the list was taken from. A run whose accepted projection is exactly the
     * service's list is not reconciled; a list that differs from it still reconciles the run.
     */
    #[Test]
    public function a_run_whose_own_accepted_projection_is_the_list_is_not_reconciled(): void
    {
        Bus::fake([ReconcileServiceSections::class]);
        $service = ChurchService::factory()->create(['date' => '2005-11-20', 'service' => SermonService::Evening->value]);
        $identity = ['extracted_date' => $service->date, 'extracted_service' => $service->service, 'processing_intent' => ProcessingIntent::WholeService];
        $own = MediaProcessingLog::factory()->audio()->completed()->create([...$identity, 'processing_id' => 'own-run']);
        $other = MediaProcessingLog::factory()->audio()->completed()->create([...$identity, 'processing_id' => 'other-run']);
        $items = [['canonical_identity' => 'custom:introduction#1', 'title' => 'Introduction', 'type' => 'custom'], ['canonical_identity' => 'custom:sermon#1', 'title' => 'Sermon', 'type' => 'custom']];

        foreach ($items as $position => $item) {
            ChurchServiceItem::factory()->create(['church_service_id' => $service->id, 'position' => $position + 1, ...$item]);
        }

        foreach (['own-run' => $items, 'other-run' => [$items[1]]] as $processingId => $proposed) {
            $record = ChurchServiceSourceRecord::factory()->create(['church_service_id' => $service->id, 'source' => ChurchServiceSource::Livestream, 'source_key' => "{$processingId}|v1"]);
            ChurchServiceMergeProposal::factory()->create([
                'church_service_id' => $service->id, 'trigger_source_record_id' => $record->id,
                'status' => ChurchServiceProposalStatus::Accepted, 'proposed_items' => $proposed,
            ]);
        }

        event(new ChurchServiceCanonicalListChanged($service->id, 'manual', [['action' => 'replaced']]));

        Bus::assertDispatched(ReconcileServiceSections::class, 1);
        Bus::assertDispatched(ReconcileServiceSections::class, fn (ReconcileServiceSections $job): bool => $job->processingLog->is($other));
        Bus::assertNotDispatched(ReconcileServiceSections::class, fn (ReconcileServiceSections $job): bool => $job->processingLog->is($own));
    }

    /**
     * 2026-12-10: the OpenLP evidence apply changed 214 services' lists and parked 214 paid
     * re-detections, 152 of them on runs whose clips are already cut. Detection reads only the
     * planned items, the transcript, the timeline and the RMS log, so a run whose latest banked
     * input is still current would be paid to repeat its own draws. A run whose input the change
     * made stale, or that banked none, still reconciles.
     */
    #[Test]
    public function a_run_whose_banked_detection_input_is_still_current_is_not_reconciled(): void
    {
        Bus::fake([ReconcileServiceSections::class]);
        $service = ChurchService::factory()->create(['date' => '2024-06-02', 'service' => SermonService::Morning->value]);
        $identity = ['extracted_date' => $service->date, 'extracted_service' => $service->service, 'processing_intent' => ProcessingIntent::WholeService];
        $banked = fn (string $attempt): array => ['service_structure_ensemble' => [['attempt_id' => $attempt, 'input_path' => "ensemble/{$attempt}.json"]]];
        $current = MediaProcessingLog::factory()->livestream()->completed()->create([...$identity, 'processing_metadata' => $banked('current')]);
        $stale = MediaProcessingLog::factory()->livestream()->completed()->create([...$identity, 'processing_metadata' => $banked('stale')]);
        $unbanked = MediaProcessingLog::factory()->livestream()->completed()->create($identity);
        $this->mock(EnsembleReviewGate::class, function (MockInterface $gate): void {
            $gate->shouldReceive('inputIsCurrent')
                ->andReturnUsing(fn (MediaProcessingLog $log, array $evidence): bool => $evidence['attempt_id'] === 'current');
        });

        event(new ChurchServiceCanonicalListChanged($service->id, 'openlp', [['action' => 'updated']]));

        Bus::assertDispatched(ReconcileServiceSections::class, 2);
        Bus::assertNotDispatched(ReconcileServiceSections::class, fn (ReconcileServiceSections $job): bool => $job->processingLog->is($current));
        Bus::assertDispatched(ReconcileServiceSections::class, fn (ReconcileServiceSections $job): bool => $job->processingLog->is($stale));
        Bus::assertDispatched(ReconcileServiceSections::class, fn (ReconcileServiceSections $job): bool => $job->processingLog->is($unbanked));
    }

    #[Test]
    public function it_does_not_mutate_trigger_history_when_context_is_empty(): void
    {
        Bus::fake();

        $churchService = ChurchService::factory()->create([
            'date' => '2026-03-16',
            'service' => SermonService::Evening->value,
        ]);

        $processingLog = MediaProcessingLog::factory()->livestream()->completed()->create([
            'status' => ProcessingStatus::Completed,
            'extracted_date' => $churchService->date,
            'extracted_service' => $churchService->service,
            'processing_metadata' => [
                'existing' => 'value',
            ],
        ]);

        $count = app(ChurchServiceReconciliationDispatcher::class)->dispatchForChurchService($churchService);

        $processingLog->refresh();

        $this->assertSame(1, $count);
        $this->assertSame(['existing' => 'value'], $processingLog->processing_metadata?->toArray() ?? []);
        Bus::assertDispatched(ReconcileServiceSections::class, 1);
    }

    #[Test]
    public function it_dispatches_once_per_matching_completed_livestream_run(): void
    {
        Bus::fake();

        $churchService = ChurchService::factory()->create([
            'date' => '2026-03-17',
            'service' => SermonService::Morning->value,
        ]);

        $matchedByColumns = MediaProcessingLog::factory()->livestream()->completed()->create([
            'status' => ProcessingStatus::Completed,
            'extracted_date' => $churchService->date,
            'extracted_service' => $churchService->service,
        ]);

        $matchedSecond = MediaProcessingLog::factory()->livestream()->completed()->create([
            'status' => ProcessingStatus::Completed,
            'extracted_date' => $churchService->date,
            'extracted_service' => $churchService->service,
        ]);

        MediaProcessingLog::factory()->livestream()->pending()->create([
            'status' => ProcessingStatus::Pending,
            'extracted_date' => $churchService->date,
            'extracted_service' => $churchService->service,
        ]);

        MediaProcessingLog::factory()->audio()->completed()->create([
            'status' => ProcessingStatus::Completed,
            'extracted_date' => $churchService->date,
            'extracted_service' => $churchService->service,
        ]);

        MediaProcessingLog::factory()->livestream()->completed()->create([
            'status' => ProcessingStatus::Completed,
            'extracted_date' => '2026-03-18',
            'extracted_service' => $churchService->service,
        ]);

        $count = app(ChurchServiceReconciliationDispatcher::class)->dispatchForChurchService($churchService, [
            'event' => 'manual_test',
        ]);

        $this->assertSame(2, $count);

        Bus::assertDispatched(ReconcileServiceSections::class, function (ReconcileServiceSections $job) use ($matchedByColumns, $matchedSecond): bool {
            return $job->processingLog instanceof MediaProcessingLog
                && in_array($job->processingLog->id, [$matchedByColumns->id, $matchedSecond->id], true);
        });
        Bus::assertDispatched(ReconcileServiceSections::class, 2);
    }

    /**
     * Full pass 2026-10-11: an order-of-service answer re-detected run 943, superseded an hour
     * earlier by run 1148 for the same service, and the superseded run failed detection.
     */
    #[Test]
    public function a_superseded_run_is_not_reconciled(): void
    {
        Bus::fake();

        $churchService = ChurchService::factory()->create([
            'date' => '2026-03-19',
            'service' => SermonService::Morning->value,
        ]);

        $current = MediaProcessingLog::factory()->livestream()->completed()->create([
            'extracted_date' => $churchService->date,
            'extracted_service' => $churchService->service,
        ]);

        MediaProcessingLog::factory()->livestream()->completed()->create([
            'extracted_date' => $churchService->date,
            'extracted_service' => $churchService->service,
            'superseded_at' => now(),
            'superseded_by_processing_log_id' => $current->id,
        ]);

        $count = app(ChurchServiceReconciliationDispatcher::class)->dispatchForChurchService($churchService);

        $this->assertSame(1, $count);
        Bus::assertDispatched(ReconcileServiceSections::class, fn (ReconcileServiceSections $job): bool => $job->processingLog->is($current));
        Bus::assertDispatched(ReconcileServiceSections::class, 1);
    }
}
