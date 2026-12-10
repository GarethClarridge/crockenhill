<?php

declare(strict_types=1);

namespace Tests\Feature\Actions;

use App\Actions\IngestChurchServiceSourceRevision;
use App\Actions\SaveChurchServiceFromAdmin;
use App\Data\ChurchServiceSourceRevision;
use App\Enums\ChurchServiceEvidenceKind;
use App\Enums\ChurchServiceItemSource;
use App\Enums\ChurchServiceSource;
use App\Enums\InboundEmailStatus;
use App\Enums\SermonService;
use App\Enums\ServiceSectionType;
use App\Events\ChurchServiceCanonicalListChanged;
use App\Models\ChurchService;
use App\Models\ChurchServiceItem;
use App\Models\InboundEmail;
use App\Models\Song;
use App\Models\User;
use App\Services\ChurchService\ChurchServiceAssertionNormalizer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\TestCase;

class SaveChurchServiceFromAdminTest extends TestCase
{
    use RefreshDatabase;

    private SaveChurchServiceFromAdmin $action;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->action = app(SaveChurchServiceFromAdmin::class);
        $this->admin = User::factory()->create(['is_admin' => true]);
    }

    #[Test]
    public function it_creates_a_new_church_service_with_items(): void
    {
        $song = Song::factory()->create([
            'title' => 'Blessed Assurance',
            'canonical_key' => 'blessed assurance',
        ]);

        $payload = [
            [
                'position' => 1,
                'type' => 'custom',
                'title' => 'Welcome',
                'source_title' => 'Welcome',
                'openlp_search_title' => null,
                'song_id' => null,
                'metadata' => ['section_type' => ServiceSectionType::Welcome->value],
            ],
            [
                'position' => 2,
                'type' => 'songs',
                'title' => 'Blessed Assurance',
                'source_title' => 'Blessed Assurance',
                'openlp_search_title' => null,
                'song_id' => $song->id,
                'metadata' => ['section_type' => ServiceSectionType::Song->value, 'linked_song_canonical_key' => 'blessed assurance'],
            ],
        ];

        $result = $this->action->execute(
            validated: ['date' => '2026-05-03', 'service' => SermonService::Morning->value],
            syncPayload: $payload,
            churchService: null,
            userId: $this->admin->id,
        );

        $this->assertInstanceOf(ChurchService::class, $result);
        $this->assertDatabaseHas('church_services', [
            'date' => '2026-05-03',
            'service' => SermonService::Morning->value,
            'source' => 'manual',
            'needs_review' => false,
        ]);

        $service = ChurchService::query()->with('items')->firstOrFail();
        $this->assertCount(2, $service->items);
        $this->assertSame($this->admin->id, $service->import_metadata['manual_edit']['saved_by_user_id'] ?? null);
        $this->assertSame(2, $service->import_metadata['manual_edit']['item_count'] ?? null);
    }

    #[Test]
    public function it_updates_an_existing_church_service(): void
    {
        $service = ChurchService::factory()->create([
            'date' => '2026-05-10',
            'service' => SermonService::Morning,
            'source' => 'openlp',
            'original_filename' => '2026-05-10 AM.osz',
            'needs_review' => true,
            'import_metadata' => ['confidence_score' => 0.9],
        ]);

        ChurchServiceItem::factory()->create([
            'church_service_id' => $service->id,
            'position' => 1,
            'type' => 'custom',
            'title' => 'Old Welcome',
            'source_title' => 'Old Welcome',
            'openlp_search_title' => null,
            'metadata' => ['section_type' => ServiceSectionType::Welcome->value],
        ]);

        $payload = [
            [
                'position' => 1,
                'type' => 'custom',
                'title' => 'New Welcome',
                'source_title' => 'New Welcome',
                'openlp_search_title' => null,
                'song_id' => null,
                'metadata' => ['section_type' => ServiceSectionType::Welcome->value],
            ],
        ];

        $result = $this->action->execute(
            validated: ['date' => '2026-05-10', 'service' => SermonService::Morning->value],
            syncPayload: $payload,
            churchService: $service,
            userId: $this->admin->id,
        );

        $this->assertSame($service->id, $result->id);
        $service->refresh();

        $this->assertSame('manual', $service->source);
        $this->assertFalse($service->needs_review);
        // Existing metadata should be merged, not overwritten
        $this->assertSame(0.9, $service->import_metadata['confidence_score'] ?? null);
        $this->assertSame($this->admin->id, $service->import_metadata['manual_edit']['saved_by_user_id'] ?? null);
        // Original filename should be preserved
        $this->assertSame('2026-05-10 AM.osz', $service->original_filename);
    }

    #[Test]
    public function it_emits_canonical_list_changed_event_when_items_change(): void
    {
        Event::fake([ChurchServiceCanonicalListChanged::class]);

        $payload = [[
            'position' => 1,
            'type' => 'custom',
            'title' => 'Welcome',
            'source_title' => 'Welcome',
            'openlp_search_title' => null,
            'song_id' => null,
            'metadata' => ['section_type' => ServiceSectionType::Welcome->value],
        ]];

        $result = $this->action->execute(
            validated: ['date' => '2026-06-01', 'service' => SermonService::Morning->value],
            syncPayload: $payload,
            churchService: null,
            userId: $this->admin->id,
        );

        Event::assertDispatched(
            ChurchServiceCanonicalListChanged::class,
            fn (ChurchServiceCanonicalListChanged $event): bool => $event->churchServiceId === $result->id
                && $event->source === 'manual'
        );
        Event::assertDispatchedTimes(ChurchServiceCanonicalListChanged::class, 1);
    }

    #[Test]
    public function it_does_not_emit_canonical_event_when_nothing_changes(): void
    {
        Event::fake([ChurchServiceCanonicalListChanged::class]);

        $service = ChurchService::factory()->create([
            'date' => '2026-06-08',
            'service' => SermonService::Morning,
            'source' => 'manual',
        ]);

        ChurchServiceItem::factory()->create([
            'church_service_id' => $service->id,
            'position' => 1,
            'type' => 'custom',
            'source' => 'manual',
            'title' => 'Welcome',
            'source_title' => 'Welcome',
            'openlp_search_title' => null,
            'metadata' => ['section_type' => ServiceSectionType::Welcome->value],
        ]);

        // Save the same item again — no change
        $payload = [[
            'position' => 1,
            'type' => 'custom',
            'title' => 'Welcome',
            'source_title' => 'Welcome',
            'openlp_search_title' => null,
            'song_id' => null,
            'metadata' => ['section_type' => ServiceSectionType::Welcome->value],
        ]];

        $this->action->execute(
            validated: ['date' => '2026-06-08', 'service' => SermonService::Morning->value],
            syncPayload: $payload,
            churchService: $service,
            userId: $this->admin->id,
        );

        Event::assertNotDispatched(ChurchServiceCanonicalListChanged::class);
    }

    #[Test]
    public function it_marks_inbound_email_as_processed_when_provided(): void
    {
        $inboundEmail = InboundEmail::factory()->create([
            'status' => InboundEmailStatus::Pending->value,
        ]);

        $payload = [[
            'position' => 1,
            'type' => 'custom',
            'title' => 'Welcome',
            'source_title' => 'Welcome',
            'openlp_search_title' => null,
            'song_id' => null,
            'metadata' => ['section_type' => ServiceSectionType::Welcome->value],
        ]];

        $churchService = $this->action->execute(
            validated: ['date' => '2026-06-15', 'service' => SermonService::Morning->value],
            syncPayload: $payload,
            churchService: null,
            userId: $this->admin->id,
            inboundEmailId: $inboundEmail->id,
        );

        $inboundEmail->refresh();
        $this->assertNotSame(InboundEmailStatus::Pending->value, $inboundEmail->status->value);

        // Finishing an email in the workbench is still a person stating the whole
        // list, so the write carries manual authority — that is what lets the save
        // delete and reorder, and what stops a later re-import redoing it.
        $this->assertSame(ChurchServiceItemSource::Manual->value, $churchService->source);
        $this->assertSame(
            [ChurchServiceItemSource::Manual],
            $churchService->items->firstOrFail()->provenanceSources(),
        );
    }

    #[Test]
    public function it_removes_an_item_the_reviewer_deleted_while_finishing_an_inbound_email(): void
    {
        $inboundEmail = InboundEmail::factory()->create([
            'status' => InboundEmailStatus::Pending->value,
        ]);

        $churchService = ChurchService::factory()->create([
            'date' => '2026-06-22',
            'service' => SermonService::Morning->value,
            'source' => ChurchServiceItemSource::Livestream->value,
        ]);

        $detectedNotices = ChurchServiceItem::factory()->livestream()->create([
            'church_service_id' => $churchService->id,
            'position' => 1,
            'type' => 'custom',
            'title' => 'Notices',
            'source_title' => 'Notices',
        ]);

        // The reviewer saw the detected notices on screen and took them off the list.
        $this->action->execute(
            validated: ['date' => '2026-06-22', 'service' => SermonService::Morning->value],
            syncPayload: [[
                'position' => 1,
                'type' => 'custom',
                'title' => 'Welcome',
                'source_title' => 'Welcome',
                'openlp_search_title' => null,
                'song_id' => null,
                'metadata' => ['section_type' => ServiceSectionType::Welcome->value],
            ]],
            churchService: $churchService,
            userId: $this->admin->id,
            inboundEmailId: $inboundEmail->id,
        );

        $this->assertNotNull($detectedNotices->refresh()->deleted_at);
    }

    #[Test]
    public function it_does_not_fail_when_inbound_email_id_does_not_exist(): void
    {
        $payload = [[
            'position' => 1,
            'type' => 'custom',
            'title' => 'Welcome',
            'source_title' => 'Welcome',
            'openlp_search_title' => null,
            'song_id' => null,
            'metadata' => ['section_type' => ServiceSectionType::Welcome->value],
        ]];

        $result = $this->action->execute(
            validated: ['date' => '2026-07-01', 'service' => SermonService::Morning->value],
            syncPayload: $payload,
            churchService: null,
            userId: $this->admin->id,
            inboundEmailId: 99999,
        );

        $this->assertInstanceOf(ChurchService::class, $result);
        $this->assertDatabaseCount('church_services', 1);
    }

    #[Test]
    public function it_records_the_complete_manual_revision_as_reviewed(): void
    {
        $service = ChurchService::factory()->create([
            'summary' => 'Reviewed summary',
            'notices' => ['Bring lunch'],
            'chapter_markers' => [['title' => 'Sermon', 'start' => 120]],
        ]);

        $saved = $this->action->execute(
            validated: ['date' => '2026-07-01', 'service' => SermonService::Morning->value],
            syncPayload: [[
                'position' => 1,
                'type' => 'custom',
                'title' => 'Welcome',
                'source_title' => 'Welcome',
                'openlp_search_title' => null,
                'song_id' => null,
                'metadata' => ['section_type' => ServiceSectionType::Welcome->value],
            ]],
            churchService: $service,
            userId: $this->admin->id,
            expectedCanonicalRevision: $service->canonical_revision,
        )->refresh();

        $manualRecord = $saved->sourceRecords()->where('source', 'manual')->latest('id')->firstOrFail();

        $this->assertSame($saved->canonical_revision, $saved->reviewed_canonical_revision);
        $this->assertEquals([
            'summary' => 'Reviewed summary',
            'notices' => ['Bring lunch'],
            'chapter_markers' => [['title' => 'Sermon', 'start' => 120]],
        ], $manualRecord->service_content);
    }

    #[Test]
    public function it_rejects_a_stale_manual_save_without_mutating_the_service(): void
    {
        $service = ChurchService::factory()->create(['canonical_revision' => 2]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('changed since you opened');

        try {
            $this->action->execute(
                validated: ['date' => '2026-07-01', 'service' => SermonService::Morning->value],
                syncPayload: [],
                churchService: $service,
                userId: $this->admin->id,
                expectedCanonicalRevision: 1,
            );
        } finally {
            $this->assertSame(2, $service->fresh()->canonical_revision);
            $this->assertDatabaseCount('church_service_source_records', 0);
        }
    }

    /**
     * Replaces the removed item sync's `test_a_manual_save_reorders_items_another_source_authored`
     * and `test_human_source_deletes_unmatched_livestream_non_song_items`. A person's save is the
     * whole list: rows a plan or a run wrote are reordered or removed to match it, and every row
     * written carries the evidence it came from.
     *
     * It deliberately contradicts `test_human_source_preserves_unmatched_livestream_songs`: the
     * sync kept a heard song the person had left out, and the projection that followed removed it
     * anyway, so the person's list already won.
     */
    #[Test]
    public function a_save_reorders_and_removes_rows_other_sources_wrote(): void
    {
        $service = ChurchService::factory()->create(['date' => '2026-07-05', 'service' => SermonService::Morning->value]);
        $this->recordPlan($service, [
            ['type' => 'songs', 'title' => 'Opening Song'],
            ['type' => 'custom', 'title' => 'Notices'],
            ['type' => 'songs', 'title' => 'Closing Song'],
        ]);

        $saved = $this->action->execute(
            validated: ['date' => '2026-07-05', 'service' => SermonService::Morning->value],
            syncPayload: [
                $this->manualItem(1, 'songs', 'Closing Song'),
                $this->manualItem(2, 'songs', 'Opening Song'),
            ],
            churchService: $service->fresh(),
            userId: $this->admin->id,
        );

        $items = $saved->items()->orderBy('position')->get();

        $this->assertSame(['Closing Song', 'Opening Song'], $items->pluck('title')->all());
        $this->assertTrue($items->every(fn (ChurchServiceItem $item): bool => $item->hasNormalizedEvidence()));
    }

    /** Replaces the removed item sync's `test_an_explicit_song_link_wins_over_the_link_an_earlier_source_authored`. */
    #[Test]
    public function a_song_the_person_chose_wins_over_the_plans_song(): void
    {
        $planned = Song::factory()->create(['title' => 'Amazing Grace', 'canonical_key' => 'amazing grace']);
        $chosen = Song::factory()->create(['title' => 'A Deliberately Different Song', 'canonical_key' => 'a deliberately different song']);
        $service = ChurchService::factory()->create(['date' => '2026-07-05', 'service' => SermonService::Morning->value]);
        $this->recordPlan($service, [['type' => 'songs', 'title' => 'Amazing Grace', 'song_id' => $planned->id]]);

        $saved = $this->action->execute(
            validated: ['date' => '2026-07-05', 'service' => SermonService::Morning->value],
            syncPayload: [[
                ...$this->manualItem(1, 'songs', 'Amazing Grace'),
                'song_id' => $chosen->id,
                'metadata' => ['linked_song_canonical_key' => 'a deliberately different song'],
            ]],
            churchService: $service->fresh(),
            userId: $this->admin->id,
        );

        $this->assertSame($chosen->id, $saved->items()->sole()->song_id);
    }

    /**
     * @param  list<array<string, mixed>>  $items
     */
    private function recordPlan(ChurchService $service, array $items): void
    {
        $items = array_map(fn (array $item, int $index): array => ['position' => $index + 1, ...$item], $items, array_keys($items));
        $assertions = app(ChurchServiceAssertionNormalizer::class)->normalize($items, ChurchServiceEvidenceKind::Planned);

        app(IngestChurchServiceSourceRevision::class)->execute($service, new ChurchServiceSourceRevision(
            source: ChurchServiceSource::OpenLp,
            sourceKey: 'plan.osz',
            inputHash: hash('sha256', json_encode($assertions, JSON_THROW_ON_ERROR)),
            assertions: $assertions,
            processingFingerprint: ['format' => 'test-plan', 'version' => 1],
        ));
    }

    /**
     * @return array{position: int, type: string, title: string, source_title: string, openlp_search_title: null, song_id: null, metadata: null}
     */
    private function manualItem(int $position, string $type, string $title): array
    {
        return [
            'position' => $position,
            'type' => $type,
            'title' => $title,
            'source_title' => $title,
            'openlp_search_title' => null,
            'song_id' => null,
            'metadata' => null,
        ];
    }
}
