<?php

declare(strict_types=1);

namespace Tests\Feature\Livewire\Sermons;

use App\Enums\TalkType;
use App\Livewire\Sermons\BrowseSermons;
use App\Models\Preacher;
use App\Models\Sermon;
use App\Models\SermonScriptureFilter;
use App\Models\User;
use App\Services\Scripture\SermonScriptureFilterIndexService;
use Dom\HTMLDocument;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\ReadsDocumentHead;
use Tests\TestCase;

class BrowseSermonsTest extends TestCase
{
    use ReadsDocumentHead;
    use RefreshDatabase;

    private SermonScriptureFilterIndexService $indexService;

    protected function setUp(): void
    {
        parent::setUp();

        SermonScriptureFilter::query()->delete();
        Sermon::query()->delete();
        Preacher::query()->delete();

        $this->indexService = app(SermonScriptureFilterIndexService::class);
    }

    #[Test]
    public function no_filters_show_flat_paginated_browse_results(): void
    {
        Sermon::factory()->create([
            'title' => 'April Sermon',
            'date' => '2026-04-13',
        ]);
        Sermon::factory()->create([
            'title' => 'March Sermon',
            'date' => '2026-03-30',
        ]);

        Livewire::test(BrowseSermons::class)
            ->assertSee('Filter sermons')
            ->assertSee('Showing')
            ->assertSee('2')
            ->assertSee('sermons')
            ->assertSee('April Sermon')
            ->assertSee('March Sermon')
            ->assertSee('13 April 2026')
            ->assertSee('30 March 2026')
            ->assertDontSee('Monday 13th April');
    }

    #[Test]
    public function results_count_updates_with_pagination(): void
    {
        Sermon::factory()->count(25)->create();

        Livewire::test(BrowseSermons::class)
            ->assertSee('Showing')
            ->assertSee('1')
            ->assertSee('24')
            ->assertSee('25')
            ->assertSee('sermons')
            ->call('gotoPage', 2)
            ->assertSee('Showing')
            ->assertSee('25')
            ->assertSee('of')
            ->assertSee('25')
            ->assertSee('sermons');
    }

    #[Test]
    public function pagination_change_dispatches_metadata_update_event(): void
    {
        Sermon::factory()->count(25)->create();

        Livewire::test(BrowseSermons::class)
            ->call('gotoPage', 2)
            ->assertDispatched('document-head-updated');
    }

    #[Test]
    public function every_change_sends_the_head_a_fresh_visit_would_get(): void
    {
        $this->actingAs(User::factory()->create());
        $preacher = Preacher::factory()->create(['name' => 'Peter O\'Test']);
        Sermon::factory()->count(25)->create(['preacher_id' => $preacher->id, 'series' => 'Law & "Grace"']);
        Sermon::factory()->create(['content_type' => TalkType::ChildrensTalk]);
        $filtered = ['preacher' => $preacher->id, 'series' => 'Law & "Grace"'];

        $component = Livewire::test(BrowseSermons::class);
        $steps = [
            'series' => [fn () => $component->set('seriesFilter', 'Law & "Grace"'), ['series' => 'Law & "Grace"']],
            'preacher' => [fn () => $component->set('preacherFilter', $preacher->id), $filtered],
            'next page' => [fn () => $component->call('gotoPage', 2), [...$filtered, 'page' => 2]],
            // The browser's Back and Forward buttons write the page straight into the paginator.
            'back' => [fn () => $component->set('paginators.page', 1), $filtered],
            'forward' => [fn () => $component->set('paginators.page', '2'), [...$filtered, 'page' => 2]],
            'back again' => [fn () => $component->set('paginators.page', '1'), $filtered],
            'search' => [fn () => $component->set('q', ' law  grace '), [...$filtered, 'q' => 'law grace']],
            'search removed' => [fn () => $component->call('removeFilter', 'q'), $filtered],
            'one filter removed' => [fn () => $component->call('removeFilter', 'series'), ['preacher' => $preacher->id]],
            'two changes at once' => [fn () => $component->set(['preacherFilter' => null, 'seriesFilter' => 'Law & "Grace"']), ['series' => 'Law & "Grace"']],
            'cleared' => [fn () => $component->call('clearFilters'), []],
            'members-only type' => [fn () => $component->call('selectType', 'childrens_talk'), ['type' => 'childrens_talk']],
        ];

        foreach ($steps as $step => [$change, $query]) {
            $change();
            $this->assertSame(
                [$this->documentHead((string) $this->get(route('sermons.index', $query))->getContent())],
                $this->sentHeads($component),
                "After: {$step}",
            );
        }

        $this->assertSame('noindex', $this->sentHeads($component)[0]['robots']);
    }

