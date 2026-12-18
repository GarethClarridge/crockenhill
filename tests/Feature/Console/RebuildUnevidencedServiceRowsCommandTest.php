<?php

declare(strict_types=1);

namespace Tests\Feature\Console;

use App\Enums\ChurchServiceItemSource;
use App\Enums\ChurchServiceProposalStatus;
use App\Enums\SermonService;
use App\Enums\ServiceSectionType;
use App\Events\ChurchServiceCanonicalListChanged;
use App\Models\ChurchService;
use App\Models\ChurchServiceItem;
use App\Models\MediaProcessingLog;
use App\Models\ServiceSection;
use App\Models\Song;
use App\Services\ChurchService\LivestreamChurchServiceProjectionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class RebuildUnevidencedServiceRowsCommandTest extends TestCase
{
    use RefreshDatabase;

    private const string REPORT = 'private/service-review/test-rebuild.json';

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
    }

    #[Test]
    public function rows_the_sync_stripped_get_their_evidence_back_and_keep_their_ids(): void
    {
        $churchService = $this->serviceProjectedByARun();
        $this->stripEvidence($churchService);
        $before = $churchService->items()->orderBy('position')->pluck('id')->all();

        $this->artisan('service:rebuild-unevidenced-rows', ['--report' => self::REPORT])->assertSuccessful();

        $this->assertSame('rebuildable', $this->report()['services'][0]['outcome']);
        $this->assertFalse($churchService->items()->get()->every(fn (ChurchServiceItem $item): bool => $item->hasNormalizedEvidence()), 'A dry run changes nothing.');

        Event::fake();
        $this->artisan('service:rebuild-unevidenced-rows', ['--apply' => true, '--report' => self::REPORT])->assertSuccessful();

        $items = $churchService->items()->orderBy('position')->get();
        $this->assertSame($before, $items->pluck('id')->all());
        $this->assertTrue($items->every(fn (ChurchServiceItem $item): bool => $item->hasNormalizedEvidence()));
        Event::assertNotDispatched(ChurchServiceCanonicalListChanged::class);
        $this->assertSame(
            $items->pluck('id')->sort()->values()->all(),
            ServiceSection::query()->whereNotNull('church_service_item_id')->pluck('church_service_item_id')->sort()->values()->all(),
        );
    }

    #[Test]
    public function a_row_no_source_accounts_for_holds_the_service_untouched(): void
    {
        $churchService = $this->serviceProjectedByARun();
        $this->stripEvidence($churchService);
        $legacy = ChurchServiceItem::factory()->create([
            'church_service_id' => $churchService->id,
            'position' => 9,
            'type' => 'custom',
            'title' => 'Report from Men’s Event',
            'source' => ChurchServiceItemSource::Email,
        ]);

        $this->artisan('service:rebuild-unevidenced-rows', ['--apply' => true, '--report' => self::REPORT])->assertSuccessful();

        $service = $this->report()['services'][0];
        $this->assertSame('held', $service['outcome']);
        $this->assertSame(['Report from Men’s Event [email]'], $service['unexplained']);
        $this->assertNotSoftDeleted($legacy);
        $this->assertFalse($legacy->fresh()?->hasNormalizedEvidence());
    }

    /**
     * Service 1110's "Rejoice": the removed sync wrote a song match made after the run's last
     * projection straight onto the row, so the stored evidence has no song. Rebuilding from it
     * would drop the link, so the service waits for its run to be projected again.
     */
    #[Test]
    public function a_rebuild_that_would_change_a_row_holds_the_service(): void
    {
        $churchService = $this->serviceProjectedByARun();
        $this->stripEvidence($churchService);
        $song = Song::factory()->create(['title' => 'Grace upon grace']);
        $sermon = $churchService->items()->where('title', 'Grace upon grace')->sole();
        $sermon->forceFill(['song_id' => $song->id])->saveQuietly();

        $this->artisan('service:rebuild-unevidenced-rows', ['--apply' => true, '--report' => self::REPORT])->assertSuccessful();

        $service = $this->report()['services'][0];
        $this->assertSame('held', $service['outcome']);
        $this->assertSame(['Grace upon grace [livestream] song_id: '.$song->id.' → null'], $service['changes']);
        $this->assertSame($song->id, $sermon->fresh()?->song_id);
        $this->assertFalse($sermon->fresh()?->hasNormalizedEvidence());
    }

    #[Test]
    public function a_pending_proposal_holds_the_service(): void
    {
        $churchService = $this->serviceProjectedByARun();
        $this->stripEvidence($churchService);
        $churchService->mergeProposals()->create([
            'trigger_source_record_id' => $churchService->sourceRecords()->value('id'),
            'base_canonical_revision' => $churchService->fresh()?->canonical_revision,
            'included_source_hashes' => [],
            'proposed_items' => [],
            'proposed_hash' => str_repeat('a', 64),
            'field_decisions' => [],
            'conflicts' => [],
            'status' => ChurchServiceProposalStatus::Pending,
        ]);

        $this->artisan('service:rebuild-unevidenced-rows', ['--apply' => true, '--report' => self::REPORT])->assertSuccessful();

        $this->assertSame('held', $this->report()['services'][0]['outcome']);
        $this->assertFalse($churchService->items()->get()->every(fn (ChurchServiceItem $item): bool => $item->hasNormalizedEvidence()));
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

    /** What the removed item sync left behind: the run's rows with their evidence dropped. */
    private function stripEvidence(ChurchService $churchService): void
    {
        foreach ($churchService->items()->get() as $item) {
            $metadata = $item->metadata ?? [];
            unset($metadata['source_assertion_hashes'], $metadata['source_assertion_sources']);
            $item->forceFill(['metadata' => $metadata])->saveQuietly();
        }
    }

    /** @return array<string, mixed> */
    private function report(): array
    {
        return json_decode((string) Storage::disk('local')->get(self::REPORT), true, flags: JSON_THROW_ON_ERROR);
    }
}
