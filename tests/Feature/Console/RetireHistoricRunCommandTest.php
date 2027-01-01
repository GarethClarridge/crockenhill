<?php

declare(strict_types=1);

namespace Tests\Feature\Console;

use App\Actions\HoldSermonsSharingAudio;
use App\Data\SermonCreationOptions;
use App\Enums\ChurchServiceSource;
use App\Enums\MediaType;
use App\Enums\PreacherSource;
use App\Enums\ProcessingStatus;
use App\Enums\SermonPublicationState;
use App\Enums\SermonService;
use App\Enums\SermonSourceType;
use App\Enums\ServiceSectionPublicationStatus;
use App\Models\ChurchService;
use App\Models\ChurchServiceItemAssertion;
use App\Models\ChurchServiceSourceRecord;
use App\Models\HistoricImportAlert;
use App\Models\HistoricImportOperation;
use App\Models\MediaProcessingLog;
use App\Models\Sermon;
use App\Models\SermonAudioFingerprint;
use App\Models\SermonProcessingStep;
use App\Models\ServiceSection;
use App\Services\ChurchService\ChurchServiceProjector;
use App\Services\HistoricMedia\HistoricVideoPassStatus;
use App\Services\Sermon\SermonCreationService;
use App\Services\Sermon\SuspectRecordingHold;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\CreatesHistoricImportOperations;
use Tests\TestCase;

class RetireHistoricRunCommandTest extends TestCase
{
    use CreatesHistoricImportOperations;
    use RefreshDatabase;

    private HistoricImportOperation $operation;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('historic_quarantine');

