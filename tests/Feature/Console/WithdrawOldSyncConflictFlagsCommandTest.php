<?php

declare(strict_types=1);

namespace Tests\Feature\Console;

use App\Enums\ChurchServiceItemSource;
use App\Enums\ChurchServiceSource;
use App\Enums\ChurchServiceProposalStatus;
use App\Enums\SermonService;
use App\Enums\ServiceSectionType;
use App\Events\ChurchServiceCanonicalListChanged;
use App\Models\ChurchService;
use App\Models\ChurchServiceItem;
use App\Models\ChurchServiceSourceRecord;
use App\Models\MediaProcessingLog;
use App\Models\ServiceSection;
use App\Services\ChurchService\LivestreamChurchServiceProjectionService;
use App\Services\ChurchService\ServiceReviewRecheck;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The removed item sync flagged services "Incoming service data conflicted with existing items."
 * and nothing withdrew the reason once the evidence projector settled the disagreement: 122 local
 * services stayed flagged with no live cause (service review backlog plan, journey 2, 2026-12-10).
 */
class WithdrawOldSyncConflictFlagsCommandTest extends TestCase
{
    use RefreshDatabase;

    private const string REPORT = 'private/service-review/test-withdraw-old-sync-conflict-flags.json';

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
    }

    #[Test]
    public function a_service_whose_evidence_projects_cleanly_loses_the_old_sync_flag_and_keeps_its_rows(): void
    {
        $churchService = $this->flaggedByTheOldSync($this->serviceProjectedByARun());
        $before = $churchService->items()->orderBy('position')->pluck('id')->all();

        $this->artisan('service:withdraw-old-sync-conflict-flags', ['--report' => self::REPORT])->assertSuccessful();

        $this->assertSame('withdrawable', $this->report()['services'][0]['outcome']);
        $this->assertTrue($churchService->fresh()?->needs_review, 'A dry run changes nothing.');

        Event::fake();
        $this->artisan('service:withdraw-old-sync-conflict-flags', ['--apply' => true, '--report' => self::REPORT])->assertSuccessful();

        $fresh = $churchService->fresh();
        $this->assertFalse($fresh?->needs_review);
        $this->assertNull($fresh?->review_reason);
        $this->assertSame($before, $churchService->items()->orderBy('position')->pluck('id')->all());
        $this->assertSame('withdrawn', $this->report()['services'][0]['outcome']);
        Event::assertNotDispatched(ChurchServiceCanonicalListChanged::class);
    }

    #[Test]
    public function a_flagged_section_keeps_the_service_flagged_once_the_old_reason_is_withdrawn(): void
    {
        $churchService = $this->flaggedByTheOldSync($this->serviceProjectedByARun());
        ServiceSection::query()->forService($churchService)->firstOrFail()->forceFill(['needs_manual_review' => true])->saveQuietly();

        $this->artisan('service:withdraw-old-sync-conflict-flags', ['--apply' => true, '--report' => self::REPORT])->assertSuccessful();

        $fresh = $churchService->fresh();
        $this->assertTrue($fresh?->needs_review);
        $this->assertNull($fresh?->review_reason);
        $this->assertSame(['1 section flagged for review'], $this->report()['services'][0]['still_flagged_for']);
    }

    #[Test]
    public function a_pending_proposal_holds_the_service_untouched(): void
    {
        $churchService = $this->flaggedByTheOldSync($this->serviceProjectedByARun());
        $churchService->mergeProposals()->create([
            'trigger_source_record_id' => $churchService->sourceRecords()->value('id'),
            'base_canonical_revision' => $churchService->canonical_revision,
            'included_source_hashes' => [],
            'proposed_items' => [],
            'proposed_hash' => str_repeat('a', 64),
            'field_decisions' => [],
            'conflicts' => [],
            'status' => ChurchServiceProposalStatus::Pending,
        ]);

        $this->artisan('service:withdraw-old-sync-conflict-flags', ['--apply' => true, '--report' => self::REPORT])->assertSuccessful();

        $this->assertSame('held', $this->report()['services'][0]['outcome']);
        $this->assertSame(ServiceReviewRecheck::OLD_SYNC_CONFLICT_REASON, $churchService->fresh()?->review_reason);
    }

    #[Test]
    public function a_held_run_holds_the_service_untouched(): void
    {
        $churchService = $this->flaggedByTheOldSync($this->serviceProjectedByARun());
        MediaProcessingLog::query()->where('church_service_id', $churchService->id)->firstOrFail()->forceFill([
            'status' => 'failed',
            'current_step' => 'manual_review_required',
            'processing_metadata' => ['manual_review' => ['reason_code' => 'sermon_composition_unresolved']],
        ])->saveQuietly();
        $this->assertTrue(MediaProcessingLog::query()->awaitingManualSermonReview()->where('church_service_id', $churchService->id)->exists());

        $this->artisan('service:withdraw-old-sync-conflict-flags', ['--apply' => true, '--report' => self::REPORT])->assertSuccessful();

        $this->assertSame('A run on this service is held for review.', $this->report()['services'][0]['reason']);
        $this->assertTrue($churchService->fresh()?->needs_review);
    }

    #[Test]
    public function a_row_the_projection_would_remove_holds_the_service_unless_its_changes_are_accepted(): void
    {
        $churchService = $this->flaggedByTheOldSync($this->serviceProjectedByARun());
        $evidenced = $churchService->items()->orderBy('position')->firstOrFail();
        $duplicate = ChurchServiceItem::factory()->create([
            'church_service_id' => $churchService->id,
            'position' => 9,
            'type' => 'bibles',
            'title' => 'Revelation 1:12-20',
            'source' => ChurchServiceItemSource::Livestream,
            'metadata' => $evidenced->metadata,
        ]);

        $this->artisan('service:withdraw-old-sync-conflict-flags', ['--apply' => true, '--report' => self::REPORT])->assertSuccessful();

        $service = $this->report()['services'][0];
        $this->assertSame('held', $service['outcome']);
        $this->assertSame(['Revelation 1:12-20 [livestream]'], $service['removed']);
        $this->assertNotSoftDeleted($duplicate);
        $this->assertTrue($churchService->fresh()?->needs_review);

        $this->artisan('service:withdraw-old-sync-conflict-flags', [
            '--apply' => true,
            '--accept-changes-for' => (string) $churchService->id,
            '--report' => self::REPORT,
        ])->assertSuccessful();

        $this->assertSame('withdrawn', $this->report()['services'][0]['outcome']);
        $this->assertNull(ChurchServiceItem::query()->find($duplicate->id));
        $this->assertFalse($churchService->fresh()?->needs_review);
    }

    #[Test]
    public function a_stale_hash_whose_projection_would_rewrite_the_service_summary_holds_the_service(): void
    {
        $churchService = $this->flaggedByTheOldSync($this->serviceProjectedByARun());
        $churchService->forceFill(['summary' => 'A summary written by hand.', 'canonical_hash' => hash('sha256', 'older projection')])->saveQuietly();

        $this->artisan('service:withdraw-old-sync-conflict-flags', ['--apply' => true, '--report' => self::REPORT])->assertSuccessful();

        $entry = $this->report()['services'][0];
        $this->assertSame('held', $entry['outcome']);
        $this->assertSame('Re-applying the projection would change what the service shows.', $entry['reason']);
        $this->assertSame(['Service summary: "A summary written by hand." → null'], $entry['changes']);
        $this->assertSame('A summary written by hand.', $churchService->fresh()?->summary);
        $this->assertSame(ServiceReviewRecheck::OLD_SYNC_CONFLICT_REASON, $churchService->fresh()?->review_reason);
    }

    #[Test]
    public function a_manual_projection_holds_the_service_because_only_an_automatic_one_withdraws_the_reason(): void
    {
        $churchService = $this->flaggedByTheOldSync($this->serviceProjectedByARun());
        ChurchServiceSourceRecord::factory()->create([
            'church_service_id' => $churchService->id,
            'source' => ChurchServiceSource::Manual,
        ]);

        $this->artisan('service:withdraw-old-sync-conflict-flags', ['--apply' => true, '--report' => self::REPORT])->assertSuccessful();

        $entry = $this->report()['services'][0];
        $this->assertSame('held', $entry['outcome']);
        $this->assertSame('The projection is manual, and only an automatic projection withdraws this reason.', $entry['reason']);
        $this->assertSame(ServiceReviewRecheck::OLD_SYNC_CONFLICT_REASON, $churchService->fresh()?->review_reason);
    }

    #[Test]
    public function a_service_without_the_old_sync_reason_is_not_in_scope(): void
    {
        $churchService = $this->serviceProjectedByARun();
        $churchService->forceFill(['needs_review' => true, 'review_reason' => 'Service items changed after manual review.'])->saveQuietly();

        $this->artisan('service:withdraw-old-sync-conflict-flags', ['--apply' => true, '--report' => self::REPORT])->assertSuccessful();

        $this->assertSame([], $this->report()['services']);
        $this->assertSame('Service items changed after manual review.', $churchService->fresh()?->review_reason);
    }

    private function serviceProjectedByARun(): ChurchService
    {
        $log = MediaProcessingLog::factory()->livestream()->create([
            'extracted_date' => '2026-07-19',
            'extracted_service' => SermonService::Morning->value,
        ]);

        foreach ([[ServiceSectionType::Welcome, 'Welcome'], [ServiceSectionType::Sermon, 'Grace upon grace']] as $index => [$type, $title]) {
            ServiceSection::factory()->create([
                'media_processing_log_id' => $log->id,
                'church_service_item_id' => null,
                'section_type' => $type,
                'section_order' => $index + 1,
                'title' => $title,
                'confidence' => 0.9,
                'needs_manual_review' => false,
            ]);
        }

        $result = app(LivestreamChurchServiceProjectionService::class)->project($log);

        return ChurchService::query()->findOrFail($result['church_service_id']);
    }

    private function flaggedByTheOldSync(ChurchService $churchService): ChurchService
    {
        $churchService->forceFill([
            'needs_review' => true,
            'review_reason' => ServiceReviewRecheck::OLD_SYNC_CONFLICT_REASON,
        ])->saveQuietly();

        return $churchService->fresh() ?? $churchService;
    }

    /** @return array<string, mixed> */
    private function report(): array
    {
        return json_decode((string) Storage::disk('local')->get(self::REPORT), true, flags: JSON_THROW_ON_ERROR);
    }
}