    #[Test]
    public function seo_title_includes_page_number_on_paginated_pages(): void
    {
        Sermon::factory()->count(25)->create();

        $component = Livewire::test(BrowseSermons::class)
            ->call('gotoPage', 2);

        $this->assertStringContainsString('Page 2', $component->get('seoTitle'));
    }

    #[Test]
    public function book_filter_returns_matching_sermons(): void
    {
        $john = $this->createIndexedSermon([
            'title' => 'John Sermon',
            'reference' => 'John 3:16',
        ]);
        $romans = $this->createIndexedSermon([
            'title' => 'Romans Sermon',
            'reference' => 'Romans 8:1-4',
        ]);

        Livewire::test(BrowseSermons::class)
            ->set('bookFilter', 'John')
            ->assertSee('John Sermon')
            ->assertDontSee('Romans Sermon');
    }

    #[Test]
    public function book_and_chapter_filter_returns_matching_sermons(): void
    {
        $this->createIndexedSermon([
            'title' => 'John 3 Sermon',
            'reference' => 'John 3:16',
        ]);
        $this->createIndexedSermon([
            'title' => 'John 4 Sermon',
            'reference' => 'John 4:1-8',
        ]);

        Livewire::test(BrowseSermons::class)
            ->set('bookFilter', 'John')
            ->set('chapterFilter', 3)
            ->assertSee('John 3 Sermon')
            ->assertDontSee('John 4 Sermon');
    }

    #[Test]
    public function preacher_and_series_filters_return_matching_sermons(): void
    {
        $preacher = Preacher::factory()->create(['name' => 'Peter Test', 'slug' => 'peter-test']);
        $this->createIndexedSermon([
            'title' => 'Matching Sermon',
            'reference' => 'Acts 2:1-4',
            'preacher_id' => $preacher->id,
            'preacher' => $preacher->name,
            'series' => 'Acts Series',
        ]);
        $this->createIndexedSermon([
            'title' => 'Different Series Sermon',
            'reference' => 'Acts 3:1-6',
            'preacher_id' => $preacher->id,
            'preacher' => $preacher->name,
            'series' => 'Different Series',
        ]);

        Livewire::test(BrowseSermons::class)
            ->set('preacherFilter', $preacher->id)
            ->set('seriesFilter', 'Acts Series')
            ->assertSee('Matching Sermon')
            ->assertDontSee('Different Series Sermon');
    }

    #[Test]
    public function active_filters_are_summarised_in_the_filter_bar(): void
    {
        $preacher = Preacher::factory()->create(['name' => 'Peter Test', 'slug' => 'peter-test-summary']);
        $this->createIndexedSermon([
            'title' => 'Summary Sermon',
            'reference' => 'Acts 2:1-4',
            'preacher_id' => $preacher->id,
            'preacher' => $preacher->name,
            'series' => 'Acts Series',
        ]);

        Livewire::test(BrowseSermons::class)
            ->set('bookFilter', 'Acts')
            ->set('chapterFilter', 2)
            ->set('preacherFilter', $preacher->id)
            ->set('seriesFilter', 'Acts Series')
            ->assertSee('Filtered by')
            ->assertSee('Acts 2')
            ->assertSee('Peter Test')
            ->assertSee('Acts Series');
    }

