<?php

declare(strict_types=1);

namespace Tests\Feature\Livewire;

use App\Enums\SermonService;
use App\Livewire\Church\Songs\BrowseSongs;
use App\Models\ChurchService;
use App\Models\ChurchServiceItem;
use App\Models\Song;
use App\Models\User;
use App\Services\Public\PublicSongCatalogService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\ReadsDocumentHead;
use Tests\TestCase;

class BrowseSongsTest extends TestCase
{
    use ReadsDocumentHead;
    use RefreshDatabase;

    private User $user;

    #[Test]
    public function hymnbook_filter_excludes_numbered_songs_and_can_be_cleared(): void
    {
        Song::factory()->create(['title' => 'Numbered Hymn', 'praise_number' => '046A']);
        Song::factory()->create(['title' => 'Unnumbered Song', 'praise_number' => null]);
        Song::factory()->create(['title' => 'Empty Number Song', 'praise_number' => '']);

        Livewire::test(BrowseSongs::class)
            ->set('range', 'all')
            ->assertSee('Numbered Hymn')
            ->set('paginators.page', 2)
            ->set('notInPraise', true)
            ->assertSet('paginators.page', 1)
            ->assertSee('Unnumbered Song')
            ->assertSee('Empty Number Song')
            ->assertDontSee('Numbered Hymn')
            ->set('notInPraise', false)
            ->assertSee('Numbered Hymn');
    }

    #[Test]
    public function hymnbook_filter_combines_with_search_and_recent_usage(): void
    {
        $recent = Song::factory()->create(['title' => 'Grace Recently Sung', 'praise_number' => null]);
        $numbered = Song::factory()->create(['title' => 'Grace Numbered Hymn', 'praise_number' => '123']);
        Song::factory()->create(['title' => 'Grace Never Sung', 'praise_number' => null]);
        Song::factory()->create(['title' => 'Unrelated Song', 'praise_number' => null]);
        $service = ChurchService::factory()->create(['date' => today()]);
        foreach ([$recent, $numbered] as $song) {
            ChurchServiceItem::factory()->create([
                'church_service_id' => $service->id,
                'type' => 'songs',
                'song_id' => $song->id,
            ]);
        }

        Livewire::test(BrowseSongs::class)
            ->set('notInPraise', true)
            ->set('search', 'Grace')
            ->assertSee('Grace Recently Sung')
            ->assertDontSee('Grace Numbered Hymn')
            ->assertDontSee('Grace Never Sung')
            ->assertDontSee('Unrelated Song')
            ->set('range', 'all')
            ->assertSee('Grace Never Sung')
            ->assertDontSee('Grace Numbered Hymn');
    }

    #[Test]
    public function hymnbook_filter_is_bookmarkable_and_preserved_in_canonical_url(): void
    {
        $this->actingAs($this->user);

        Song::factory()->create(['title' => 'Numbered Hymn', 'praise_number' => '123']);

        Livewire::withQueryParams(['range' => 'all', 'not-in-praise' => '1'])
            ->test(BrowseSongs::class)
            ->assertSet('notInPraise', true)
            ->assertDontSee('Numbered Hymn')
            ->assertSee('No songs outside Praise! match these filters')
            ->assertSet('seoCanonical', route('church.songs.index', ['range' => 'all', 'not-in-praise' => 1]))
            ->call('$set', 'notInPraise', false)
            ->assertSee('Numbered Hymn');

        $this->get(route('church.songs.index', ['range' => 'all', 'not-in-praise' => 1]))
            ->assertOk()
            ->assertSee('All Songs | Not in Praise!')
            ->assertSee('not-in-praise=1');
    }

    #[Test]
    public function malformed_hymnbook_filter_is_ignored(): void
    {
        $this->actingAs($this->user);

        Livewire::withQueryParams(['not-in-praise' => ['1']])
            ->test(BrowseSongs::class)
            ->assertSet('notInPraise', false);

        $this->get(route('church.songs.index', ['not-in-praise' => ['1']]))
            ->assertOk();
    }

