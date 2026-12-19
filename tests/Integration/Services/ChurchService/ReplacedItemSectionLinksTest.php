<?php

declare(strict_types=1);

namespace Tests\Integration\Services\ChurchService;

use App\Data\ChurchServiceProjection;
use App\Enums\ChurchServiceSource;
use App\Models\ChurchService;
use App\Models\ChurchServiceItem;
use App\Models\ChurchServiceSourceRecord;
use App\Models\MediaProcessingLog;
use App\Models\ServiceSection;
use App\Services\ChurchService\ChurchServiceProjectionPersister;
use App\Services\ChurchService\ReplacedItemSectionLinks;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ReplacedItemSectionLinksTest extends TestCase
{
    use RefreshDatabase;

    private ChurchService $service;

    private MediaProcessingLog $run;

    protected function setUp(): void
    {
        parent::setUp();

        $this->service = ChurchService::factory()->create();
        $this->run = MediaProcessingLog::factory()->livestream()->completed()->create(['church_service_id' => $this->service->id]);
        ChurchServiceSourceRecord::factory()->for($this->service)->create(['source' => ChurchServiceSource::Email, 'source_key' => '<plan>', 'revision_hash' => 'email-1']);
        ChurchServiceSourceRecord::factory()->for($this->service)->create(['source' => ChurchServiceSource::Email, 'source_key' => '<plan>', 'revision_hash' => 'email-2']);
    }

    #[Test]
    public function a_section_follows_the_item_projected_from_it(): void
    {
        $section = $this->section('prayer');
        $planned = $this->item('prayer', 'Prayer', ['email-1:prayer-line']);
        $section->update(['church_service_item_id' => $planned->id]);
        $planned->delete();
        $recorded = $this->item('prayer', 'Opening prayer', [], ['livestream_service_section_id' => $section->id]);

        $this->assertSame([['section_id' => $section->id, 'run_id' => $this->run->id, 'from_item_id' => $planned->id, 'to_item_id' => $recorded->id]],
            app(ReplacedItemSectionLinks::class)->move($this->service->id, apply: false));
        $this->assertSame($planned->id, $section->fresh()->church_service_item_id, 'A preview writes nothing.');

        app(ReplacedItemSectionLinks::class)->move($this->service->id);
        $this->assertSame($recorded->id, $section->fresh()->church_service_item_id);
        $this->assertSame([], app(ReplacedItemSectionLinks::class)->move($this->service->id));
    }

    #[Test]
    public function the_backfill_command_reports_until_told_to_apply(): void
    {
        $section = $this->section('sermon');
        $planned = $this->item('sermon', 'Sermon', ['email-1:sermon-line']);
        $section->update(['church_service_item_id' => $planned->id]);
        $planned->delete();
        $joined = $this->item('sermon', 'Freedom from sin', ['email-2:sermon-line']);

        $this->artisan('service:move-section-links-off-replaced-items')->expectsOutputToContain('Would move 1 links on 1 services')->assertSuccessful();
        $this->assertSame($planned->id, $section->fresh()->church_service_item_id);

        $this->artisan('service:move-section-links-off-replaced-items', ['--apply' => true])->expectsOutputToContain('Moved 1 links')->assertSuccessful();
        $this->assertSame($joined->id, $section->fresh()->church_service_item_id);
    }

    #[Test]
    public function a_section_follows_the_one_item_that_inherited_the_deleted_items_evidence(): void
    {
        $section = $this->section('sermon');
        $planned = $this->item('sermon', 'Sermon', ['email-1:sermon-line']);
        $section->update(['church_service_item_id' => $planned->id]);
        $planned->delete();
        $joined = $this->item('sermon', 'Freedom from sin', ['email-2:sermon-line']);

        app(ReplacedItemSectionLinks::class)->move($this->service->id);

        $this->assertSame($joined->id, $section->fresh()->church_service_item_id);
    }

    #[Test]
    public function an_heir_that_stands_for_another_section_of_the_run_is_not_a_successor(): void
    {
        $opening = $this->section('prayer');
        $pastoral = $this->section('prayer');
        $planned = $this->item('prayer', 'Prayer', ['email-1:prayer-line']);
        $opening->update(['church_service_item_id' => $planned->id]);
        $planned->delete();
        $heir = $this->item('prayer', 'Pastoral prayer', ['email-2:prayer-line'], ['livestream_service_section_id' => $pastoral->id]);

        $this->assertSame([], app(ReplacedItemSectionLinks::class)->move($this->service->id));

        $heir->update(['livestream_service_section_id' => null]);
        $pastoral->update(['church_service_item_id' => $heir->id]);
        $this->assertSame([], app(ReplacedItemSectionLinks::class)->move($this->service->id), 'Nor one another section already links to.');
    }

    #[Test]
    public function a_link_stays_put_when_the_successor_is_ambiguous_or_of_another_type(): void
    {
        $section = $this->section('sermon');
        $planned = $this->item('sermon', 'Sermon', ['email-1:sermon-line']);
        $section->update(['church_service_item_id' => $planned->id]);
        $planned->delete();
        $first = $this->item('sermon', 'Part one', ['email-2:sermon-line']);
        $this->item('sermon', 'Part two', ['email-2:sermon-line']);
        $this->assertSame([], app(ReplacedItemSectionLinks::class)->move($this->service->id), 'Two heirs.');

        ChurchServiceItem::query()->whereKeyNot($first->id)->where('title', 'Part two')->forceDelete();
        $first->update(['section_type' => 'short_talk']);
        $this->assertSame([], app(ReplacedItemSectionLinks::class)->move($this->service->id), 'Another type.');

        $first->update(['section_type' => 'sermon', 'metadata' => ['source_assertion_hashes' => ['missing-revision:sermon-line']]]);
        $this->assertSame([], app(ReplacedItemSectionLinks::class)->move($this->service->id), 'Unreadable evidence.');
    }

    #[Test]
    public function applying_a_projection_moves_links_off_the_rows_it_deletes(): void
    {
        $section = $this->section('sermon');
        $planned = $this->item('sermon', 'Sermon', ['email-1:sermon-line'], ['canonical_identity' => 'planned-sermon']);
        $section->update(['church_service_item_id' => $planned->id]);

        app(ChurchServiceProjectionPersister::class)->apply($this->service, new ChurchServiceProjection(
            policyFingerprint: ['version' => 1],
            items: [[
                'canonical_identity' => 'recorded-sermon', 'position' => 1, 'type' => 'custom', 'section_type' => 'sermon',
                'title' => 'Freedom from sin', 'source_title' => null, 'song_id' => null, 'openlp_search_title' => null,
                'livestream_processing_id' => $this->run->processing_id, 'livestream_service_section_id' => $section->id,
                'metadata' => ['source_assertion_hashes' => ['email-2:sermon-line'], 'source_assertion_sources' => ['email']],
            ]],
            serviceContent: ['summary' => null, 'notices' => null, 'chapter_markers' => null],
            sourceSummary: 'email',
            hash: 'projection-2',
        ), dispatchEvents: false);

        $this->assertTrue($planned->fresh()->trashed());
        $recorded = ChurchServiceItem::query()->where('canonical_identity', 'recorded-sermon')->sole();
        $this->assertSame($recorded->id, $section->fresh()->church_service_item_id);
    }

    private function section(string $type): ServiceSection
    {
        return ServiceSection::factory()->create([
            'media_processing_log_id' => $this->run->id,
            'section_type' => $type,
            'section_order' => ServiceSection::query()->where('media_processing_log_id', $this->run->id)->count() + 1,
        ]);
    }

    /**
     * @param  list<string>  $hashes
     * @param  array<string, mixed>  $attributes
     */
    private function item(string $type, string $title, array $hashes, array $attributes = []): ChurchServiceItem
    {
        return ChurchServiceItem::factory()->for($this->service)->create([
            'section_type' => $type,
            'title' => $title,
            'metadata' => ['source_assertion_hashes' => $hashes, 'source_assertion_sources' => ['email']],
            ...$attributes,
        ]);
    }
}
