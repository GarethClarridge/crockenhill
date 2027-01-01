<?php

declare(strict_types=1);

namespace Tests\Feature\Console;

use App\Enums\ChurchServiceSource;
use App\Enums\MediaType;
use App\Enums\ProcessingStatus;
use App\Enums\SermonService;
use App\Models\ChurchService;
use App\Models\ChurchServiceItem;
use App\Models\ChurchServiceSourceRecord;
use App\Models\HistoricImportAlert;
use App\Models\HistoricImportOperation;
use App\Models\MediaProcessingLog;
use App\Services\ChurchService\SourceAdapters\LivestreamSourceAdapter;
use App\Services\HistoricMedia\HistoricVideoPassStatus;
use App\Services\Processing\MediaProcessingRunTransitionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\CreatesHistoricImportOperations;
use Tests\TestCase;

class ExcludeHistoricRunCommandTest extends TestCase
{
    use CreatesHistoricImportOperations;
    use RefreshDatabase;

    private HistoricImportOperation $operation;

    protected function setUp(): void
    {
        parent::setUp();

        $this->operation = $this->createHistoricImportOperation();
    }

    private function heldRun(string $itemKey = '2023-07-16-morning'): MediaProcessingLog
    {
        return MediaProcessingLog::factory()->create([
            'historic_import_operation_id' => $this->operation->id,
            'status' => ProcessingStatus::Failed,
            'current_step' => 'manual_review_required',
            'processing_metadata' => [
                'historic_import' => [
                    'operation_id' => $this->operation->operation_id,
                    'manifest_item_key' => $itemKey,
                ],
            ],
        ]);
    }

    /**
     * The shape the historic import leaves: a service the run's projection created,
     * described by that run's livestream source record alone.
     */
    private function serviceOwnedBy(MediaProcessingLog $run): ChurchService
    {
        $service = ChurchService::factory()->create([
            'date' => '2025-11-29',
            'service' => SermonService::Morning->value,
        ]);
        ChurchServiceItem::factory()->livestream()->create(['church_service_id' => $service->id]);
        ChurchServiceSourceRecord::factory()->create([
            'church_service_id' => $service->id,
            'source' => ChurchServiceSource::Livestream,
            'source_key' => $run->processing_id.'|v'.LivestreamSourceAdapter::FORMAT_VERSION,
        ]);
        $run->forceFill(['church_service_id' => $service->id])->save();

        return $service;
    }

    #[Test]
    public function it_writes_nothing_without_apply(): void
    {
        $run = $this->heldRun();

        $this->artisan('historic-import:exclude-run', [
            '--operation' => $this->operation->operation_id,
            '--processing-id' => [$run->processing_id],
            '--note' => 'The recording holds the children\'s talk only.',
        ])->expectsOutputToContain('DRY RUN')->assertSuccessful();

        $this->assertFalse($run->fresh()?->isExcluded());
        $this->assertSame(0, HistoricImportAlert::query()->count());
    }

    #[Test]
    public function it_refuses_apply_without_confirmation(): void
    {
        $run = $this->heldRun();

        $this->artisan('historic-import:exclude-run', [
            '--operation' => $this->operation->operation_id,
            '--processing-id' => [$run->processing_id],
            '--note' => 'No sermon here.',
            '--apply' => true,
        ])->assertFailed();

        $this->assertFalse($run->fresh()?->isExcluded());
    }

    #[Test]
    public function it_records_the_exclusion_with_its_note_and_an_alert(): void
    {
        $run = $this->heldRun();
        $note = 'The recording is the children\'s talk in full; the sermon is in no held recording.';

        $this->artisan('historic-import:exclude-run', [
            '--operation' => $this->operation->operation_id,
            '--processing-id' => [$run->processing_id],
            '--note' => $note,
            '--apply' => true,
            '--yes' => true,
        ])->assertSuccessful();

        $fresh = $run->fresh();

        $this->assertTrue($fresh?->isExcluded());
        $this->assertSame(MediaProcessingLog::EXCLUSION_REASON_NO_SERMON_IN_SOURCE, $fresh?->exclusionReason());
        $this->assertFalse($fresh?->isExcludedSilentAudio());
        $this->assertSame($note, $fresh?->exclusionEvidence()['note'] ?? null);

        // The run keeps its own history; only the disposition changes.
        $this->assertSame(ProcessingStatus::Failed, $fresh?->status);
        $this->assertSame('manual_review_required', $fresh?->current_step);
        $this->assertSame('failed', $fresh?->exclusionEvidence()['status_when_excluded'] ?? null);

        $alert = HistoricImportAlert::query()->sole();
        $this->assertSame('excluded_no_sermon_in_source', $alert->kind);
        $this->assertSame($note, $alert->payload['facts']['reason'] ?? null);
    }

