<?php

declare(strict_types=1);

namespace Tests\Feature\Livewire\Admin\ChurchServices;

use App\Enums\InboundEmailStatus;
use App\Enums\SermonService;
use App\Enums\ServiceSectionType;
use App\Events\ChurchServiceCanonicalListChanged;
use App\Livewire\Admin\ChurchServices\ManageChurchService;
use App\Models\ChurchService;
use App\Models\ChurchServiceItem;
use App\Models\InboundEmail;
use App\Models\Song;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use Tests\Traits\BuildsTestScenarios;
use Tests\Traits\WithInboundEmailTestHelpers;

class ManageChurchServiceTest extends TestCase
{
    use BuildsTestScenarios;
    use RefreshDatabase;
    use WithInboundEmailTestHelpers;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = $this->createVerifiedAdmin();
    }

    #[Test]
    public function admin_can_create_a_manual_service_with_mixed_item_types(): void
    {
        $this->actingAs($this->admin);

        $song = Song::factory()->create([
            'title' => 'Blessed Assurance',
            'canonical_key' => 'blessed assurance',
        ]);

        $component = Livewire::test(ManageChurchService::class)
            ->set('form.date', '2026-05-03')
            ->set('form.service', SermonService::Morning->value)
            ->set('form.items.0.section_type', ServiceSectionType::Welcome->value)
            ->set('form.items.0.title', 'Welcome and Call to Worship')
            ->call('addItem')
            ->set('form.items.1.section_type', ServiceSectionType::Song->value)
            ->set('form.items.1.title', 'Blessed')
            ->assertSee('Blessed Assurance')
            ->call('selectSong', 1, $song->id)
            ->call('addItem')
            ->set('form.items.2.section_type', ServiceSectionType::BibleReading->value)
            ->set('form.items.2.title', 'John 3:16-21')
            ->call('save');

        $service = ChurchService::query()
            ->with(['items' => fn ($query) => $query->orderBy('position')->orderBy('id')])
            ->firstOrFail();

        $component->assertRedirect(route('admin.services.show', $service));

        $this->assertSame('manual', $service->source);
        $this->assertFalse($service->needs_review);
        $this->assertSame($this->admin->id, $service->import_metadata['manual_edit']['saved_by_user_id'] ?? null);
        $this->assertSame(3, $service->import_metadata['manual_edit']['item_count'] ?? null);

        $this->assertCount(3, $service->items);
        $this->assertSame('custom', $service->items[0]->type);
        $this->assertSame(ServiceSectionType::Welcome, $service->items[0]->section_type);
        $this->assertArrayNotHasKey('section_type', $service->items[0]->metadata ?? []);
        $this->assertSame('songs', $service->items[1]->type);
        $this->assertSame($song->id, $service->items[1]->song_id);
        $this->assertSame('blessed assurance', $service->items[1]->metadata['linked_song_canonical_key'] ?? null);
        $this->assertSame('bibles', $service->items[2]->type);
        $this->assertSame(ServiceSectionType::BibleReading, $service->items[2]->section_type);
        $this->assertArrayNotHasKey('section_type', $service->items[2]->metadata ?? []);
    }

    #[Test]
    public function manual_service_items_are_managed_inside_the_form_object(): void
    {
        $this->actingAs($this->admin);

        Livewire::test(ManageChurchService::class)
            ->assertSet('form.items.0.section_type', ServiceSectionType::Song->value)
            ->call('addItem')
            ->set('form.items.1.section_type', ServiceSectionType::Welcome->value)
            ->set('form.items.1.title', 'Welcome')
            ->call('removeItem', 0)
            ->assertSet('form.items.0.section_type', ServiceSectionType::Welcome->value)
            ->assertSet('form.items.0.title', 'Welcome');

        $this->assertFalse((new \ReflectionClass(ManageChurchService::class))->hasProperty('items'));
    }

    #[Test]
    public function the_create_form_prefills_date_and_service_from_query_params(): void
    {
        $this->actingAs($this->admin);

        // Orphan inbox groups link here with their resolved date/slot so the
        // missing Sunday can be created and the workbench takes over.
        Livewire::withQueryParams(['date' => '2026-06-07', 'service' => 'morning'])
            ->test(ManageChurchService::class)
            ->assertSet('form.date', '2026-06-07')
            ->assertSet('form.service', SermonService::Morning->value);

        Livewire::withQueryParams(['date' => 'not-a-date', 'service' => 'bogus'])
            ->test(ManageChurchService::class)
            ->assertSet('form.date', '')
            ->assertSet('form.service', '');
    }

    #[Test]
    public function manual_save_emits_one_canonical_list_changed_event(): void
    {
        Event::fake([ChurchServiceCanonicalListChanged::class]);
        $this->actingAs($this->admin);

        Livewire::test(ManageChurchService::class)
            ->set('form.date', '2026-05-03')
            ->set('form.service', SermonService::Morning->value)
            ->set('form.items.0.section_type', ServiceSectionType::Welcome->value)
            ->set('form.items.0.title', 'Welcome and Call to Worship')
            ->call('save');

        $service = ChurchService::query()->firstOrFail();

        Event::assertDispatched(
            ChurchServiceCanonicalListChanged::class,
            fn (ChurchServiceCanonicalListChanged $event): bool => $event->churchServiceId === $service->id
                && $event->source === 'manual'
                && count($event->changes) > 0
        );
        Event::assertDispatchedTimes(ChurchServiceCanonicalListChanged::class, 1);
    }

    #[Test]
    public function manual_service_form_shows_song_autocomplete_matches_and_selects_them(): void
    {
        $this->actingAs($this->admin);

        $song = Song::factory()->create([
            'title' => 'Living Hope',
            'canonical_key' => 'living hope@',
        ]);

        Livewire::test(ManageChurchService::class)
            ->set('form.items.0.section_type', ServiceSectionType::Song->value)
            ->set('form.items.0.title', 'Living')
            ->assertSee('Living Hope')
            ->call('selectSong', 0, $song->id)
            ->assertSet('form.items.0.song_id', $song->id)
            ->assertSet('form.items.0.title', 'Living Hope');
    }

    #[Test]
    public function manual_service_form_suggests_songs_a_substring_search_cannot_reach(): void
    {
        $this->actingAs($this->admin);

        $numbered = Song::factory()->create([
            'title' => 'Sing to God',
            'canonical_key' => 'sing to god',
            'praise_number' => '98',
        ]);

        Livewire::test(ManageChurchService::class)
            ->set('form.items.0.section_type', ServiceSectionType::Song->value)
            ->set('form.items.0.title', '98 Sing to God')
            ->assertSee('Sing to God')
            ->call('selectSong', 0, $numbered->id)
            ->assertSet('form.items.0.song_id', $numbered->id);
    }

    #[Test]
    public function manual_service_form_leads_the_suggestions_with_the_resolved_song(): void
    {
        $this->actingAs($this->admin);

        $resolved = Song::factory()->create([
            'title' => 'Restore O Lord',
            'canonical_key' => 'restore o lord',
        ]);

        // Sorts before the resolved title alphabetically, so it would head a plain LIKE list.
        Song::factory()->create([
            'title' => 'Before you restore O Lord we wait',
            'canonical_key' => 'before you restore o lord we wait',
        ]);

        $suggestions = Livewire::test(ManageChurchService::class)
            ->set('form.items.0.section_type', ServiceSectionType::Song->value)
            ->set('form.items.0.title', 'NIP ‘Restore O Lord’')
            ->viewData('songSuggestions');

        $this->assertSame($resolved->id, $suggestions[0][0]['id']);
    }

    #[Test]
    public function confirming_a_song_titles_the_item_from_the_catalogue_and_keeps_the_typed_line(): void
    {
        $this->actingAs($this->admin);

        $song = Song::factory()->create([
            'title' => 'Living Hope',
            'canonical_key' => 'living hope',
        ]);

        Livewire::test(ManageChurchService::class)
            ->set('form.items.0.section_type', ServiceSectionType::Song->value)
            ->set('form.items.0.title', 'NIP ‘Living Hope’')
            ->call('selectSong', 0, $song->id)
            ->assertSet('form.items.0.title', 'Living Hope')
            // The line that was replaced becomes the item's provenance rather than being lost.
            ->assertSet('form.items.0.source_title', 'NIP ‘Living Hope’')
            ->assertSee('From the order of service')
            // The title field now names the song, so the panel confirms the link
            // instead of repeating the title back.
            ->assertSee('Linked to the song catalogue.')
            ->assertDontSee('Linked song: Living Hope');
    }

    #[Test]
    public function manual_service_form_escapes_like_wildcards_in_song_autocomplete(): void
    {
        $this->actingAs($this->admin);

        Song::factory()->create([
            'title' => 'Living Hope',
            'canonical_key' => 'living hope@',
        ]);

        Livewire::test(ManageChurchService::class)
            ->set('form.items.0.section_type', ServiceSectionType::Song->value)
            ->set('form.items.0.title', '%%')
            ->assertDontSee('Living Hope');
    }

    #[Test]
    public function manual_service_form_rejects_duplicate_date_and_service_pairs(): void
    {
        $this->actingAs($this->admin);

        ChurchService::factory()->create([
            'date' => '2026-05-17',
            'service' => SermonService::Morning,
        ]);

        Livewire::test(ManageChurchService::class)
            ->set('form.date', '2026-05-17')
            ->set('form.service', SermonService::Morning->value)
            ->set('form.items.0.section_type', ServiceSectionType::Welcome->value)
            ->set('form.items.0.title', 'Welcome')
            ->call('save')
            ->assertHasErrors(['form.date' => ['unique']]);
    }

    #[Test]
    public function manage_service_form_has_removal_confirmation(): void
    {
        $this->actingAs($this->admin);

        Livewire::test(ManageChurchService::class)
            ->assertSeeHtml('wire:confirm="Remove this service item?"')
            ->call('addItem')
            ->assertCount('form.items', 2)
            ->call('removeItem', 1)
            ->assertCount('form.items', 1);
    }

    // Migrated from AdminInboundEmailReviewTest (P5) — the standalone email
    // review page is retired; this pins the ManageChurchService prefill path
    // used by the inbox's "Edit & approve" action.
    #[Test]
    public function manual_service_form_prefills_from_an_inbound_email_and_marks_it_processed_on_save(): void
    {
        $this->actingAs($this->admin);

        $email = InboundEmail::factory()->create([
            'status' => InboundEmailStatus::Pending->value,
            'processing_metadata' => $this->processingMetadata(
                resolvedDate: '2026-07-06',
                resolvedService: SermonService::Morning->value,
                items: [
                    ['type' => 'custom', 'title' => 'Welcome', 'metadata' => ['email_type' => 'welcome']],
                    ['type' => 'custom', 'title' => 'Opening Prayer', 'metadata' => ['email_type' => 'prayer']],
                ],
            ),
        ]);

        $component = Livewire::test(ManageChurchService::class, ['inboundEmailId' => $email->id])
            ->assertSet('form.date', '2026-07-06')
            ->assertSet('form.service', SermonService::Morning->value)
            ->assertSet('form.items.0.title', 'Welcome')
            ->assertSet('form.items.1.title', 'Opening Prayer')
            ->call('save');

        $service = ChurchService::query()
            ->where('date', '2026-07-06')
            ->where('service', SermonService::Morning->value)
            ->sole();

        $component->assertRedirect(route('admin.services.show', $service));

        // The plan came from the email; this list was stated by the person who
        // reviewed it, and a later re-import of the same email must not redo it.
        $this->assertSame('manual', $service->source);

        $email->refresh();
        $this->assertSame(InboundEmailStatus::Processed, $email->status);
        $this->assertSame('manual_edit', $email->processing_metadata['review']['mode'] ?? null);
        $this->assertSame($service->id, $email->processing_metadata['imported_church_service_id'] ?? null);
    }

    #[Test]
    public function an_inferred_prefilled_song_link_is_not_saved_as_a_confirmed_link(): void
    {
        $this->actingAs($this->admin);

        $song = Song::factory()->create([
            'title' => 'How Deep the Fathers Love For Us',
            'canonical_key' => 'how deep the fathers love for us',
        ]);
        $email = InboundEmail::factory()->create([
            'status' => InboundEmailStatus::Pending->value,
            'processing_metadata' => $this->processingMetadata(
                resolvedDate: '2026-07-12',
                resolvedService: SermonService::Morning->value,
                items: [
                    ['type' => 'songs', 'title' => 'How Deep the Fathers Love', 'source_title' => 'How Deep the Fathers Love'],
                ],
            ),
        ]);

        Livewire::test(ManageChurchService::class, ['inboundEmailId' => $email->id])
            ->assertSet('form.items.0.song_id', $song->id)
            ->assertSet('form.items.0.inferred_song_link', true)
            ->assertSee('Suggested from the catalogue — confirm.')
            ->call('save');

        $item = ChurchServiceItem::query()
            ->whereRelation('churchService', 'date', '2026-07-12')
            ->sole();

        $this->assertSame($song->id, $item->song_id);
        $this->assertArrayNotHasKey('linked_song_canonical_key', $item->metadata ?? []);
    }

    #[Test]
    public function editing_or_confirming_an_inferred_song_link_clears_the_suggestion(): void
    {
        $this->actingAs($this->admin);

        $song = Song::factory()->create([
            'title' => 'How Deep the Fathers Love For Us',
            'canonical_key' => 'how deep the fathers love for us',
        ]);
        $email = InboundEmail::factory()->create([
            'processing_metadata' => $this->processingMetadata(
                resolvedDate: '2026-07-19',
                resolvedService: SermonService::Morning->value,
                items: [
                    ['type' => 'songs', 'title' => 'How Deep the Fathers Love', 'source_title' => 'How Deep the Fathers Love'],
                ],
            ),
        ]);

        Livewire::test(ManageChurchService::class, ['inboundEmailId' => $email->id])
            ->call('selectSong', 0, $song->id)
            ->assertSet('form.items.0.inferred_song_link', false);

        Livewire::test(ManageChurchService::class, ['inboundEmailId' => $email->id])
            ->set('form.items.0.title', 'A corrected song title')
            ->assertSet('form.items.0.inferred_song_link', false)
            ->assertSet('form.items.0.song_id', null);
    }

    #[Test]
    public function saving_a_reviewed_plan_keeps_the_email_line_behind_an_edited_title(): void
    {
        $this->actingAs($this->admin);

        $email = InboundEmail::factory()->create([
            'status' => InboundEmailStatus::Pending->value,
            'processing_metadata' => $this->processingMetadata(
                resolvedDate: '2026-07-12',
                resolvedService: SermonService::Morning->value,
                items: [
                    [
                        'type' => 'custom',
                        'title' => 'Notices',
                        'source_title' => 'Notices (see above)',
                        'metadata' => ['email_type' => 'notices'],
                    ],
                ],
            ),
        ]);

        Livewire::test(ManageChurchService::class, ['inboundEmailId' => $email->id])
            ->assertSet('form.items.0.title', 'Notices')
            ->assertSet('form.items.0.source_title', 'Notices (see above)')
            ->set('form.items.0.title', 'Notices and welcome')
            ->call('save');

        $item = ChurchServiceItem::query()
            ->whereRelation('churchService', 'date', '2026-07-12')
            ->sole();

        $this->assertSame('Notices and welcome', $item->title);
        // The raw line is provenance, not a copy of the title: retitling an item must not
        // erase the text the projector matches an OpenLP export against.
        $this->assertSame('Notices (see above)', $item->source_title);
    }

    #[Test]
    public function saving_a_reading_records_the_passage_named_on_screen(): void
    {
        $this->actingAs($this->admin);

        $email = InboundEmail::factory()->create([
            'status' => InboundEmailStatus::Pending->value,
            'processing_metadata' => $this->processingMetadata(
                resolvedDate: '2026-07-12',
                resolvedService: SermonService::Morning->value,
                items: [
                    [
                        'type' => 'bibles',
                        'title' => 'Bible Reading: Joshua 5:13-6:27',
                        'source_title' => 'Bible Reading: Joshua 5:13-6:27',
                        'metadata' => null,
                    ],
                ],
            ),
        ]);

        Livewire::test(ManageChurchService::class, ['inboundEmailId' => $email->id])
            ->assertSet('form.items.0.title', 'Joshua 5:13-6:27')
            // The reviewer corrects the passage, so the recorded reference must follow the
            // screen rather than the parse it was prefilled from.
            ->set('form.items.0.title', 'Joshua 6:1-20')
            ->call('save');

        $item = ChurchServiceItem::query()
            ->whereRelation('churchService', 'date', '2026-07-12')
            ->sole();

        $this->assertSame('Joshua 6:1-20', $item->title);
        $this->assertSame('Joshua 6:1-20', $item->metadata['reading_reference'] ?? null);
    }

    #[Test]
    public function a_hand_added_item_stands_as_its_own_provenance(): void
    {
        $this->actingAs($this->admin);

        Livewire::test(ManageChurchService::class)
            ->set('form.date', '2026-07-19')
            ->set('form.service', SermonService::Morning->value)
            ->set('form.items.0.section_type', ServiceSectionType::Prayer->value)
            ->set('form.items.0.title', 'Closing prayer')
            ->call('save');

        $item = ChurchServiceItem::query()
            ->whereRelation('churchService', 'date', '2026-07-19')
            ->sole();

        // There is no external line to hold, so the title is the best provenance available —
        // which is what source_title held for every manual save before it was split out.
        $this->assertSame('Closing prayer', $item->title);
        $this->assertSame('Closing prayer', $item->source_title);
    }
}
