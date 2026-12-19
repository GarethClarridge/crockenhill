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
use App\Models\ServiceSection;
use App\Models\Song;
use App\Services\ChurchService\ChurchServiceReconciliationDispatcher;
use App\Services\ChurchService\Structure\EnsembleReviewGate;
use App\Services\ChurchService\Structure\SilenceSnapService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Storage;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ChurchServiceReconciliationDispatcherTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function an_email_that_only_adds_what_the_recording_already_shows_needs_no_new_draws(): void
    {
        Bus::fake([ReconcileServiceSections::class]);
        config(['media-processing.storage.service_artifact_disk' => 'local']);
        Storage::fake('local');
        $service = ChurchService::factory()->create();
        $song = ChurchServiceItem::factory()->for($service)->song()->create(['song_id' => Song::factory(), 'title' => 'Grace']);
        $reading = ChurchServiceItem::factory()->for($service)->bible()->create(['title' => 'Luke 19:1-10']);
        $path = 'service-transcripts/service.json';
        Storage::disk('local')->put($path, 'original');
        $input = json_encode([
            'source' => ['church_service_id' => $service->id, 'transcript_path' => $path, 'transcript_hash' => hash('sha256', 'original')],
            'validation_context' => ['recording_omits_songs' => false],
            'oos_items' => [['id' => $song->id, 'position' => 1, 'type' => 'song', 'title' => 'Grace', 'song_id' => $song->song_id]],
        ], JSON_THROW_ON_ERROR);
        Storage::disk('local')->put('ensemble.json', $input);
        $evidence = [
            'attempt_id' => 'first', 'artifact_disk' => 'local', 'input_path' => 'ensemble.json', 'input_hash' => hash('sha256', $input),
            'composition' => ['validation_passed' => true, 'degraded' => false, 'disputes' => [], 'structure' => ['sections' => []]],
        ];
        $metadata = ['service_transcript_path' => $path, 'service_structure_ensemble' => [$evidence]];
        $gate = app(EnsembleReviewGate::class);
        $metadata['service_structure_projection'] = $gate->projectionProvenance($metadata);
        $run = MediaProcessingLog::factory()->livestream()->completed()->create([
            'church_service_id' => $service->id, 'extracted_date' => $service->date, 'extracted_service' => $service->service,
            'processing_metadata' => $metadata,
        ]);
        $common = ['media_processing_log_id' => $run->id, 'needs_manual_review' => false];
        ServiceSection::factory()->create([...$common, 'section_order' => 1, 'section_type' => 'song', 'title' => 'Grace', 'church_service_item_id' => $song->id]);
        $section = ServiceSection::factory()->create([...$common, 'section_order' => 2, 'section_type' => 'bible_reading', 'title' => $reading->title, 'church_service_item_id' => $reading->id]);

        $dispatch = fn (string $source = 'email'): int => app(ChurchServiceReconciliationDispatcher::class)
            ->dispatchForChurchService($service, ['event' => 'church_service_canonical_list_changed', 'source' => $source]);
        $this->assertSame(0, $dispatch());
        Bus::assertNotDispatched(ReconcileServiceSections::class);
        $this->assertFalse($gate->inputIsCurrent($run, $evidence));
        $this->assertSame(1, $dispatch('manual'));

        $reading->update(['title' => 'Luke 19:11-20']);
        $this->assertSame(1, $dispatch());
        $reading->update(['title' => 'Luke 19:1-10', 'position' => 3]);
        $song->update(['position' => 4]);
        $this->assertSame(1, $dispatch());
        $song->update(['position' => 1]);
        $section->update(['needs_manual_review' => true]);
        $this->assertSame(1, $dispatch());
        $section->update(['needs_manual_review' => false]);
        $this->assertSame(0, $dispatch());
        $duplicate = ServiceSection::factory()->create([...$common, 'section_order' => 3, 'section_type' => 'bible_reading', 'title' => $reading->title]);
        $this->assertSame(1, $dispatch());
        $duplicate->delete();
        $originalSong = $song->song_id;
        $song->update(['song_id' => Song::factory()->create()->id]);
        $this->assertSame(1, $dispatch());
        $song->update(['song_id' => $originalSong]);
        $this->assertSame(0, $dispatch());
        Storage::disk('local')->put($path, 'changed');
        $this->assertSame(1, $dispatch());
    }

    #[Test]
    public function only_the_exact_reading_settled_inside_the_following_sermon_can_skip_detection(): void
    {
        config(['media-processing.storage.service_artifact_disk' => 'local']);
        Storage::fake('local');
        $service = ChurchService::factory()->create();
        $song = ChurchServiceItem::factory()->for($service)->song()->create(['position' => 1, 'song_id' => Song::factory(), 'title' => 'Grace']);
        $reading = ChurchServiceItem::factory()->for($service)->bible()->create(['position' => 2, 'title' => 'Philippians 4:4-9']);
        $sermon = ChurchServiceItem::factory()->for($service)->create(['position' => 3, 'section_type' => 'sermon', 'title' => 'Peace']);
        $path = 'service-transcripts/service.json';
        Storage::disk('local')->put($path, 'original');
        $input = json_encode([
            'source' => ['church_service_id' => $service->id, 'transcript_path' => $path, 'transcript_hash' => hash('sha256', 'original')],
            'validation_context' => ['recording_omits_songs' => false],
            'oos_items' => [['id' => $song->id, 'position' => 1, 'type' => 'song', 'title' => 'Grace', 'song_id' => $song->song_id]],
        ], JSON_THROW_ON_ERROR);
        Storage::disk('local')->put('ensemble.json', $input);
        $run = MediaProcessingLog::factory()->livestream()->completed()->create(['church_service_id' => $service->id]);
        $common = ['media_processing_log_id' => $run->id, 'needs_manual_review' => false];
        ServiceSection::factory()->create([...$common, 'section_order' => 1, 'section_type' => 'song', 'church_service_item_id' => $song->id]);
        ServiceSection::factory()->create([...$common, 'section_order' => 2, 'section_type' => 'sermon', 'title' => $sermon->title, 'start_time' => 100, 'end_time' => 1800]);
        $gate = app(EnsembleReviewGate::class);
        $merged = SilenceSnapService::interruptionNote('bible_reading', 215, 280);
        $settled = SilenceSnapService::settledByEvidenceNote('bible_reading', 215, 280, 'Philippians 4:4-9 lies within the preached passage, Philippians 4:4-9');
        $check = function (array $notes) use ($gate, $run, $path, $input): bool {
            $evidence = [
                'attempt_id' => 'first', 'artifact_disk' => 'local', 'input_path' => 'ensemble.json', 'input_hash' => hash('sha256', $input),
                'composition' => ['validation_passed' => true, 'degraded' => false, 'disputes' => [], 'structure' => ['sections' => [
                    ['type' => 'sermon', 'start_time' => 100, 'end_time' => 1800, 'sermon_reference' => 'Philippians 4:4-9', 'notes' => $notes],
                ]]],
            ];
            $metadata = ['service_transcript_path' => $path, 'service_structure_ensemble' => [$evidence]];
            $metadata['service_structure_projection'] = $gate->projectionProvenance($metadata);
            $run->processing_metadata = $metadata;
            $this->assertFalse($gate->inputIsCurrent($run, $evidence));

            return $gate->emailNeedsNoNewDetection($run, $evidence);
        };

        $this->assertFalse($check([$merged]));
        $this->assertTrue($check([$merged, $settled]));
        $reading->update(['title' => 'Philippians 4:4-8']);
        $this->assertFalse($check([$merged, $settled]));
    }

    #[Test]
    public function only_a_graded_sermon_clip_can_ignore_new_speech_before_its_opening_song_anchor(): void
    {
        config(['media-processing.storage.service_artifact_disk' => 'local']);
        Storage::fake('local');
        $service = ChurchService::factory()->create();
        $talk = ChurchServiceItem::factory()->for($service)->create(['position' => 1, 'section_type' => 'short_talk', 'title' => 'Family Talk']);
        $song = ChurchServiceItem::factory()->for($service)->song()->create(['position' => 2, 'song_id' => Song::factory(), 'title' => 'Grace']);
        $sermon = ChurchServiceItem::factory()->for($service)->create(['position' => 3, 'section_type' => 'sermon', 'title' => 'Peace']);
        $path = 'service-transcripts/clip.json';
        Storage::disk('local')->put($path, 'clip');
        $input = json_encode([
            'source' => ['church_service_id' => $service->id, 'transcript_path' => $path, 'transcript_hash' => hash('sha256', 'clip')],
            'validation_context' => ['recording_omits_songs' => false],
            'oos_items' => [
                ['id' => $song->id, 'position' => 1, 'type' => 'song', 'title' => 'Grace', 'song_id' => $song->song_id],
                ['id' => $sermon->id, 'position' => 2, 'type' => 'sermon', 'title' => 'Peace', 'song_id' => null],
            ],
        ], JSON_THROW_ON_ERROR);
        Storage::disk('local')->put('ensemble.json', $input);
        $evidence = [
            'attempt_id' => 'first', 'artifact_disk' => 'local', 'input_path' => 'ensemble.json', 'input_hash' => hash('sha256', $input),
            'composition' => ['validation_passed' => true, 'degraded' => false, 'disputes' => [], 'structure' => ['sections' => [
                ['type' => 'sermon', 'oos_item_id' => $sermon->id, 'start_time' => 0, 'end_time' => 1800],
            ]]],
        ];
        $gate = app(EnsembleReviewGate::class);
        $metadata = ['service_transcript_path' => $path, 'service_structure_ensemble' => [$evidence]];
        $metadata['service_structure_projection'] = $gate->projectionProvenance($metadata);
        $run = MediaProcessingLog::factory()->livestream()->completed()->create(['church_service_id' => $service->id]);
        $section = ServiceSection::factory()->create(['media_processing_log_id' => $run->id, 'section_type' => 'sermon', 'title' => 'Peace',
            'church_service_item_id' => $sermon->id, 'start_time' => 0, 'end_time' => 1800, 'needs_manual_review' => false]);
        foreach ([null, 'full', 'unknown', 'fragmented', 'short_partial'] as $grade) {
            $run->processing_metadata = [...$metadata, 'historic_import' => ['corroboration_grade' => $grade]];
            $this->assertSame($grade === 'short_partial', $gate->emailNeedsNoNewDetection($run, $evidence));
            $this->assertFalse($gate->inputIsCurrent($run, $evidence));
        }

        $talk->update(['position' => 4]);
        $this->assertFalse($gate->emailNeedsNoNewDetection($run, $evidence));
        $talk->update(['position' => 1]);
        $section->update(['needs_manual_review' => true]);
        $this->assertFalse($gate->emailNeedsNoNewDetection($run, $evidence));
    }

    #[Test]
    public function an_email_item_joined_to_the_runs_own_recorded_part_brings_no_new_evidence(): void
    {
        config(['media-processing.storage.service_artifact_disk' => 'local']);
        Storage::fake('local');
        $service = ChurchService::factory()->create();
        $run = MediaProcessingLog::factory()->livestream()->completed()->create(['church_service_id' => $service->id]);
        $record = fn (ChurchServiceSource $source, string $key, string $revision): ChurchServiceSourceRecord => ChurchServiceSourceRecord::factory()
            ->for($service)->create(['source' => $source, 'source_key' => $key, 'revision_hash' => $revision]);
        $before = $record(ChurchServiceSource::Email, '<plan>|morning', 'email-1');
        $after = $record(ChurchServiceSource::Email, '<plan>|morning', 'email-2');
        $recording = $record(ChurchServiceSource::Livestream, $run->processing_id.'|v1', 'recording-1');
        foreach ([$before, $after] as $email) {
            $email->assertions()->create(['assertion_key' => 'sermon-line', 'source_position' => 2, 'evidence_kind' => 'planned', 'type' => 'custom', 'section_type' => 'sermon', 'title' => 'Sermon']);
        }
        $recorded = $recording->assertions()->create(['assertion_key' => '3002', 'source_position' => 2, 'evidence_kind' => 'observed', 'type' => 'custom', 'section_type' => 'sermon', 'title' => 'Freedom from sin']);

        $evidenceOf = fn (array $hashes, array $sources): array => ['source_assertion_hashes' => $hashes, 'source_assertion_sources' => $sources];
        $prayer = ChurchServiceItem::factory()->for($service)->create(['position' => 1, 'section_type' => 'prayer', 'title' => 'Opening Prayer',
            'metadata' => $evidenceOf(['email-2:prayer-line'], ['email'])]);
        $song = ChurchServiceItem::factory()->for($service)->song()->create(['position' => 2, 'song_id' => Song::factory(), 'title' => 'Grace',
            'metadata' => $evidenceOf(['email-2:song-line'], ['email'])]);
        $planned = ChurchServiceItem::factory()->for($service)->create(['position' => 3, 'section_type' => 'sermon', 'title' => 'Sermon',
            'metadata' => $evidenceOf(['email-1:sermon-line'], ['email'])]);
        $joined = ChurchServiceItem::factory()->for($service)->create(['position' => 3, 'section_type' => 'sermon', 'title' => 'Freedom from sin',
            'livestream_processing_id' => $run->processing_id,
            'metadata' => [...$evidenceOf(['email-2:sermon-line', 'recording-1:3002'], ['email', 'livestream']), 'livestream_projection' => ['needs_manual_review' => false]]]);

        $path = 'service-transcripts/service.json';
        Storage::disk('local')->put($path, 'original');
        $input = json_encode([
            'source' => ['church_service_id' => $service->id, 'transcript_path' => $path, 'transcript_hash' => hash('sha256', 'original')],
            'validation_context' => ['recording_omits_songs' => false],
            'oos_items' => [
                ['id' => $prayer->id, 'position' => 1, 'type' => 'prayer', 'title' => 'Opening prayer', 'song_id' => null],
                ['id' => $song->id, 'position' => 2, 'type' => 'song', 'title' => 'Grace', 'song_id' => $song->song_id],
                ['id' => $planned->id, 'position' => 3, 'type' => 'sermon', 'title' => 'Sermon', 'song_id' => null],
            ],
        ], JSON_THROW_ON_ERROR);
        Storage::disk('local')->put('ensemble.json', $input);
        $evidence = ['attempt_id' => 'first', 'artifact_disk' => 'local', 'input_path' => 'ensemble.json', 'input_hash' => hash('sha256', $input),
            'composition' => ['validation_passed' => true, 'degraded' => false, 'disputes' => [], 'structure' => ['sections' => []]]];
        $run->processing_metadata = ['service_transcript_path' => $path, 'service_structure_ensemble' => [$evidence]];
        $gate = app(EnsembleReviewGate::class);
        $check = function () use ($gate, $run, $evidence): bool {
            $this->assertFalse($gate->inputIsCurrent($run, $evidence));

            return $gate->emailNeedsNoNewDetection($run, $evidence);
        };

        $this->assertFalse($check(), 'The planned sermon still stands beside the recorded one.');
        $planned->delete();
        $this->assertTrue($check());

        $prayer->update(['title' => 'Prayer of confession']);
        $this->assertFalse($check(), 'A retained item may change only in letter case.');
        $prayer->update(['title' => 'Opening Prayer']);

        $recorded->update(['title' => 'Freedom from the power of sin']);
        $this->assertFalse($check(), "The joined title must be this run's own.");
        $recorded->update(['title' => 'Freedom from sin']);

        $joined->update(['metadata' => [...$joined->metadata, 'source_assertion_hashes' => ['email-2:sermon-line', 'email-2:new-line', 'recording-1:3002']]]);
        $this->assertFalse($check(), 'Evidence the bundle never read is new.');
        $joined->update(['metadata' => [...$joined->metadata, 'source_assertion_hashes' => ['email-2:sermon-line', 'recording-1:3002']]]);

        $joined->update(['livestream_processing_id' => fake()->uuid()]);
        $this->assertFalse($check(), "Another run's recorded part is new evidence.");
        $joined->update(['livestream_processing_id' => $run->processing_id]);

        $joined->update(['section_type' => 'short_talk']);
        $this->assertFalse($check(), 'A join may not change the planned type.');
        $joined->update(['section_type' => 'sermon']);
        $this->assertTrue($check());

        Storage::disk('local')->put($path, 'changed');
        $this->assertFalse($check());
    }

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