    #[Test]
    public function an_excluded_run_reports_as_excluded_rather_than_awaiting_review(): void
    {
        $run = $this->heldRun();

        $status = app(HistoricVideoPassStatus::class);
        $before = $status->report($this->operation, ['2023-07-16-morning']);
        $this->assertSame('manual_review', $before[0]['disposition']);

        $this->artisan('historic-import:exclude-run', [
            '--operation' => $this->operation->operation_id,
            '--processing-id' => [$run->processing_id],
            '--note' => 'No sermon in the source.',
            '--apply' => true,
            '--yes' => true,
        ])->assertSuccessful();

        $after = $status->report($this->operation, ['2023-07-16-morning']);
        $this->assertSame('excluded', $after[0]['disposition']);
    }

    #[Test]
    public function it_is_idempotent(): void
    {
        $run = $this->heldRun();
        $args = [
            '--operation' => $this->operation->operation_id,
            '--processing-id' => [$run->processing_id],
            '--note' => 'No sermon in the source.',
            '--apply' => true,
            '--yes' => true,
        ];

        $this->artisan('historic-import:exclude-run', $args)->assertSuccessful();
        $this->artisan('historic-import:exclude-run', $args)
            ->expectsOutputToContain('already excluded: 1')
            ->assertSuccessful();

        $this->assertSame(1, HistoricImportAlert::query()->count());
    }

    #[Test]
    public function it_calls_a_recording_silent_only_where_the_pipeline_found_it_so(): void
    {
        $run = $this->heldRun();

        $this->artisan('historic-import:exclude-run', [
            '--operation' => $this->operation->operation_id,
            '--processing-id' => [$run->processing_id],
            '--reason' => MediaProcessingLog::EXCLUSION_REASON_SOURCE_AUDIO_SILENT,
            '--note' => 'Its sound was never found missing.',
            '--apply' => true,
            '--yes' => true,
        ])->assertFailed();

        $this->assertFalse($run->fresh()?->isExcluded());
    }

    /** #1632: the pipeline holds a silent recording, and a person closes it once there is no copy with sound. */
    #[Test]
    public function it_closes_a_run_held_as_silent(): void
    {
        $run = $this->heldRun();
        $run->update(['processing_type' => MediaType::Livestream]);
        $run->writeProcessingMetadata(static fn (array $metadata): array => [...$metadata, 'silent_source' => ['frame_count' => 21012]]);
        app(MediaProcessingRunTransitionService::class)->markForManualReview($run, MediaProcessingLog::EXCLUSION_REASON_SOURCE_AUDIO_SILENT, 'The recording is silent.');

        $this->artisan('historic-import:exclude-run', [
            '--operation' => $this->operation->operation_id,
            '--processing-id' => [$run->processing_id],
            '--reason' => MediaProcessingLog::EXCLUSION_REASON_SOURCE_AUDIO_SILENT,
            '--note' => 'There is no copy with sound.',
            '--apply' => true,
            '--yes' => true,
        ])->assertSuccessful();

        $run->refresh();
        $this->assertTrue($run->isExcludedSilentAudio());
        $this->assertSame(21012, $run->exclusionEvidence()['frame_count'] ?? null);
        $this->assertSame(ProcessingStatus::Completed, $run->status);
        $this->assertSame('resolved', $run->manualReviewMetadata()['status']);
    }

    #[Test]
    public function it_refuses_a_run_belonging_to_another_operation(): void
    {
        $other = $this->createHistoricImportOperation(str_repeat('d', 64));
        $run = $this->heldRun();

        $this->artisan('historic-import:exclude-run', [
            '--operation' => $other->operation_id,
            '--processing-id' => [$run->processing_id],
            '--note' => 'Wrong operation.',
            '--apply' => true,
            '--yes' => true,
        ])->assertFailed();

        $this->assertFalse($run->fresh()?->isExcluded());
    }