    #[Test]
    public function combined_filters_return_their_intersection(): void
    {
        $preacher = Preacher::factory()->create(['name' => 'Paul Test', 'slug' => 'paul-test']);

        $this->createIndexedSermon([
            'title' => 'Intersection Sermon',
            'reference' => 'Romans 8:1-4',
            'preacher_id' => $preacher->id,
            'preacher' => $preacher->name,
            'series' => 'Romans Series',
        ]);
        $this->createIndexedSermon([
            'title' => 'Wrong Chapter Sermon',
            'reference' => 'Romans 12:1-2',
            'preacher_id' => $preacher->id,
            'preacher' => $preacher->name,
            'series' => 'Romans Series',
        ]);
        $this->createIndexedSermon([
            'title' => 'Wrong Preacher Sermon',
            'reference' => 'Romans 8:5-8',
            'series' => 'Romans Series',
        ]);

        Livewire::test(BrowseSermons::class)
            ->set('bookFilter', 'Romans')
            ->set('chapterFilter', 8)
            ->set('preacherFilter', $preacher->id)
            ->set('seriesFilter', 'Romans Series')
            ->assertSee('Intersection Sermon')
            ->assertDontSee('Wrong Chapter Sermon')
            ->assertDontSee('Wrong Preacher Sermon');
    }

    #[Test]
    public function changing_book_resets_the_chapter_filter(): void
    {
        Livewire::test(BrowseSermons::class)
            ->set('bookFilter', 'John')
            ->set('chapterFilter', 3)
            ->set('bookFilter', 'Romans')
            ->assertSet('chapterFilter', null);
    }

    #[Test]
    public function clear_filters_resets_everything_and_returns_to_flat_archive_mode(): void
    {
        $preacher = Preacher::factory()->create(['name' => 'Clear Test', 'slug' => 'clear-test']);
        $this->createIndexedSermon([
            'title' => 'Archive Sermon',
            'reference' => 'John 3:16',
            'preacher_id' => $preacher->id,
            'preacher' => $preacher->name,
            'series' => 'Clear Series',
            'date' => '2026-04-13',
        ]);

        Livewire::test(BrowseSermons::class)
            ->set('bookFilter', 'John')
            ->set('chapterFilter', 3)
            ->set('preacherFilter', $preacher->id)
            ->set('seriesFilter', 'Clear Series')
            ->call('clearFilters')
            ->assertSet('bookFilter', null)
            ->assertSet('chapterFilter', null)
            ->assertSet('preacherFilter', null)
            ->assertSet('seriesFilter', null)
            ->assertSee('Archive Sermon')
            ->assertDontSee('Monday 13th April');
    }

    #[Test]
    public function individual_filters_can_be_removed(): void
    {
        $preacher = Preacher::factory()->create(['name' => 'Remove Test', 'slug' => 'remove-test']);

        Livewire::test(BrowseSermons::class)
            ->set('bookFilter', 'John')
            ->set('chapterFilter', 3)
            ->set('preacherFilter', $preacher->id)
            ->set('seriesFilter', 'Remove Series')
            ->call('removeFilter', 'book')
            ->assertSet('bookFilter', null)
            ->assertSet('chapterFilter', null)
            ->assertSet('preacherFilter', $preacher->id)
            ->assertSet('seriesFilter', 'Remove Series')
            ->call('removeFilter', 'preacher')
            ->assertSet('preacherFilter', null)
            ->assertSet('seriesFilter', 'Remove Series')
            ->call('removeFilter', 'series')
            ->assertSet('seriesFilter', null);
    }

    #[Test]
    public function url_state_round_trips_correctly(): void
    {
        $preacher = Preacher::factory()->create(['name' => 'Url Test', 'slug' => 'url-test']);
        $this->createIndexedSermon([
            'title' => 'URL Sermon',
            'reference' => 'John 3:16',
            'preacher_id' => $preacher->id,
            'preacher' => $preacher->name,
            'series' => 'URL Series',
        ]);

        Livewire::withQueryParams([
            'book' => 'John',
            'chapter' => '3',
            'preacher' => (string) $preacher->id,
            'series' => 'URL Series',
        ])->test(BrowseSermons::class)
            ->assertSet('bookFilter', 'John')
            ->assertSet('chapterFilter', 3)
            ->assertSet('preacherFilter', $preacher->id)
            ->assertSet('seriesFilter', 'URL Series')
            ->assertSee('URL Sermon');
    }

    #[Test]
    public function disabled_book_options_render(): void
    {
        $this->createIndexedSermon([
            'title' => 'John Only Sermon',
            'reference' => 'John 3:16',
        ]);

        Livewire::test(BrowseSermons::class)
            ->assertSee('option value="Genesis" disabled>Genesis</option>', false)
            ->assertSee('option value="John"', false)
            ->assertDontSee('option value="John" disabled', false);
    }