        $this->operation = $this->createHistoricImportOperation();
    }

    /**
     * A completed historic run holding a quarantined sermon with its assets on
     * disk — the shape `2024-07-28-morning` actually has.
     *
     * @return array{0: MediaProcessingLog, 1: Sermon}
     */
    private function completedRunWithSermon(string $itemKey = '2024-07-28-morning'): array
    {
        $sermon = Sermon::factory()->create([
            'publication_state' => SermonPublicationState::Quarantined,
            'asset_disk' => 'historic_quarantine',
            'video_file_path' => 'sermons/890/video.mp4',
            'audio_file_path' => 'sermons/audio/run_sermon.mp3',
            'transcript_file_path' => 'transcripts/sermon_890.md',
            'thumbnail_file_path' => null,
        ]);

        Storage::disk('historic_quarantine')->put('sermons/890/video.mp4', 'video-bytes');
        Storage::disk('historic_quarantine')->put('sermons/audio/run_sermon.mp3', 'audio-bytes');
        Storage::disk('historic_quarantine')->put('transcripts/sermon_890.md', 'transcript-bytes');

        $run = MediaProcessingLog::factory()->create([
            'historic_import_operation_id' => $this->operation->id,
            'status' => ProcessingStatus::Completed,
            'current_step' => 'completed',
            'sermon_id' => $sermon->id,
            'extracted_date' => '2024-07-28',
            'extracted_service' => 'morning',
            'processing_metadata' => [
                'created_sermon_ids' => [$sermon->id],
                'historic_import' => [
                    'operation_id' => $this->operation->operation_id,
                    'manifest_item_key' => $itemKey,
                ],
            ],
        ]);

        return [$run, $sermon];
    }

    /** A run held at manual review with no sermon — the shape `2023-07-16-morning` has. */
    private function heldRunWithoutSermon(string $itemKey = '2023-07-16-morning'): MediaProcessingLog
    {
        return MediaProcessingLog::factory()->create([
            'historic_import_operation_id' => $this->operation->id,
            'status' => ProcessingStatus::Failed,
            'current_step' => 'manual_review_required',
            'sermon_id' => null,
            'processing_metadata' => [
                'historic_import' => [
                    'operation_id' => $this->operation->operation_id,
                    'manifest_item_key' => $itemKey,
                ],
            ],
        ]);
    }

    /**
     * A completed weekly livestream run with no operation, holding a published sermon on
     * the public disk — the shape 910 (1 March 2026, sermon 858) has.
     *
     * @return array{0: MediaProcessingLog, 1: Sermon}
     */
    private function weeklyRunWithSermon(SermonPublicationState $state = SermonPublicationState::Published): array
    {
        Storage::fake('public');

        $sermon = Sermon::factory()->create([
            'publication_state' => $state,
            'asset_disk' => 'public',
            'video_file_path' => 'sermons/858/video.mp4',
            'audio_file_path' => null,
            'transcript_file_path' => null,
            'thumbnail_file_path' => null,
        ]);

        Storage::disk('public')->put('sermons/858/video.mp4', 'video-bytes');

        $run = MediaProcessingLog::factory()->livestream()->create([
            'historic_import_operation_id' => null,
            'status' => ProcessingStatus::Completed,
            'current_step' => 'completed',
            'sermon_id' => $sermon->id,
            'extracted_date' => '2026-03-01',
            'extracted_service' => 'morning',
            'processing_metadata' => [],
        ]);

        $sermon->update(['recording_metadata' => ['publication_gate' => ['processing_id' => $run->processing_id]]]);

        return [$run, $sermon];
    }

    /** @return array<string, mixed> */
    private function applyArgs(MediaProcessingLog $run, string $note = 'Replaced by a longer source from the church PC.'): array
    {
        return [
            '--operation' => $this->operation->operation_id,
            '--processing-id' => [$run->processing_id],
            '--note' => $note,
            '--apply' => true,
            '--yes' => true,
        ];
    }

    #[Test]
    public function it_writes_nothing_and_moves_no_file_without_apply(): void
    {
        [$run, $sermon] = $this->completedRunWithSermon();

        $this->artisan('historic-import:retire-run', [
            '--operation' => $this->operation->operation_id,
            '--processing-id' => [$run->processing_id],
            '--note' => 'A better source exists.',
        ])->expectsOutputToContain('DRY RUN')->assertSuccessful();

        $this->assertFalse($run->fresh()?->isRetired());
        $this->assertNotNull($sermon->fresh());
        Storage::disk('historic_quarantine')->assertExists('sermons/890/video.mp4');
        $this->assertSame(0, HistoricImportAlert::query()->count());
    }

    /**
     * The dry run's byte total is what an operator reads before approving a
     * retirement, so a unit error there misreports the blast radius.
     */
    #[Test]
    public function it_reports_the_asset_total_in_the_right_unit(): void
    {
        $sermon = Sermon::factory()->create([
            'publication_state' => SermonPublicationState::Quarantined,
            'asset_disk' => 'historic_quarantine',
            'video_file_path' => 'sermons/900/video.mp4',
            'audio_file_path' => null,
            'transcript_file_path' => null,
            'thumbnail_file_path' => null,
        ]);

        // 2 MiB exactly, so the expected rendering is unambiguous.
        Storage::disk('historic_quarantine')->put('sermons/900/video.mp4', str_repeat('x', 2 * 1024 * 1024));

        $run = MediaProcessingLog::factory()->create([
            'historic_import_operation_id' => $this->operation->id,
            'status' => ProcessingStatus::Completed,
            'current_step' => 'completed',
            'sermon_id' => $sermon->id,
            'processing_metadata' => [
                'created_sermon_ids' => [$sermon->id],
                'historic_import' => [
                    'operation_id' => $this->operation->operation_id,
                    'manifest_item_key' => '2024-07-28-morning',
                ],
            ],
        ]);

        $this->artisan('historic-import:retire-run', [
            '--operation' => $this->operation->operation_id,
            '--processing-id' => [$run->processing_id],
            '--note' => 'Checking the reported total.',
        ])->expectsOutputToContain('2 MiB')->assertSuccessful();
    }

    #[Test]
    public function it_refuses_apply_without_confirmation(): void
    {
        [$run] = $this->completedRunWithSermon();

        $this->artisan('historic-import:retire-run', [
            '--operation' => $this->operation->operation_id,
            '--processing-id' => [$run->processing_id],
            '--note' => 'A better source exists.',
            '--apply' => true,
        ])->assertFailed();

        $this->assertFalse($run->fresh()?->isRetired());
    }

    #[Test]
    public function it_withdraws_the_sermon_and_relocates_its_assets(): void
    {
        [$run, $sermon] = $this->completedRunWithSermon();
        $prefix = 'superseded/'.$this->operation->operation_id.'/'.$sermon->id;

        $this->artisan('historic-import:retire-run', $this->applyArgs($run))->assertSuccessful();

        $this->assertNull(Sermon::query()->find($sermon->id));
        $this->assertTrue($run->fresh()?->isRetired());

        $disk = Storage::disk('historic_quarantine');
        $disk->assertMissing('sermons/890/video.mp4');
        $disk->assertMissing('sermons/audio/run_sermon.mp3');
        $disk->assertMissing('transcripts/sermon_890.md');
        $disk->assertExists($prefix.'/video-video.mp4');
        $disk->assertExists($prefix.'/audio-run_sermon.mp3');
        $disk->assertExists($prefix.'/transcript-sermon_890.md');

        // The bytes are preserved, not just the paths.
        $this->assertSame('video-bytes', $disk->get($prefix.'/video-video.mp4'));
    }

    #[Test]
    public function it_records_an_inventory_that_survives_the_deleted_sermon(): void
    {
        [$run, $sermon] = $this->completedRunWithSermon();
        $note = 'The church PC holds a longer recording of this service.';

        $this->artisan('historic-import:retire-run', $this->applyArgs($run, $note))->assertSuccessful();

        $record = $run->fresh()?->retirementRecord();

        $this->assertIsArray($record);
        $this->assertSame($note, $record['note'] ?? null);
        $this->assertSame('operator', $record['recorded_by'] ?? null);
        $this->assertSame('2024-07-28-morning', $record['manifest_item_key'] ?? null);
        $this->assertSame('completed', $record['status_when_retired'] ?? null);
        $this->assertSame($sermon->id, $record['sermon']['id'] ?? null);
        $this->assertSame($sermon->slug, $record['sermon']['slug'] ?? null);
        $this->assertCount(3, $record['assets'] ?? []);

        $video = collect($record['assets'])->firstWhere('role', 'video');
        $this->assertSame('sermons/890/video.mp4', $video['from'] ?? null);
        $this->assertSame(hash('sha256', 'video-bytes'), $video['sha256'] ?? null);

        // The disk explains itself too, for a restore of one store without the other.
        Storage::disk('historic_quarantine')
            ->assertExists('superseded/'.$this->operation->operation_id.'/'.$sermon->id.'/retirement.json');
    }

    #[Test]
    public function it_records_an_alert_so_the_pass_report_can_read_the_reason(): void
    {
        [$run] = $this->completedRunWithSermon();
        $note = 'Superseded by the church PC copy.';

        $this->artisan('historic-import:retire-run', $this->applyArgs($run, $note))->assertSuccessful();

        $alert = HistoricImportAlert::query()->sole();
        $this->assertSame('retired_superseded_source', $alert->kind);
        $this->assertSame($note, $alert->payload['facts']['reason'] ?? null);
    }

    #[Test]
    public function a_retired_run_stops_blocking_its_date(): void
    {
        [$run] = $this->completedRunWithSermon();

        $blocked = MediaProcessingLog::query()
            ->where('extracted_date', '2024-07-28')
            ->where('extracted_service', 'morning')
            ->notSuperseded()
            ->where('status', ProcessingStatus::Completed->value)
            ->exists();
        $this->assertTrue($blocked, 'The completed run should block its date before retirement.');

        $this->artisan('historic-import:retire-run', $this->applyArgs($run))->assertSuccessful();

        $stillBlocked = MediaProcessingLog::query()
            ->where('extracted_date', '2024-07-28')
            ->where('extracted_service', 'morning')
            ->notSuperseded()
            ->where('status', ProcessingStatus::Completed->value)
            ->exists();
        $this->assertFalse($stillBlocked, 'A retired run must not block its own re-import.');
    }

    #[Test]
    public function a_retired_run_reports_as_retired_rather_than_completed(): void
    {
        [$run] = $this->completedRunWithSermon();

        $status = app(HistoricVideoPassStatus::class);
        $this->assertSame('completed', $status->report($this->operation, ['2024-07-28-morning'])[0]['disposition']);

        $this->artisan('historic-import:retire-run', $this->applyArgs($run))->assertSuccessful();

        $this->assertSame('retired', $status->report($this->operation, ['2024-07-28-morning'])[0]['disposition']);
    }

    #[Test]
    public function a_reimport_after_retirement_reports_the_new_run_not_a_mixed_terminal(): void
    {
        [$run] = $this->completedRunWithSermon();

        $this->artisan('historic-import:retire-run', $this->applyArgs($run))->assertSuccessful();

        MediaProcessingLog::factory()->create([
            'historic_import_operation_id' => $this->operation->id,
            'status' => ProcessingStatus::Completed,
            'current_step' => 'completed',
            'extracted_date' => '2024-07-28',
            'extracted_service' => 'morning',
            'processing_metadata' => [
                'historic_import' => [
                    'operation_id' => $this->operation->operation_id,
                    'manifest_item_key' => '2024-07-28-morning',
                ],
            ],
        ]);

        $status = app(HistoricVideoPassStatus::class);
        $this->assertSame('completed', $status->report($this->operation, ['2024-07-28-morning'])[0]['disposition']);
    }

    #[Test]
    public function it_retires_a_run_that_never_produced_a_sermon(): void
    {
        $run = $this->heldRunWithoutSermon();

        $this->artisan('historic-import:retire-run', $this->applyArgs($run))
            ->expectsOutputToContain('sermons withdrawn: 0')
            ->assertSuccessful();

        $this->assertTrue($run->fresh()?->isRetired());

        $status = app(HistoricVideoPassStatus::class);
        $this->assertSame('retired', $status->report($this->operation, ['2023-07-16-morning'])[0]['disposition']);
    }

    /**
     * D4: #931, #934 and #935 were superseded when a later run of the same
     * identity won, not by any operator decision — they carry no note, no
     * status-when-retired and nothing the Phase 8 exit gate can read. The
     * command has to be able to give them one.
     */
    #[Test]
    public function it_records_a_disposition_for_a_run_another_path_already_superseded(): void
    {
        $run = $this->heldRunWithoutSermon();
        $supersededAt = now()->subDay()->startOfSecond();
        $run->forceFill(['superseded_at' => $supersededAt])->save();

        $this->artisan('historic-import:retire-run', $this->applyArgs($run, 'Superseded by #936, which completed.'))
            ->expectsOutputToContain('already superseded')
            ->assertSuccessful();

        $record = $run->fresh()?->retirementRecord();

        $this->assertIsArray($record);
        $this->assertSame('Superseded by #936, which completed.', $record['note']);
        $this->assertTrue($record['superseded_before_retirement']);
        $this->assertSame('failed', $record['status_when_retired']);

        // The moment it was actually withdrawn is not rewritten.
        $this->assertSame(
            $supersededAt->toDateTimeString(),
            $run->fresh()?->superseded_at?->toDateTimeString(),
        );
    }

    #[Test]
    public function it_is_idempotent(): void
    {
        [$run] = $this->completedRunWithSermon();

        $this->artisan('historic-import:retire-run', $this->applyArgs($run))->assertSuccessful();
        $this->artisan('historic-import:retire-run', $this->applyArgs($run))
            ->expectsOutputToContain('already retired: 1')
            ->assertSuccessful();

        $this->assertSame(1, HistoricImportAlert::query()->count());
    }

    /**
     * 1130 (2026-12-02): retirement left the run's livestream evidence standing, so its service kept
     * projecting the retired run's items beside its replacement's. Retiring now withdraws it once a
     * live run's evidence stands, and re-running retirement on a run retired before this fix withdraws
     * it then, which is how the existing retirements catch up.
     */
    #[Test]
    public function it_withdraws_the_runs_livestream_evidence_once_replaced_even_on_a_run_retired_before(): void
    {
        [$run] = $this->completedRunWithSermon();
        [$earlier] = $this->completedRunWithSermon('2024-08-04-morning');
        $replacement = MediaProcessingLog::factory()->livestream()->create();
        $service = ChurchService::factory()->create();

        foreach ([$run, $earlier, $replacement] as $owner) {
            $this->livestreamEvidence($service, $owner);
        }

        $earlier->putRetirement(['recorded_by' => 'operator', 'note' => 'Retired before evidence was withdrawn.', 'lane' => 'historic']);
        $earlier->forceFill(['superseded_at' => now()])->save();

        $this->artisan('historic-import:retire-run', $this->applyArgs($run))
            ->expectsOutputToContain('evidence withdrawn: 1')
            ->assertSuccessful();
        $this->artisan('historic-import:retire-run', $this->applyArgs($earlier))
            ->expectsOutputToContain('already retired: 1; sermons withdrawn: 0; sermons kept until replaced: 0; sermons restored: 0; assets relocated: 0; evidence withdrawn: 1')
            ->assertSuccessful();
        $this->artisan('historic-import:retire-run', $this->applyArgs($earlier))
            ->expectsOutputToContain('evidence withdrawn: 0')
            ->assertSuccessful();

        $withdrawn = app(ChurchServiceProjector::class)->activeSourceRecords($service->fresh()->sourceRecords)
            ->mapWithKeys(fn (ChurchServiceSourceRecord $record): array => [strtok($record->source_key, '|') => $record->isWithdrawal()])
            ->all();
        $expected = [$earlier->processing_id => true, $replacement->processing_id => false, $run->processing_id => true];
        ksort($withdrawn);
        ksort($expected);
        $this->assertSame($expected, $withdrawn);
    }

    /** Until a replacement reports, the retired run's items are all the service has, so they stay. */
    #[Test]
    public function it_leaves_the_evidence_of_a_run_nothing_has_replaced_yet(): void
    {
        [$run] = $this->completedRunWithSermon();
        $service = ChurchService::factory()->create();
        $record = $this->livestreamEvidence($service, $run);

        $this->artisan('historic-import:retire-run', $this->applyArgs($run))
            ->expectsOutputToContain('evidence withdrawn: 0')
            ->assertSuccessful();

        $this->assertSame([$record->id], app(ChurchServiceProjector::class)->activeSourceRecords($service->fresh()->sourceRecords)->modelKeys());
    }

    private function livestreamEvidence(ChurchService $service, MediaProcessingLog $owner): ChurchServiceSourceRecord
    {
        $record = ChurchServiceSourceRecord::factory()->create([
            'church_service_id' => $service->id,
            'source' => ChurchServiceSource::Livestream,
            'source_key' => $owner->processing_id.'|v1',
        ]);
        ChurchServiceItemAssertion::factory()->create(['source_record_id' => $record->id, 'title' => 'Sermon of '.$owner->processing_id]);

        return $record;
    }

    /**
     * An audio-only run re-cuts the archive's own sermon row in place (`sermon_binding`). The row is
     * the incumbent, not the run's result: retiring the run moves the run's files aside and puts the
     * row back as it stood before the run, never deletes it (stage C part 3, 11-29).
     *
     * @return array{0: MediaProcessingLog, 1: Sermon, 2: array<string, mixed>}
     */
    private function runThatTookOverAnIncumbent(): array
    {
        Storage::fake('public');
        Storage::disk('public')->put('sermons/audio/2005/11/incumbent.mp3', 'incumbent-bytes');

        $sermon = Sermon::factory()->create([
            'date' => '2005-11-20',
            'service' => 'evening',
            'publication_state' => SermonPublicationState::Published,
            'asset_disk' => null,
            'historic_import_operation_id' => null,
            'title' => '124B',
            'reference' => '2 Timothy 2:1-13',
            'audio_file_path' => 'sermons/audio/2005/11/incumbent.mp3',
            'video_file_path' => null,
            'transcript_file_path' => null,
            'thumbnail_file_path' => null,
            'summary' => null,
            'livestream_processing_id' => null,
        ]);

        $before = (array) DB::table('sermons')->where('id', $sermon->id)->first();
        unset($before['id'], $before['created_at'], $before['updated_at']);

        $run = MediaProcessingLog::factory()->create([
            'historic_import_operation_id' => $this->operation->id,
            'status' => ProcessingStatus::Completed,
            'current_step' => 'completed',
            'sermon_id' => $sermon->id,
            'extracted_date' => '2005-11-20',
            'extracted_service' => 'evening',
            'processing_metadata' => [
                'historic_import' => [
                    'operation_id' => $this->operation->operation_id,
                    'manifest_item_key' => '2005-11-20-evening',
                ],
                'sermon_binding' => [
                    'main_sermon_id' => $sermon->id,
                    'absorbed_sermon_ids' => [],
                    'linked_section_sermon_ids' => [],
                    'rule' => 'part_1_row',
                    'source' => 'audio_only_identity_bindings',
                ],
                'bound_rows_before_run' => [['sermon_id' => $sermon->id, 'attributes' => $before]],
            ],
        ]);

        $cut = "sermons/audio/{$run->processing_id}_sermon_ad9e70bebd16.mp3";
        Storage::disk('historic_quarantine')->put($cut, 'recut-bytes');
        Storage::disk('historic_quarantine')->put("transcripts/sermon_{$sermon->id}.md", 'recut-transcript');

        $sermon->forceFill([
            'publication_state' => SermonPublicationState::Quarantined,
            'asset_disk' => 'historic_quarantine',
            'historic_import_operation_id' => $this->operation->id,
            'audio_file_path' => $cut,
            'transcript_file_path' => "transcripts/sermon_{$sermon->id}.md",
            'summary' => 'An analysed summary of the re-cut.',
            'livestream_processing_id' => $run->processing_id,
        ])->save();

        ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id,
            'published_sermon_id' => $sermon->id,
            'published_at' => now(),
        ]);

        return [$run, $sermon, $before];
    }

    #[Test]
    public function it_restores_a_bound_incumbent_row_instead_of_deleting_it(): void
    {
        [$run, $sermon, $before] = $this->runThatTookOverAnIncumbent();
        $prefix = 'superseded/'.$this->operation->operation_id.'/'.$sermon->id.'/'.$run->processing_id;
        $cut = "sermons/audio/{$run->processing_id}_sermon_ad9e70bebd16.mp3";

        $this->artisan('historic-import:retire-run', $this->applyArgs($run))->assertSuccessful();

        $after = (array) DB::table('sermons')->where('id', $sermon->id)->first();
        unset($after['id'], $after['created_at'], $after['updated_at']);
        $this->assertSame($before, $after, 'every column is back as it stood before the run');
        $this->assertTrue($run->fresh()?->isRetired());

        $quarantine = Storage::disk('historic_quarantine');
        $quarantine->assertMissing($cut);
        $quarantine->assertMissing("transcripts/sermon_{$sermon->id}.md");
        $this->assertSame('recut-bytes', $quarantine->get($prefix.'/audio-'.basename($cut)));
        $this->assertSame('recut-transcript', $quarantine->get($prefix."/transcript-sermon_{$sermon->id}.md"));
        $quarantine->assertExists($prefix.'/retirement.json');
        $this->assertSame('incumbent-bytes', Storage::disk('public')->get('sermons/audio/2005/11/incumbent.mp3'));

        $record = $run->fresh()?->retirementRecord();
        $this->assertTrue($record['sermon']['restored_to_state_before_run'] ?? null);
        $this->assertCount(2, $record['assets'] ?? []);
    }

    #[Test]
    public function restoring_an_incumbent_discards_the_recut_fingerprint_and_its_reciprocal_hold(): void
    {
        [$run, $sermon] = $this->runThatTookOverAnIncumbent();
        $partner = Sermon::factory()->create();
        $fingerprint = SermonAudioFingerprint::query()->create([
            'sermon_id' => $sermon->id, 'audio_sha256' => str_repeat('a', 64), 'version' => 1,
            'seconds' => 1, 'envelope' => str_repeat('a', 10),
        ]);
        $holds = app(SuspectRecordingHold::class);
        $check = HoldSermonsSharingAudio::CHECK;
        $holds->raise($sermon, $check, ['key' => (string) $partner->id, 'partners' => [$partner->id]]);
        $holds->raise($partner, $check, ['key' => (string) $sermon->id, 'partners' => [$sermon->id]]);
        $holds->raise($partner, 'unheard_passage', ['key' => 'John 19']);

        $this->artisan('historic-import:retire-run', $this->applyArgs($run))->assertSuccessful();

        $this->assertModelMissing($fingerprint);
        $this->assertSame(['unheard_passage'], $holds->unreviewedChecks($partner->fresh()));
        $this->assertSame([], $holds->unreviewedChecks($sermon->fresh()));
    }

    #[Test]
    public function the_dry_run_says_a_bound_row_is_restored_not_withdrawn(): void
    {
        [$run, $sermon] = $this->runThatTookOverAnIncumbent();

        $this->artisan('historic-import:retire-run', [
            '--operation' => $this->operation->operation_id,
            '--processing-id' => [$run->processing_id],
            '--note' => 'Re-run the canary.',
        ])->expectsOutputToContain('restored as before the run')->assertSuccessful();

        $this->assertSame(SermonPublicationState::Quarantined, $sermon->fresh()?->publication_state);
    }

    /** Two runs of one row write the same transcript name; each retirement keeps its own folder. */
    #[Test]
    public function a_second_retirement_of_the_same_row_does_not_collide_with_the_first(): void
    {
        [$first, $sermon, $before] = $this->runThatTookOverAnIncumbent();
        $this->artisan('historic-import:retire-run', $this->applyArgs($first))->assertSuccessful();

        $second = MediaProcessingLog::factory()->create([
            'historic_import_operation_id' => $this->operation->id,
            'status' => ProcessingStatus::Failed,
            'current_step' => 'manual_review_required',
            'sermon_id' => $sermon->id,
            'processing_metadata' => [
                ...$first->fresh()->processing_metadata->toArray(),
                'retirement' => null,
            ],
        ]);
        Storage::disk('historic_quarantine')->put("transcripts/sermon_{$sermon->id}.md", 'second-transcript');
        $sermon->refresh()->forceFill([
            'publication_state' => SermonPublicationState::Quarantined,
            'asset_disk' => 'historic_quarantine',
            'historic_import_operation_id' => $this->operation->id,
            'audio_file_path' => null,
            'transcript_file_path' => "transcripts/sermon_{$sermon->id}.md",
        ])->save();

        $this->artisan('historic-import:retire-run', $this->applyArgs($second))->assertSuccessful();

        $this->assertSame('second-transcript', Storage::disk('historic_quarantine')->get(
            'superseded/'.$this->operation->operation_id.'/'.$sermon->id.'/'.$second->processing_id."/transcript-sermon_{$sermon->id}.md",
        ));
        $after = (array) DB::table('sermons')->where('id', $sermon->id)->first();
        unset($after['id'], $after['created_at'], $after['updated_at']);
        $this->assertSame($before, $after);
    }

    /** Without the record of how the row stood, retirement cannot restore it and must not delete it. */
    #[Test]
    public function it_refuses_a_bound_row_with_no_record_of_its_state_before_the_run(): void
    {
        [$run, $sermon] = $this->runThatTookOverAnIncumbent();
        $metadata = $run->processing_metadata->toArray();
        unset($metadata['bound_rows_before_run']);
        $run->forceFill(['processing_metadata' => $metadata])->save();

        $this->artisan('historic-import:retire-run', $this->applyArgs($run))
            ->expectsOutputToContain('no record of how it stood before the run')
            ->assertFailed();

        $this->assertNotNull($sermon->fresh());
        $this->assertFalse($run->fresh()?->isRetired());
        Storage::disk('historic_quarantine')->assertExists("transcripts/sermon_{$sermon->id}.md");
    }

    #[Test]
    public function it_refuses_to_delete_a_legacy_row_without_creation_evidence(): void
    {
        [$run, $sermon] = $this->completedRunWithSermon();
        $run->writeProcessingMetadata(static function (array $metadata): array {
            unset($metadata['created_sermon_ids']);

            return $metadata;
        });

        $this->artisan('historic-import:retire-run', $this->applyArgs($run))
            ->expectsOutputToContain('no evidence that it created')
            ->assertFailed();

        $this->assertModelExists($sermon);
        Storage::disk('historic_quarantine')->assertExists($sermon->video_file_path);
    }

    /**
     * A run from before 2 December 2026 kept no note of the sermons it created. The order of events
     * proves it instead, the shape 1132 has: the run cut its sermon, then the row appeared.
     *
     * @return array{0: MediaProcessingLog, 1: Sermon}
     */
    private function runFromBeforeCreationWasNoted(): array
    {
        [$run, $sermon] = $this->completedRunWithSermon();
        $run->writeProcessingMetadata(static function (array $metadata): array {
            unset($metadata['created_sermon_ids']);

            return $metadata;
        });
        $run->forceFill(['created_at' => '2026-09-04 13:36:49'])->save();
        SermonProcessingStep::factory()->create(['processing_id' => $run->processing_id, 'step' => 'extract_sermon', 'created_at' => '2026-09-05 00:12:03']);
        $sermon->forceFill([
            'livestream_processing_id' => $run->processing_id, 'historic_import_operation_id' => $this->operation->id,
            'date' => '2024-07-28', 'service' => 'morning', 'created_at' => '2026-09-05 00:12:45',
        ])->save();

        return [$run, $sermon];
    }

    #[Test]
    public function it_retires_a_run_whose_order_of_events_proves_it_created_the_sermon(): void
    {
        [$run, $sermon] = $this->runFromBeforeCreationWasNoted();

        $this->artisan('historic-import:retire-run', $this->applyArgs($run))->assertSuccessful();

        $this->assertModelMissing($sermon);
        $this->assertTrue($run->fresh()?->isRetired());
    }

    /** @return array<string, array{0: string}> */
    public static function eventsThatProveNothing(): array
    {
        return [
            'the row is older than the cut' => ['older'],
            'the run has no record of its cut' => ['no_cut'],
            'the row names another run' => ['other_owner'],
            'the row belongs to another operation' => ['other_operation'],
            'another run of the service came first' => ['earlier_run'],
            'another run points at the row' => ['shared'],
            'an earlier run that failed was withdrawn only after the cut began' => ['late_withdrawal'],
            'an earlier run, since withdrawn, finished' => ['withdrawn_finished_run'],
        ];
    }

    #[Test]
    #[DataProvider('eventsThatProveNothing')]
    public function it_refuses_a_legacy_row_whose_order_of_events_proves_nothing(string $doubt): void
    {
        [$run, $sermon] = $this->runFromBeforeCreationWasNoted();

        match ($doubt) {
            'older' => $sermon->forceFill(['created_at' => '2026-09-05 00:12:02'])->save(),
            'no_cut' => SermonProcessingStep::query()->delete(),
            'other_owner' => $sermon->forceFill(['livestream_processing_id' => MediaProcessingLog::factory()->create(['extracted_date' => '2020-01-05'])->processing_id])->save(),
            'other_operation' => $sermon->forceFill(['historic_import_operation_id' => null])->save(),
            'earlier_run' => MediaProcessingLog::factory()->create([
                'extracted_date' => '2024-07-28', 'extracted_service' => 'morning', 'sermon_id' => null, 'created_at' => '2026-07-10 00:00:00',
            ]),
            'shared' => MediaProcessingLog::factory()->create([
                'extracted_date' => '2024-08-04', 'extracted_service' => 'morning', 'sermon_id' => $sermon->id, 'created_at' => '2026-10-01 00:00:00',
            ]),
            'late_withdrawal' => $this->earlierRunOfTheService(ProcessingStatus::Failed, '2026-09-05 00:12:04'),
            'withdrawn_finished_run' => $this->earlierRunOfTheService(ProcessingStatus::Completed, '2026-09-01 00:00:00'),
        };

        $this->artisan('historic-import:retire-run', $this->applyArgs($run))
            ->expectsOutputToContain('no evidence that it created')
            ->assertFailed();

        $this->assertModelExists($sermon);
        $this->assertFalse($run->fresh()?->isRetired());
    }

    private function earlierRunOfTheService(ProcessingStatus $status, string $supersededAt): MediaProcessingLog
    {
        return MediaProcessingLog::factory()->create([
            'extracted_date' => '2024-07-28', 'extracted_service' => 'morning', 'sermon_id' => null,
            'status' => $status, 'created_at' => '2026-07-10 00:00:00', 'superseded_at' => $supersededAt,
        ]);
    }

    /** 18421: run 919 failed with no sermon and was withdrawn days before 18421 cut the one there is. */
    #[Test]
    public function an_earlier_run_that_failed_and_was_withdrawn_before_the_cut_casts_no_doubt(): void
    {
        [$run, $sermon] = $this->runFromBeforeCreationWasNoted();
        $this->earlierRunOfTheService(ProcessingStatus::Failed, '2026-09-05 00:12:02');

        $this->artisan('historic-import:retire-run', $this->applyArgs($run))->assertSuccessful();

        $this->assertModelMissing($sermon);
    }

    /**
     * A run from before 30 November 2026 that re-cut a record older than itself, and kept no note of how
     * the record stood: the shape 18430, 18431, 1380 and 1381 have.
     *
     * @return array{0: MediaProcessingLog, 1: Sermon}
     */
    private function runThatReplacedAnOlderSermon(): array
    {
        [$run, $sermon] = $this->runFromBeforeCreationWasNoted();
        $sermon->forceFill([
            'created_at' => '2026-07-09 19:36:05', 'title' => 'The parable of the sower', 'title_provenance' => 'ai_analysis',
            'slug' => 'sunday-28th-july-2024', 'source_type' => 'livestream', 'content_type' => 'sermon', 'reference' => 'Luke 8:1-15',
            'preacher_source' => PreacherSource::Manual, 'recording_metadata' => null, 'partial_recording' => false,
            'segment_start_time' => 18.859, 'segment_end_time' => 1740.38, 'duration' => 1721.521,
            'summary' => 'A summary of the faulty cut.', 'points' => ['A point of the faulty cut'],
        ])->save();

        return [$run, $sermon->refresh()];
    }

    #[Test]
    public function a_sermon_older_than_its_run_is_kept_without_the_runs_cut(): void
    {
        [$run, $sermon] = $this->runThatReplacedAnOlderSermon();
        $prefix = 'superseded/'.$this->operation->operation_id.'/'.$sermon->id.'/'.$run->processing_id;

        $this->artisan('historic-import:retire-run', $this->applyArgs($run))
            ->expectsOutputToContain('kept for the next run')
            ->assertSuccessful();

        $kept = $sermon->fresh();
        $this->assertInstanceOf(Sermon::class, $kept);
        $this->assertTrue($run->fresh()?->isRetired());
        $this->assertSame(
            $sermon->only(['title', 'slug', 'reference', 'preacher', 'preacher_id', 'series']),
            $kept->only(['title', 'slug', 'reference', 'preacher', 'preacher_id', 'series']),
        );
        $this->assertSame(PreacherSource::Manual, $kept->preacher_source);
        $this->assertSame(SermonPublicationState::Quarantined, $kept->publication_state);

        foreach (['asset_disk', 'livestream_processing_id', 'video_file_path', 'audio_file_path', 'transcript_file_path', 'duration', 'segment_start_time', 'segment_end_time', 'summary', 'points'] as $column) {
            $this->assertNull($kept->getRawOriginal($column), $column);
        }

        $disk = Storage::disk('historic_quarantine');
        $disk->assertMissing('sermons/890/video.mp4');
        $this->assertSame('video-bytes', $disk->get($prefix.'/video-video.mp4'));

        // Nothing is lost: what was cleared is in the record.
        $record = $run->fresh()?->retirementRecord();
        $this->assertTrue($record['sermon']['kept_for_next_run'] ?? null);
        $this->assertFalse($record['sermon']['restored_to_state_before_run'] ?? null);
        $this->assertSame('A summary of the faulty cut.', $record['sermon']['cleared']['summary'] ?? null);
        $this->assertSame('sermons/890/video.mp4', $record['sermon']['cleared']['video_file_path'] ?? null);
    }

    #[Test]
    public function the_next_run_of_the_service_uses_the_sermon_that_was_kept(): void
    {
        [$run, $sermon] = $this->runThatReplacedAnOlderSermon();
        $this->artisan('historic-import:retire-run', $this->applyArgs($run))->assertSuccessful();

        config(['media-processing.storage.sermon_disk' => 'historic_staging']);
        $next = MediaProcessingLog::factory()->livestream()->create([
            'historic_import_operation_id' => $this->operation->id,
            'extracted_date' => '2024-07-28', 'extracted_service' => 'morning', 'sermon_id' => null,
        ]);

        $made = app(SermonCreationService::class)->createSermon($next, new SermonCreationOptions(
            audioFilePath: 'sermons/audio/next.mp3',
            originalFilename: '2024-07-28.mp4',
            sourceType: SermonSourceType::Livestream,
            livestreamProcessingId: $next->processing_id,
            videoFilePath: 'sermons/next/video.mp4',
            date: '2024-07-28',
            service: SermonService::Morning,
            aiAnalysis: ['points' => ['A point of the new cut']],
        ));

        $this->assertTrue($made->is($sermon));
        $this->assertSame('sunday-28th-july-2024', $made->slug);
        $this->assertSame('historic_staging', $made->asset_disk);
        $this->assertSame('sermons/next/video.mp4', $made->video_file_path);
        $this->assertSame($next->processing_id, $made->livestream_processing_id);
        $this->assertSame(['A point of the new cut'], $made->points);
        $this->assertSame(SermonPublicationState::Quarantined, $made->publication_state);
    }

    /** @return array<string, array{0: string}> */
    public static function reasonsNotToKeepAnOlderSermon(): array
    {
        return [
            'it names another run' => ['other_owner'],
            'another standing run points at it' => ['shared'],
            'it carries notes about its recording' => ['recording_notes'],
            'it is marked as partly recorded' => ['partial'],
            'a section published it' => ['published_section'],
            'it is another service\'s sermon' => ['other_service'],
        ];
    }

    #[Test]
    #[DataProvider('reasonsNotToKeepAnOlderSermon')]
    public function an_older_sermon_that_may_not_be_only_the_runs_cut_is_refused(string $doubt): void
    {
        [$run, $sermon] = $this->runThatReplacedAnOlderSermon();

        match ($doubt) {
            'other_owner' => $sermon->forceFill(['livestream_processing_id' => MediaProcessingLog::factory()->create(['extracted_date' => '2020-01-05'])->processing_id])->save(),
            'shared' => MediaProcessingLog::factory()->create(['extracted_date' => '2024-08-04', 'sermon_id' => $sermon->id, 'superseded_at' => null]),
            'recording_notes' => $sermon->forceFill(['recording_metadata' => ['suspect_recording' => ['note' => 'Checked by hand.']]])->save(),
            'partial' => $sermon->forceFill(['partial_recording' => true])->save(),
            'published_section' => ServiceSection::factory()->create(['media_processing_log_id' => $run->id, 'published_sermon_id' => $sermon->id]),
            'other_service' => $sermon->forceFill(['service' => 'evening'])->save(),
        };

        $this->artisan('historic-import:retire-run', $this->applyArgs($run))
            ->expectsOutputToContain('no evidence that it created')
            ->assertFailed();

        $this->assertSame('sermons/890/video.mp4', $sermon->fresh()?->video_file_path);
        $this->assertFalse($run->fresh()?->isRetired());
        Storage::disk('historic_quarantine')->assertExists('sermons/890/video.mp4');
    }

    /** A released re-cut is public; undoing it is release's business, not retirement's. */
    #[Test]
    public function it_refuses_a_bound_row_whose_recut_was_released(): void
    {
        [$run, $sermon] = $this->runThatTookOverAnIncumbent();
        $sermon->forceFill(['publication_state' => SermonPublicationState::Published, 'asset_disk' => 'public'])->save();

        $this->artisan('historic-import:retire-run', $this->applyArgs($run))
            ->expectsOutputToContain('was released')
            ->assertFailed();

        $this->assertSame('public', $sermon->fresh()?->asset_disk);
        $this->assertFalse($run->fresh()?->isRetired());
    }

    #[Test]
    public function it_refuses_a_published_sermon(): void
    {
        [$run, $sermon] = $this->completedRunWithSermon();
        $sermon->forceFill(['publication_state' => SermonPublicationState::Published])->save();

        $this->artisan('historic-import:retire-run', $this->applyArgs($run))->assertFailed();

        $this->assertFalse($run->fresh()?->isRetired());
        $this->assertNotNull($sermon->fresh());
        Storage::disk('historic_quarantine')->assertExists('sermons/890/video.mp4');
    }

    #[Test]
    public function it_refuses_a_sermon_a_service_section_has_published(): void
    {
        [$run, $sermon] = $this->completedRunWithSermon();

        ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id,
            'published_sermon_id' => $sermon->id,
            'published_at' => now(),
        ]);

        $this->artisan('historic-import:retire-run', $this->applyArgs($run))->assertFailed();

        $this->assertFalse($run->fresh()?->isRetired());
        $this->assertNotNull($sermon->fresh());
        Storage::disk('historic_quarantine')->assertExists('sermons/890/video.mp4');
    }

    #[Test]
    public function it_refuses_a_run_still_in_flight(): void
    {
        [$run] = $this->completedRunWithSermon();
        $run->forceFill(['status' => ProcessingStatus::Processing])->save();

        $this->artisan('historic-import:retire-run', $this->applyArgs($run))
            ->expectsOutputToContain('still in flight')
            ->assertFailed();

        $this->assertFalse($run->fresh()?->isRetired());
    }

    #[Test]
    public function it_refuses_a_run_belonging_to_another_operation(): void
    {
        $other = $this->createHistoricImportOperation(str_repeat('d', 64));
        [$run] = $this->completedRunWithSermon();

        $this->artisan('historic-import:retire-run', [
            '--operation' => $other->operation_id,
            '--processing-id' => [$run->processing_id],
            '--note' => 'Wrong operation.',
            '--apply' => true,
            '--yes' => true,
        ])->assertFailed();

        $this->assertFalse($run->fresh()?->isRetired());
    }

    #[Test]
    public function it_refuses_a_retirement_with_no_note(): void
    {
        [$run, $sermon] = $this->completedRunWithSermon();

        $this->artisan('historic-import:retire-run', [
            '--operation' => $this->operation->operation_id,
            '--processing-id' => [$run->processing_id],
            '--apply' => true,
            '--yes' => true,
        ])->assertFailed();

        $this->assertFalse($run->fresh()?->isRetired());
        $this->assertNotNull($sermon->fresh());
        Storage::disk('historic_quarantine')->assertExists('sermons/890/video.mp4');
    }

    #[Test]
    public function it_refuses_to_overwrite_an_existing_superseded_asset(): void
    {
        [$run, $sermon] = $this->completedRunWithSermon();
        $prefix = 'superseded/'.$this->operation->operation_id.'/'.$sermon->id;
        Storage::disk('historic_quarantine')->put($prefix.'/video-video.mp4', 'an-earlier-retirement');

        $this->artisan('historic-import:retire-run', $this->applyArgs($run))->assertFailed();

        // Nothing moved, nothing deleted: the sermon is exactly as it was.
        $this->assertNotNull($sermon->fresh());
        $this->assertFalse($run->fresh()?->isRetired());
        Storage::disk('historic_quarantine')->assertExists('sermons/890/video.mp4');
        Storage::disk('historic_quarantine')->assertExists('sermons/audio/run_sermon.mp3');
        $this->assertSame(
            'an-earlier-retirement',
            Storage::disk('historic_quarantine')->get($prefix.'/video-video.mp4'),
        );
    }

    #[Test]
    public function it_skips_an_asset_column_whose_file_is_already_gone(): void
    {
        [$run, $sermon] = $this->completedRunWithSermon();
        Storage::disk('historic_quarantine')->delete('sermons/audio/run_sermon.mp3');

        $this->artisan('historic-import:retire-run', $this->applyArgs($run))->assertSuccessful();

        $this->assertNull(Sermon::query()->find($sermon->id));
        $this->assertCount(2, $run->fresh()?->retirementRecord()['assets'] ?? []);
    }

    #[Test]
    public function it_retires_a_weekly_run_into_the_operation_and_keeps_its_published_sermon(): void
    {
        [$run, $sermon] = $this->weeklyRunWithSermon();

        $this->artisan('historic-import:retire-run', $this->applyArgs($run, 'Re-imported in the round (plan §4.1a step 3b).'))
            ->assertSuccessful();

        $run = $run->fresh();
        $this->assertTrue($run?->isRetired());
        $this->assertSame('weekly', $run?->retirementRecord()['lane'] ?? null);
        $this->assertSame('2026-03-01-morning', $run?->retirementRecord()['manifest_item_key'] ?? null);
        $this->assertSame($sermon->id, $run?->retirementRecord()['sermon']['id'] ?? null);
        $this->assertTrue($run?->retirementRecord()['sermon']['awaiting_replacement'] ?? false);
        $this->assertSame(SermonPublicationState::Published, $sermon->fresh()?->publication_state);
        Storage::disk('public')->assertExists('sermons/858/video.mp4');
    }

    #[Test]
    public function a_retired_weekly_run_stops_blocking_its_date(): void
    {
        [$run] = $this->weeklyRunWithSermon();

        $this->artisan('historic-import:retire-run', $this->applyArgs($run, 'Re-imported in the round.'))->assertSuccessful();

        $this->assertFalse(MediaProcessingLog::query()
            ->where('extracted_date', '2026-03-01')
            ->where('extracted_service', 'morning')
            ->notSuperseded()
            ->where('status', ProcessingStatus::Completed->value)
            ->exists());
    }

    /** 909's sermon 857 is quarantined: nothing public to keep, so it is withdrawn as a historic run's is. */
    #[Test]
    public function it_withdraws_a_weekly_runs_unpublished_sermon(): void
    {
        [$run, $sermon] = $this->weeklyRunWithSermon(SermonPublicationState::Quarantined);

        $this->artisan('historic-import:retire-run', $this->applyArgs($run, 'Re-imported in the round.'))->assertSuccessful();

        $this->assertNull($sermon->fresh());
        $this->assertFalse($run->fresh()?->retirementRecord()['sermon']['awaiting_replacement'] ?? true);
        Storage::disk('public')->assertMissing('sermons/858/video.mp4');
        Storage::disk('public')->assertExists("superseded/{$this->operation->operation_id}/{$sermon->id}/video-video.mp4");
    }

    /** 890, 909: published song clips leave every reader with their run; release must find them to replace. */
    #[Test]
    public function it_records_a_weekly_runs_published_sections(): void
    {
        [$run] = $this->weeklyRunWithSermon();
        $published = ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id,
            'publication_status' => ServiceSectionPublicationStatus::Published,
        ]);
        ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id,
            'publication_status' => ServiceSectionPublicationStatus::NotApplicable,
        ]);

        $this->artisan('historic-import:retire-run', $this->applyArgs($run, 'Re-imported in the round.'))->assertSuccessful();

        $this->assertSame([$published->id], $run->fresh()?->retirementRecord()['published_sections'] ?? null);
    }

    #[Test]
    public function it_still_refuses_a_historic_runs_published_sermon_while_keeping_a_weekly_ones(): void
    {
        [$historic, $historicSermon] = $this->completedRunWithSermon();
        $historicSermon->forceFill(['publication_state' => SermonPublicationState::Published])->save();

        $this->artisan('historic-import:retire-run', $this->applyArgs($historic))->assertFailed();

        $this->assertFalse($historic->fresh()?->isRetired());
    }

    #[Test]
    public function it_refuses_a_weekly_run_that_is_not_a_livestream(): void
    {
        [$run] = $this->weeklyRunWithSermon();
        $run->forceFill(['processing_type' => MediaType::Audio])->save();

        $this->artisan('historic-import:retire-run', $this->applyArgs($run, 'Re-imported in the round.'))
            ->expectsOutputToContain('livestream')
            ->assertFailed();

        $this->assertFalse($run->fresh()?->isRetired());
    }

    #[Test]
    public function it_refuses_a_weekly_run_without_a_service_identity(): void
    {
        [$run] = $this->weeklyRunWithSermon();
        $run->forceFill(['extracted_date' => null])->save();

        $this->artisan('historic-import:retire-run', $this->applyArgs($run, 'Re-imported in the round.'))
            ->expectsOutputToContain('date and service')
            ->assertFailed();

        $this->assertFalse($run->fresh()?->isRetired());
    }
}