    #[Test]
    public function it_refuses_an_exclusion_with_no_note(): void
    {
        $run = $this->heldRun();

        $this->artisan('historic-import:exclude-run', [
            '--operation' => $this->operation->operation_id,
            '--processing-id' => [$run->processing_id],
            '--apply' => true,
            '--yes' => true,
        ])->assertFailed();

        $this->assertFalse($run->fresh()?->isExcluded());
    }

    #[Test]
    public function it_records_a_rehearsal_with_the_run_whose_sermon_it_duplicates(): void
    {
        $rehearsal = $this->heldRun('2025-11-29-morning');
        $sunday = $this->heldRun('2025-11-30-morning');

        $this->artisan('historic-import:exclude-run', [
            '--operation' => $this->operation->operation_id,
            '--processing-id' => [$rehearsal->processing_id],
            '--reason' => MediaProcessingLog::EXCLUSION_REASON_REHEARSAL_DUPLICATE,
            '--duplicates' => $sunday->processing_id,
            '--note' => 'Saturday rehearsal of the Sunday sermon (ruling 2026-09-14).',
            '--apply' => true,
            '--yes' => true,
        ])->assertSuccessful();

        $fresh = $rehearsal->fresh();

        $this->assertSame(MediaProcessingLog::EXCLUSION_REASON_REHEARSAL_DUPLICATE, $fresh?->exclusionReason());
        $this->assertSame($sunday->processing_id, $fresh?->exclusionEvidence()['duplicates_processing_id'] ?? null);
        $this->assertFalse($sunday->fresh()?->isExcluded());
    }

    #[Test]
    public function it_refuses_a_rehearsal_that_does_not_name_the_run_it_duplicates(): void
    {
        $rehearsal = $this->heldRun();

        $this->artisan('historic-import:exclude-run', [
            '--operation' => $this->operation->operation_id,
            '--processing-id' => [$rehearsal->processing_id],
            '--reason' => MediaProcessingLog::EXCLUSION_REASON_REHEARSAL_DUPLICATE,
            '--note' => 'A rehearsal of nothing in particular.',
            '--apply' => true,
            '--yes' => true,
        ])->expectsOutputToContain('--duplicates')->assertFailed();

        $this->assertFalse($rehearsal->fresh()?->isExcluded());
    }

    #[Test]
    public function it_refuses_a_rehearsal_that_duplicates_itself(): void
    {
        $rehearsal = $this->heldRun();

        $this->artisan('historic-import:exclude-run', [
            '--operation' => $this->operation->operation_id,
            '--processing-id' => [$rehearsal->processing_id],
            '--reason' => MediaProcessingLog::EXCLUSION_REASON_REHEARSAL_DUPLICATE,
            '--duplicates' => $rehearsal->processing_id,
            '--note' => 'Names itself as the kept run.',
            '--apply' => true,
            '--yes' => true,
        ])->assertFailed();

        $this->assertFalse($rehearsal->fresh()?->isExcluded());
    }

    #[Test]
    public function it_refuses_a_rehearsal_whose_kept_run_is_itself_excluded(): void
    {
        $rehearsal = $this->heldRun('2025-11-29-morning');
        $sunday = $this->heldRun('2025-11-30-morning');
        $sunday->putExclusion(MediaProcessingLog::EXCLUSION_REASON_NO_SERMON_IN_SOURCE, ['note' => 'Earlier decision.']);

        $this->artisan('historic-import:exclude-run', [
            '--operation' => $this->operation->operation_id,
            '--processing-id' => [$rehearsal->processing_id],
            '--reason' => MediaProcessingLog::EXCLUSION_REASON_REHEARSAL_DUPLICATE,
            '--duplicates' => $sunday->processing_id,
            '--note' => 'The kept run is gone, so this would exclude the only copy.',
            '--apply' => true,
            '--yes' => true,
        ])->assertFailed();

        $this->assertFalse($rehearsal->fresh()?->isExcluded());
    }