    #[Test]
    public function disabled_chapter_options_render(): void
    {
        $this->createIndexedSermon([
            'title' => 'John Only Sermon',
            'reference' => 'John 3:16',
        ]);

        Livewire::test(BrowseSermons::class)
            ->set('bookFilter', 'John')
            ->assertSee('option value="3"', false)
            ->assertDontSee('option value="3" disabled', false)
            ->assertSee('option value="4" disabled', false);
    }

    #[Test]
    public function empty_state_renders_when_no_sermons_match(): void
    {
        $this->createIndexedSermon([
            'title' => 'Romans Sermon',
            'reference' => 'Romans 8:1-4',
        ]);

        Livewire::test(BrowseSermons::class)
            ->set('bookFilter', 'John')
            ->assertSee('No sermons match these filters')
            ->assertSee('Clear filters')
            ->assertDontSee('Romans Sermon');
    }

    #[Test]
    public function a_search_narrows_the_results_and_works_with_a_filter(): void
    {
        $this->createIndexedSermon(['title' => 'Zebra in John', 'preacher' => 'Plain Preacher', 'series' => null, 'reference' => 'John 3:16']);
        $this->createIndexedSermon(['title' => 'Zebra in Ruth', 'preacher' => 'Plain Preacher', 'series' => null, 'reference' => 'Ruth 1:1']);
        $this->createIndexedSermon(['title' => 'Plain in John', 'preacher' => 'Plain Preacher', 'series' => null, 'reference' => 'John 4:1']);

        Livewire::test(BrowseSermons::class)
            ->set('q', 'zebra')
            ->assertSee('Zebra in John')
            ->assertSee('Zebra in Ruth')
            ->assertDontSee('Plain in John')
            ->set('bookFilter', 'John')
            ->assertSee('Zebra in John')
            ->assertDontSee('Zebra in Ruth')
            ->assertDontSee('Plain in John');
    }

    #[Test]
    public function a_new_search_starts_at_the_first_page(): void
    {
        Sermon::factory()->count(25)->create(['title' => 'Zebra']);

        Livewire::test(BrowseSermons::class)
            ->call('gotoPage', 2)
            ->set('q', 'zebra')
            ->assertSet('paginators.page', 1);
    }

    /**
     * The Back button brings back the page number but not the search, and a shared
     * address can name a page that has since gone.
     */
    #[Test]
    public function a_page_past_the_last_one_shows_the_first_page_instead_of_a_blank_list(): void
    {
        Sermon::factory()->create(['title' => 'Zebra']);

        Livewire::test(BrowseSermons::class)
            ->set('q', 'zebra')
            ->set('paginators.page', 2)
            ->assertSee('Zebra')
            ->assertSet('paginators.page', 1);

        Livewire::withQueryParams(['q' => 'zebra', 'page' => 5])
            ->test(BrowseSermons::class)
            ->assertSee('Zebra')
            ->assertSet('paginators.page', 1);
    }

    /**
     * Writing back a trimmed value would join the next word on to this one.
     */
    #[Test]
    public function the_box_keeps_a_space_somebody_has_just_typed(): void
    {
        Livewire::test(BrowseSermons::class)
            ->set('q', 'john ')
            ->assertSet('q', 'john ')
            ->set('q', str_repeat('a', 150))
            ->assertSet('q', str_repeat('a', 100));
    }

    #[Test]
    public function a_search_is_listed_removed_and_cleared_like_a_filter(): void
    {
        Livewire::test(BrowseSermons::class)
            ->set('q', ' zebra  Zebra crossing ')
            ->assertSee('Filtered by')
            ->assertSee('Remove filter: “zebra crossing”')
            ->set('seriesFilter', 'Some Series')
            ->call('removeFilter', 'q')
            ->assertSet('q', '')
            ->assertSet('seriesFilter', 'Some Series')
            ->assertDontSee('zebra crossing')
            ->set('q', 'zebra')
            ->call('clearFilters')
            ->assertSet('q', '')
            ->assertSet('seriesFilter', null)
            ->assertDontSee('Filtered by');
    }

    #[Test]
    public function spaces_alone_are_not_a_search(): void
    {
        Sermon::factory()->create(['title' => 'April Sermon']);

        Livewire::test(BrowseSermons::class)
            ->set('q', '   ')
            ->assertSee('April Sermon')
            ->assertDontSee('Filtered by');
    }