    #[Test]
    public function every_change_sends_the_head_a_fresh_visit_would_get(): void
    {
        $this->actingAs($this->user);
        Song::factory()->count(25)->create(['praise_number' => null]);

        $component = Livewire::test(BrowseSongs::class);
        $steps = [
            'range' => [fn () => $component->set('range', 'all'), ['range' => 'all']],
            'next page' => [fn () => $component->call('gotoPage', 2), ['range' => 'all', 'page' => 2]],
            // The browser's Back and Forward buttons write the page straight into the paginator.
            'back' => [fn () => $component->set('paginators.page', 1), ['range' => 'all']],
            'forward' => [fn () => $component->set('paginators.page', '2'), ['range' => 'all', 'page' => 2]],
            'back again' => [fn () => $component->set('paginators.page', '1'), ['range' => 'all']],
            'not in Praise!' => [fn () => $component->set('notInPraise', true), ['range' => 'all', 'not-in-praise' => 1]],
            'search' => [fn () => $component->set('search', 'God\'s "love" & mercy'), ['q' => 'God\'s "love" & mercy', 'range' => 'all', 'not-in-praise' => 1]],
            // Laravel trims an address's search words, but Livewire does not trim what is typed.
            'search with a space after it' => [fn () => $component->set('search', 'Mercy '), ['q' => 'Mercy', 'range' => 'all', 'not-in-praise' => 1]],
            'two changes at once' => [fn () => $component->set(['search' => 'Grace', 'range' => 'recent']), ['q' => 'Grace', 'not-in-praise' => 1]],
            'cleared' => [fn () => $component->set(['search' => '', 'notInPraise' => false]), []],
        ];

        foreach ($steps as $step => [$change, $query]) {
            $change();
            $this->assertSame(
                [$this->documentHead((string) $this->get(route('church.songs.index', $query))->getContent())],
                $this->sentHeads($component),
                "After: {$step}",
            );
        }
    }

    #[Test]
    public function the_copy_link_button_names_a_song_without_codes(): void
    {
        Song::factory()->create(['title' => "God's Love & Mercy"]);

        Livewire::test(BrowseSongs::class)
            ->set('range', 'all')
            ->assertSee("God's Love & Mercy")
            ->assertDontSeeHtml(['&amp;#039;', '&amp;amp;', '\u0026#039;', '\u0026amp;']);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create();
    }

    // ── route renders component ───────────────────────────────────────────

    #[Test]
    public function songs_index_renders_the_livewire_component(): void
    {
        $this->actingAs($this->user)
            ->get(route('church.songs.index'))
            ->assertOk()
            ->assertSeeLivewire(BrowseSongs::class);
    }

    #[Test]
    public function component_renders_successfully(): void
    {
        $this->actingAs($this->user);

        Livewire::test(BrowseSongs::class)
            ->assertStatus(200);
    }

    // ── default state ─────────────────────────────────────────────────────

    #[Test]
    public function all_range_shows_full_catalogue_including_zero_usage_songs(): void
    {
        $this->actingAs($this->user);

        $unsung = Song::factory()->create(['title' => 'Never Sung Hymn']);

        Livewire::test(BrowseSongs::class)
            ->set('range', PublicSongCatalogService::RANGE_ALL)
            ->assertSee('Never Sung Hymn');
    }

    #[Test]
    public function default_range_is_recent(): void
    {
        $this->actingAs($this->user);

        Livewire::test(BrowseSongs::class)
            ->assertSet('range', PublicSongCatalogService::RANGE_RECENT);
    }

    // ── range filter ──────────────────────────────────────────────────────

    #[Test]
    public function recent_range_hides_songs_not_sung_in_last_3_years(): void
    {
        $this->actingAs($this->user);

        $oldSong = Song::factory()->create(['title' => 'Not Sung Recently']);
        $churchService = ChurchService::factory()->create([
            'date' => '2022-01-15',
            'service' => SermonService::Morning,
        ]);
        ChurchServiceItem::factory()->create([
            'church_service_id' => $churchService->id,
            'type' => 'songs',
            'song_id' => $oldSong->id,
        ]);

        Livewire::test(BrowseSongs::class)
            ->set('range', PublicSongCatalogService::RANGE_RECENT)
            ->assertDontSee('Not Sung Recently');
    }

    #[Test]
    public function recent_range_shows_songs_sung_within_last_3_years(): void
    {
        $this->actingAs($this->user);

        $song = Song::factory()->create(['title' => 'Sung Recently']);
        $churchService = ChurchService::factory()->create([
            'date' => now()->format('Y-01-15'),
            'service' => SermonService::Morning,
        ]);
        ChurchServiceItem::factory()->create([
            'church_service_id' => $churchService->id,
            'type' => 'songs',
            'song_id' => $song->id,
        ]);

        Livewire::test(BrowseSongs::class)
            ->set('range', PublicSongCatalogService::RANGE_RECENT)
            ->assertSee('Sung Recently');
    }

    #[Test]
    public function changing_range_resets_pagination(): void
    {
        $this->actingAs($this->user);

        Livewire::test(BrowseSongs::class)
            ->set('paginators.page', 2)
            ->set('range', PublicSongCatalogService::RANGE_RECENT)
            ->assertSet('paginators.page', 1);
    }

    // ── search ────────────────────────────────────────────────────────────

    #[Test]
    public function search_state_is_settable(): void
    {
        $this->actingAs($this->user);

        Livewire::test(BrowseSongs::class)
            ->set('search', 'Amazing Grace')
            ->assertSet('search', 'Amazing Grace');
    }