    /**
     * One performance imported twice: the poorer recording is set aside for the
     * better master. The service is the real occasion, so it stays.
     */
    #[Test]
    public function it_records_a_duplicate_recording_with_the_kept_run_and_keeps_the_service(): void
    {
        $poorer = $this->heldRun('2025-11-30-morning');
        $service = $this->serviceOwnedBy($poorer);
        $better = $this->heldRun('2025-11-29-morning');

        $this->artisan('historic-import:exclude-run', [
            '--operation' => $this->operation->operation_id,
            '--processing-id' => [$poorer->processing_id],
            '--reason' => MediaProcessingLog::EXCLUSION_REASON_DUPLICATE_RECORDING,
            '--duplicates' => $better->processing_id,
            '--note' => 'Same service recorded once and imported twice; the other file is the better master.',
            '--apply' => true,
            '--yes' => true,
        ])->assertSuccessful();

        $fresh = $poorer->fresh();

        $this->assertSame(MediaProcessingLog::EXCLUSION_REASON_DUPLICATE_RECORDING, $fresh?->exclusionReason());
        $this->assertSame($better->processing_id, $fresh?->exclusionEvidence()['duplicates_processing_id'] ?? null);
        $this->assertModelExists($service);
        $this->assertFalse($better->fresh()?->isExcluded());
    }

    /**
     * 894 (operator, 2026-10-15): a weekly run's livestream download of a Sunday whose
     * local capture the historic import holds. It has no operation, and is set aside for
     * the historic master so it can no longer supersede it.
     */
    #[Test]
    public function it_records_a_weekly_run_as_a_duplicate_of_its_historic_master(): void
    {
        $weekly = MediaProcessingLog::factory()->create(['status' => ProcessingStatus::Failed, 'current_step' => 'sermon_creation']);
        $master = $this->heldRun('2024-11-17-morning');

        $this->artisan('historic-import:exclude-run', [
            '--processing-id' => [$weekly->processing_id],
            '--reason' => MediaProcessingLog::EXCLUSION_REASON_DUPLICATE_RECORDING,
            '--duplicates' => $master->processing_id,
            '--note' => 'The local 1080p capture holds the sermon; this is the 720p livestream.',
            '--apply' => true,
            '--yes' => true,
        ])->assertSuccessful();

        $fresh = $weekly->fresh();

        $this->assertSame(MediaProcessingLog::EXCLUSION_REASON_DUPLICATE_RECORDING, $fresh?->exclusionReason());
        $this->assertSame($master->processing_id, $fresh?->exclusionEvidence()['duplicates_processing_id'] ?? null);
        $this->assertSame(ProcessingStatus::Failed, $fresh?->status);
        $this->assertFalse($master->fresh()?->isExcluded());
    }

    /**
     * 546 (operator, 2026-10-15): the weekly livestream's cut joins the reading the historic
     * sermon capture lacks, so the weekly run is the master and the capture is set aside.
     */
    #[Test]
    public function it_records_a_historic_run_as_a_duplicate_of_a_weekly_master(): void
    {
        $capture = $this->heldRun('2024-01-21-morning');
        $weekly = MediaProcessingLog::factory()->create(['status' => ProcessingStatus::Failed]);

        $this->artisan('historic-import:exclude-run', [
            '--operation' => $this->operation->operation_id,
            '--processing-id' => [$capture->processing_id],
            '--reason' => MediaProcessingLog::EXCLUSION_REASON_DUPLICATE_RECORDING,
            '--duplicates' => $weekly->processing_id,
            '--note' => 'The livestream cut keeps the reading this capture lacks.',
            '--apply' => true,
            '--yes' => true,
        ])->assertSuccessful();

        $this->assertSame($weekly->processing_id, $capture->fresh()?->exclusionEvidence()['duplicates_processing_id'] ?? null);
    }

    /** Only a better master explains setting a weekly run aside; the other reasons are historic rulings. */
    #[Test]
    public function it_refuses_a_weekly_run_for_any_reason_but_a_duplicate_recording(): void
    {
        $weekly = MediaProcessingLog::factory()->create(['status' => ProcessingStatus::Failed]);

        $this->artisan('historic-import:exclude-run', [
            '--processing-id' => [$weekly->processing_id],
            '--reason' => MediaProcessingLog::EXCLUSION_REASON_NO_SERMON_IN_SOURCE,
            '--note' => 'No sermon.',
            '--apply' => true,
            '--yes' => true,
        ])->expectsOutputToContain('--operation')->assertFailed();

        $this->assertFalse($weekly->fresh()?->isExcluded());
    }