    #[Test]
    public function a_shared_search_opens_with_its_words_and_leaves_the_filter_panel_shut(): void
    {
        Sermon::factory()->create(['title' => 'Zebra Sermon']);

        Livewire::withQueryParams(['q' => 'zebra'])->test(BrowseSermons::class)
            ->assertSet('q', 'zebra')
            ->assertSee('Zebra Sermon')
            ->assertSeeHtml('expanded: false');

        Livewire::withQueryParams(['q' => 'zebra', 'series' => 'Some Series'])->test(BrowseSermons::class)
            ->assertSeeHtml('expanded: true');
    }

    /**
     * Livewire reads an address value as JSON, which would turn these into other text.
     */
    #[Test]
    #[DataProvider('addressesThatLookLikeJson')]
    public function the_search_in_the_address_is_read_as_typed(string $typed): void
    {
        Livewire::withQueryParams(['q' => $typed])->test(BrowseSermons::class)->assertSet('q', $typed);
    }

    /** @return iterable<string, array{string}> */
    public static function addressesThatLookLikeJson(): iterable
    {
        yield 'true' => ['true'];
        yield 'null' => ['null'];
        yield 'quoted' => ['"grace"'];
        yield 'number' => ['1.50'];
        yield 'object' => ['{"a":1}'];
        yield 'zero' => ['0'];
    }

    #[Test]
    public function search_covers_sermons_only_and_ends_when_the_type_changes(): void
    {
        $this->actingAs(User::factory()->create());
        Sermon::factory()->create(['title' => 'Noah and the ark', 'content_type' => TalkType::ChildrensTalk]);

        Livewire::test(BrowseSermons::class)
            ->set('q', 'zebra')
            ->call('selectType', 'childrens_talk')
            ->assertSet('q', '')
            ->assertSee('Noah and the ark')
            ->assertDontSee('Search sermons');

        Livewire::withQueryParams(['type' => 'childrens_talk', 'q' => 'zebra', 'book' => 'John'])->test(BrowseSermons::class)
            ->assertSet('q', '')
            ->assertSet('bookFilter', null)
            ->assertSee('Noah and the ark');
    }

    #[Test]
    public function an_empty_search_says_so_on_screen_and_to_a_screen_reader(): void
    {
        Sermon::factory()->create(['title' => 'April Sermon']);

        $component = Livewire::test(BrowseSermons::class);
        $this->assertSame('Showing 1 sermon', $this->announcement($component->html()));

        $component->set('q', 'nothinghasthisword')
            ->assertSee('No sermons match this search')
            ->assertSee('Clear search')
            ->assertDontSee('April Sermon');
        $this->assertSame('No sermons match this search', $this->announcement($component->html()));

        $component->set('seriesFilter', 'Some Series')->assertSee('No sermons match this search and these filters');
    }

    /**
     * Regression guard for the `#[Computed]` call-syntax bug: `$this->sermons()`
     * re-executes the body on every call, so `render()`, `presentedSermons` and
     * `jsonLdData` each ran the browse query block once — 3x per request.
     */
    #[Test]
    public function browsing_runs_each_listing_query_only_once(): void
    {
        Sermon::factory()->count(3)->create();

        $executed = [];
        DB::listen(function (QueryExecuted $query) use (&$executed): void {
            $executed[] = $query->sql.'|'.json_encode($query->bindings);
        });

        Livewire::test(BrowseSermons::class)->assertOk();

        $duplicates = array_filter(array_count_values($executed), fn (int $count): bool => $count > 1);

        $this->assertSame([], $duplicates, sprintf(
            'Expected no query to run more than once per render, but these repeated: %s',
            implode(', ', array_keys($duplicates))
        ));
    }

    /**
     * The words in the one live region, which must be on the page whatever the results are.
     */
    private function announcement(string $html): string
    {
        $regions = HTMLDocument::createFromString($html, LIBXML_NOERROR)->querySelectorAll('#sermon-results > [aria-live="polite"]');
        $this->assertCount(1, $regions);

        return Str::squish((string) $regions->item(0)?->textContent);
    }

    private function createIndexedSermon(array $attributes): Sermon
    {
        $sermon = Sermon::factory()->create($attributes);

        $this->indexService->syncForSermon($sermon);

        return $sermon->fresh();
    }
}