    #[Test]
    public function changing_search_resets_pagination(): void
    {
        $this->actingAs($this->user);

        Livewire::test(BrowseSongs::class)
            ->set('paginators.page', 2)
            ->set('search', 'grace')
            ->assertSet('paginators.page', 1);
    }

    // ── URL state ─────────────────────────────────────────────────────────

    #[Test]
    public function search_maps_to_q_in_url(): void
    {
        $this->actingAs($this->user);

        Livewire::withQueryParams(['q' => 'grace'])
            ->test(BrowseSongs::class)
            ->assertSet('search', 'grace');
    }

    #[Test]
    public function range_is_reflected_in_url_params(): void
    {
        $this->actingAs($this->user);

        Livewire::withQueryParams(['range' => 'recent'])
            ->test(BrowseSongs::class)
            ->assertSet('range', 'recent');
    }

    // ── empty states ──────────────────────────────────────────────────────

    #[Test]
    public function active_search_with_no_results_shows_search_empty_state(): void
    {
        $this->actingAs($this->user);

        Livewire::test(BrowseSongs::class)
            ->set('search', 'xyzzy_no_match_expected')
            ->assertSee('No songs match your search');
    }

    #[Test]
    public function recent_range_with_no_songs_shows_recent_empty_state_with_action(): void
    {
        $this->actingAs($this->user);

        // Delete all songs to guarantee empty recent results
        Song::query()->delete();

        Livewire::test(BrowseSongs::class)
            ->set('range', PublicSongCatalogService::RANGE_RECENT)
            ->assertSee('No songs sung in the last 3 years')
            ->assertSee('Show all time')
            ->call('$set', 'range', PublicSongCatalogService::RANGE_ALL)
            ->assertSet('range', PublicSongCatalogService::RANGE_ALL);
    }

    #[Test]
    public function active_search_with_no_results_shows_clear_search_action(): void
    {
        $this->actingAs($this->user);

        Livewire::test(BrowseSongs::class)
            ->set('search', 'xyzzy_no_match_expected')
            ->assertSee('Clear search')
            ->call('$set', 'search', '')
            ->assertSet('search', '');
    }

    // ── accessibility ─────────────────────────────────────────────────────

    #[Test]
    public function component_includes_skip_to_results_link(): void
    {
        $this->actingAs($this->user);

        Livewire::test(BrowseSongs::class)
            ->assertSee('Skip to results')
            ->assertSee('id="song-results"', false)
            ->assertSee('tabindex="-1"', false);
    }

    // ── zero-usage copy ───────────────────────────────────────────────────

    #[Test]
    public function songs_with_no_usage_display_not_yet_sung(): void
    {
        $this->actingAs($this->user);

        Song::factory()->create(['title' => 'Unsung Song']);

        Livewire::test(BrowseSongs::class)
            ->set('range', PublicSongCatalogService::RANGE_ALL)
            ->assertSee('Not yet sung');
    }

    // ── search results ────────────────────────────────────────────────────

    #[Test]
    public function search_filters_results_to_matching_songs(): void
    {
        $this->actingAs($this->user);

        Song::factory()->create(['title' => 'Amazing Grace']);
        Song::factory()->create(['title' => 'How Great Thou Art']);

        Livewire::test(BrowseSongs::class)
            ->set('range', PublicSongCatalogService::RANGE_ALL)
            ->set('search', 'Amazing')
            ->assertSee('Amazing Grace')
            ->assertDontSee('How Great Thou Art');
    }

    #[Test]
    public function search_displays_lyric_snippets_when_matching(): void
    {
        $this->actingAs($this->user);

        Song::factory()->create([
            'title' => 'Unique Title',
            'lyrics_plain' => "Line 1\nUnique in lyrics\nLine 3",
        ]);

        Livewire::test(BrowseSongs::class)
            ->set('range', PublicSongCatalogService::RANGE_ALL)
            ->set('search', 'Unique')
            ->assertSee('Unique Title')
            ->assertSee('<mark>Unique</mark> in lyrics', false);
    }

    #[Test]
    public function search_input_has_slash_shortcut(): void
    {
        $this->actingAs($this->user);

        Livewire::test(BrowseSongs::class)
            ->assertSee('keydown.window.slash', false)
            ->assertSee('<kbd', false)
            ->assertSee('/');
    }

    #[Test]
    public function each_song_card_has_copy_link_button(): void
    {
        $this->actingAs($this->user);

        Song::factory()->create(['title' => 'Copyable Song']);

        Livewire::test(BrowseSongs::class)
            ->set('range', PublicSongCatalogService::RANGE_ALL)
            ->assertSee('Copy link to Copyable Song');
    }
}