    #[Test]
    public function it_still_requires_the_operation_for_a_historic_run(): void
    {
        $poorer = $this->heldRun('2025-11-30-morning');
        $better = $this->heldRun('2025-11-29-morning');

        $this->artisan('historic-import:exclude-run', [
            '--processing-id' => [$poorer->processing_id],
            '--reason' => MediaProcessingLog::EXCLUSION_REASON_DUPLICATE_RECORDING,
            '--duplicates' => $better->processing_id,
            '--note' => 'Imported twice.',
            '--apply' => true,
            '--yes' => true,
        ])->expectsOutputToContain('--operation')->assertFailed();

        $this->assertFalse($poorer->fresh()?->isExcluded());
    }

    #[Test]
    public function it_refuses_a_duplicate_recording_that_does_not_name_the_kept_run(): void
    {
        $poorer = $this->heldRun();

        $this->artisan('historic-import:exclude-run', [
            '--operation' => $this->operation->operation_id,
            '--processing-id' => [$poorer->processing_id],
            '--reason' => MediaProcessingLog::EXCLUSION_REASON_DUPLICATE_RECORDING,
            '--note' => 'A duplicate of nothing in particular.',
            '--apply' => true,
            '--yes' => true,
        ])->expectsOutputToContain('--duplicates')->assertFailed();

        $this->assertFalse($poorer->fresh()?->isExcluded());
    }

    #[Test]
    public function it_refuses_a_duplicated_run_for_any_other_reason(): void
    {
        $run = $this->heldRun('2025-10-31-morning');
        $other = $this->heldRun('2025-11-02-morning');

        $this->artisan('historic-import:exclude-run', [
            '--operation' => $this->operation->operation_id,
            '--processing-id' => [$run->processing_id],
            '--reason' => MediaProcessingLog::EXCLUSION_REASON_PRIVATE_OCCASION,
            '--duplicates' => $other->processing_id,
            '--note' => 'A funeral does not duplicate anything.',
            '--apply' => true,
            '--yes' => true,
        ])->assertFailed();

        $this->assertFalse($run->fresh()?->isExcluded());
    }

    #[Test]
    public function it_records_a_private_occasion(): void
    {
        $funeral = $this->heldRun('2025-10-31-morning');

        $this->artisan('historic-import:exclude-run', [
            '--operation' => $this->operation->operation_id,
            '--processing-id' => [$funeral->processing_id],
            '--reason' => MediaProcessingLog::EXCLUSION_REASON_PRIVATE_OCCASION,
            '--note' => 'A funeral: a real service that does not belong in the sermon archive (ruling 2026-09-14).',
            '--apply' => true,
            '--yes' => true,
        ])->assertSuccessful();

        $fresh = $funeral->fresh();

        $this->assertSame(MediaProcessingLog::EXCLUSION_REASON_PRIVATE_OCCASION, $fresh?->exclusionReason());
        $this->assertSame('excluded_private_occasion', HistoricImportAlert::query()->sole()->kind);
    }

    /**
     * A funeral or a rehearsal would never have been uploaded had the week been
     * processed by hand, so its service goes too (operator ruling 2026-09-15). The
     * service was manufactured from this run alone, and nothing is lost with it.
     */
    #[Test]
    #[DataProvider('occasionReasons')]
    public function an_occasion_exclusion_removes_the_service_the_run_alone_created(string $reason): void
    {
        $sunday = $this->heldRun('2025-11-30-morning');
        $run = $this->heldRun('2025-11-29-morning');
        $service = $this->serviceOwnedBy($run);

        $this->artisan('historic-import:exclude-run', [
            '--operation' => $this->operation->operation_id,
            '--processing-id' => [$run->processing_id],
            '--reason' => $reason,
            '--duplicates' => $reason === MediaProcessingLog::EXCLUSION_REASON_REHEARSAL_DUPLICATE ? $sunday->processing_id : null,
            '--note' => 'Ruling 2026-09-15.',
        ])->expectsOutputToContain("service {$service->id}")->assertSuccessful();

        $this->assertModelExists($service);

        $this->artisan('historic-import:exclude-run', [
            '--operation' => $this->operation->operation_id,
            '--processing-id' => [$run->processing_id],
            '--reason' => $reason,
            '--duplicates' => $reason === MediaProcessingLog::EXCLUSION_REASON_REHEARSAL_DUPLICATE ? $sunday->processing_id : null,
            '--note' => 'Ruling 2026-09-15.',
            '--apply' => true,
            '--yes' => true,
        ])->assertSuccessful();

        $this->assertModelMissing($service);
        $this->assertSame(0, ChurchServiceItem::query()->where('church_service_id', $service->id)->count());
        $this->assertSame(0, ChurchServiceSourceRecord::query()->where('church_service_id', $service->id)->count());

        $fresh = $run->fresh();

        $this->assertTrue($fresh?->isExcluded());
        $this->assertNull($fresh?->church_service_id);
        $this->assertSame($service->id, $fresh?->exclusionEvidence()['removed_service']['id'] ?? null);
        $this->assertSame('2025-11-29', $fresh?->exclusionEvidence()['removed_service']['date'] ?? null);
    }

    /** @return array<string, array{string}> */
    public static function occasionReasons(): array
    {
        return [
            'rehearsal' => [MediaProcessingLog::EXCLUSION_REASON_REHEARSAL_DUPLICATE],
            'rehearsal of an unrecorded service' => [MediaProcessingLog::EXCLUSION_REASON_REHEARSAL],
            'private occasion' => [MediaProcessingLog::EXCLUSION_REASON_PRIVATE_OCCASION],
        ];
    }

    /**
     * 940 (operator, 2026-10-14): a rehearsal whose service was never recorded duplicates
     * no run, so there is no kept run to name, and naming one is refused.
     */
    #[Test]
    public function it_records_a_rehearsal_of_an_unrecorded_service_without_a_kept_run(): void
    {
        $rehearsal = $this->heldRun('2025-05-18-evening');
        $other = $this->heldRun('2025-05-18-morning');

        $this->artisan('historic-import:exclude-run', [
            '--operation' => $this->operation->operation_id,
            '--processing-id' => [$rehearsal->processing_id],
            '--reason' => MediaProcessingLog::EXCLUSION_REASON_REHEARSAL,
            '--duplicates' => $other->processing_id,
            '--note' => 'A rehearsal names no kept run.',
            '--apply' => true,
            '--yes' => true,
        ])->assertFailed();

        $this->assertFalse($rehearsal->fresh()?->isExcluded());

        $this->artisan('historic-import:exclude-run', [
            '--operation' => $this->operation->operation_id,
            '--processing-id' => [$rehearsal->processing_id],
            '--reason' => MediaProcessingLog::EXCLUSION_REASON_REHEARSAL,
            '--note' => 'Operator 2026-10-14: a rehearsal, not a service.',
            '--apply' => true,
            '--yes' => true,
        ])->assertSuccessful();

        $this->assertSame(MediaProcessingLog::EXCLUSION_REASON_REHEARSAL, $rehearsal->fresh()?->exclusionReason());
        $this->assertFalse($other->fresh()?->isExcluded());
    }

    /**
     * A recording that holds no sermon still belongs to a real service (D1), so
     * that reason never removes one.
     */
    #[Test]
    public function a_no_sermon_exclusion_keeps_the_service(): void
    {
        $run = $this->heldRun();
        $service = $this->serviceOwnedBy($run);

        $this->artisan('historic-import:exclude-run', [
            '--operation' => $this->operation->operation_id,
            '--processing-id' => [$run->processing_id],
            '--note' => 'The recording is the children\'s talk only.',
            '--apply' => true,
            '--yes' => true,
        ])->assertSuccessful();

        $this->assertModelExists($service);
        $this->assertSame($service->id, $run->fresh()?->church_service_id);
    }

    #[Test]
    public function it_refuses_to_remove_a_service_another_source_describes(): void
    {
        $run = $this->heldRun('2025-10-31-morning');
        $service = $this->serviceOwnedBy($run);
        ChurchServiceSourceRecord::factory()->create([
            'church_service_id' => $service->id,
            'source' => ChurchServiceSource::Email,
        ]);

        $this->artisan('historic-import:exclude-run', [
            '--operation' => $this->operation->operation_id,
            '--processing-id' => [$run->processing_id],
            '--reason' => MediaProcessingLog::EXCLUSION_REASON_PRIVATE_OCCASION,
            '--note' => 'Funeral with an emailed order of service.',
            '--apply' => true,
            '--yes' => true,
        ])->expectsOutputToContain('another source')->assertFailed();

        $this->assertModelExists($service);
        $this->assertFalse($run->fresh()?->isExcluded());
    }

    #[Test]
    public function it_refuses_to_remove_a_service_another_run_belongs_to(): void
    {
        $run = $this->heldRun('2025-10-31-morning');
        $service = $this->serviceOwnedBy($run);
        MediaProcessingLog::factory()->create(['church_service_id' => $service->id]);

        $this->artisan('historic-import:exclude-run', [
            '--operation' => $this->operation->operation_id,
            '--processing-id' => [$run->processing_id],
            '--reason' => MediaProcessingLog::EXCLUSION_REASON_PRIVATE_OCCASION,
            '--note' => 'Another run shares the service.',
            '--apply' => true,
            '--yes' => true,
        ])->expectsOutputToContain('another run')->assertFailed();

        $this->assertModelExists($service);
        $this->assertFalse($run->fresh()?->isExcluded());
    }

    #[Test]
    public function it_will_not_overwrite_a_silent_source_exclusion(): void
    {
        $run = $this->heldRun();
        $run->putExclusion(MediaProcessingLog::EXCLUSION_REASON_SOURCE_AUDIO_SILENT, ['frame_count' => 22857]);

        $this->artisan('historic-import:exclude-run', [
            '--operation' => $this->operation->operation_id,
            '--processing-id' => [$run->processing_id],
            '--note' => 'Trying to relabel a silent source.',
            '--apply' => true,
            '--yes' => true,
        ])->assertFailed();

        $this->assertTrue($run->fresh()?->isExcludedSilentAudio());
    }

    /** 894 (operator, 2026-10-15): the exclusion is taken back once the better design lets the run keep the service. */
    #[Test]
    public function an_operator_exclusion_is_rescinded_and_kept_on_record(): void
    {
        $weekly = MediaProcessingLog::factory()->create(['status' => ProcessingStatus::Failed]);
        $weekly->putExclusion(MediaProcessingLog::EXCLUSION_REASON_DUPLICATE_RECORDING, ['note' => 'Set aside for the capture.']);
        $arguments = ['--processing-id' => $weekly->processing_id, '--note' => 'It keeps the service and adopts the better sermon.'];

        $this->artisan('historic-import:rescind-exclusion', $arguments)->expectsOutputToContain('DRY RUN')->assertSuccessful();
        $this->assertTrue($weekly->fresh()?->isExcluded());

        $this->artisan('historic-import:rescind-exclusion', [...$arguments, '--apply' => true])->assertFailed();
        $this->artisan('historic-import:rescind-exclusion', [...$arguments, '--apply' => true, '--yes' => true])->assertSuccessful();

        $fresh = $weekly->fresh();
        $rescinded = $fresh?->processing_metadata?->toArray()['rescinded_exclusions'] ?? [];

        $this->assertFalse($fresh?->isExcluded());
        $this->assertSame(ProcessingStatus::Failed, $fresh?->status);
        $this->assertCount(1, $rescinded);
        $this->assertSame(MediaProcessingLog::EXCLUSION_REASON_DUPLICATE_RECORDING, $rescinded[0]['reason'] ?? null);
        $this->assertSame('It keeps the service and adopts the better sermon.', $rescinded[0]['note'] ?? null);
    }

    #[Test]
    public function a_silent_source_or_a_removed_service_is_never_rescinded(): void
    {
        $silent = $this->heldRun();
        $silent->putExclusion(MediaProcessingLog::EXCLUSION_REASON_SOURCE_AUDIO_SILENT, ['frame_count' => 22857]);
        $rehearsal = $this->heldRun('2025-11-29-morning');
        $rehearsal->putExclusion(MediaProcessingLog::EXCLUSION_REASON_REHEARSAL, ['note' => 'Rehearsal.', 'removed_service' => ['id' => 1]]);
        $standing = $this->heldRun('2025-11-30-morning');

        foreach ([$silent, $rehearsal, $standing] as $run) {
            $this->artisan('historic-import:rescind-exclusion', [
                '--processing-id' => $run->processing_id,
                '--note' => 'Taking it back.',
                '--apply' => true,
                '--yes' => true,
            ])->assertFailed();
        }

        $this->assertTrue($silent->fresh()?->isExcludedSilentAudio());
        $this->assertTrue($rehearsal->fresh()?->isExcluded());
        $this->assertFalse($standing->fresh()?->isExcluded());
    }
}
