<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Data\SiteSearchResults;
use App\Enums\PageArea;
use App\Enums\SermonPublicationState;
use App\Enums\TalkType;
use App\Livewire\SearchSite;
use App\Models\Meeting;
use App\Models\Page;
use App\Models\Preacher;
use App\Models\Sermon;
use App\Models\User;
use App\Services\Public\SiteSearchService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Exceptions;
use Livewire\Livewire;
use Mockery\MockInterface;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class SiteSearchTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
    }

    #[Test]
    public function the_address_opens_the_search_and_not_a_page_of_that_name(): void
    {
        $this->get('/search')
            ->assertOk()
            ->assertSeeLivewire(SearchSite::class)
            ->assertSee('Type at least two letters')
            ->assertSee('<meta name="robots" content="noindex, follow">', false);
    }

    #[Test]
    public function a_search_in_the_address_is_answered_on_first_load_and_left_out_of_the_canonical_address(): void
    {
        $this->page('Baptism explained');

        $this->get('/search?q=baptism')
            ->assertOk()
            ->assertSee('Baptism explained')
            ->assertSee('<link rel="canonical" href="'.route('search').'">', false)
            ->assertSee('<meta name="robots" content="noindex, follow">', false);

        $this->get('/search?q[]=baptism')->assertOk()->assertSee('Type at least two letters');
    }

    #[Test]
    public function search_is_in_both_menus(): void
    {
        $html = (string) $this->get('/search')->getContent();

        $this->assertSame(2, preg_match_all('/<a\b[^>]*href="\/search"[^>]*aria-current="page"[^>]*>/', $html));
    }

    #[Test]
    #[DataProvider('tooShort')]
    public function too_little_to_search_for_finds_nothing(string $query): void
    {
        $this->page('A page');

        $this->assertFalse($this->search($query)->searched);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function tooShort(): array
    {
        return ['nothing' => [''], 'spaces' => ['    '], 'one letter' => [' a '], 'only quotation marks' => ['""""']];
    }

    #[Test]
    public function each_kind_of_result_is_in_its_own_group_with_a_working_link(): void
    {
        $preacher = Preacher::factory()->create(['name' => 'Gracey Hopeful', 'slug' => 'gracey-hopeful']);
        Sermon::factory()->withPreacher($preacher)->create(['title' => 'Amazing GRACE', 'series' => 'Grace alone']);
        $this->page('Grace for all');

        $component = Livewire::test(SearchSite::class)
            ->set('q', 'grace')
            ->assertSeeInOrder(['Sermons', 'Amazing GRACE', 'Pages', 'Grace for all', 'Preachers', 'Gracey Hopeful', 'Series', 'Grace alone'])
            ->assertSee('Showing 4 results for')
            ->assertDontSee('See all');

        $results = $this->search('grace');
        $links = [...$results->pages, ...$results->preachers, ...$results->series];
        $this->assertCount(3, $links);

        foreach ($links as $link) {
            $component->assertSeeHtml('href="'.$link['url'].'"');
            $this->get($link['url'])->assertOk()->assertSee($link['name']);
        }
    }

    #[Test]
    public function each_group_is_limited_and_all_the_sermons_are_one_link_away(): void
    {
        foreach (range(1, 12) as $number) {
            $preacher = Preacher::factory()->create(['name' => "Hope Preacher {$number}"]);
            Sermon::factory()->withPreacher($preacher)->create(['title' => "Hope {$number}", 'series' => "Hope series {$number}"]);
            $this->page("Hope page {$number}");
        }

        $results = $this->search('hope');

        $this->assertCount(5, $results->sermons);
        $this->assertSame(12, $results->sermonTotal);
        $this->assertCount(10, $results->pages);
        $this->assertCount(5, $results->preachers);
        $this->assertCount(5, $results->series);

        Livewire::test(SearchSite::class)
            ->set('q', 'hope')
            ->assertSee('See all 12 sermon results')
            ->assertSeeHtml('href="'.route('sermons.index', ['q' => 'hope']).'"');
    }

    #[Test]
    public function every_word_must_match_and_wildcards_are_ordinary_characters(): void
    {
        $this->page('Prayer meeting', ['description' => 'Wednesday evenings', 'markdown' => 'Everyone is welcome.']);

        $this->assertCount(1, $this->search('welcome wednesday')->pages);
        $this->assertCount(0, $this->search('prayer thursday')->pages);
        $this->assertCount(0, $this->search('%%')->pages);
        $this->assertCount(0, $this->search('__')->pages);
    }

    #[Test]
    public function a_page_named_for_the_words_comes_before_pages_that_mention_them(): void
    {
        foreach (range(1, 10) as $number) {
            $this->page("Another {$number}", ['markdown' => 'All about baptism']);
        }
        $this->page('Baptism');

        $this->assertSame('Baptism', $this->search('baptism')->pages[0]['name']);
    }

    #[Test]
    public function a_pages_own_text_is_searched_but_not_shown(): void
    {
        $this->page('Find us', ['description' => 'Where we meet', 'markdown' => 'Park by the **oak** <b>tree</b>']);

        Livewire::test(SearchSite::class)
            ->set('q', 'oak')
            ->assertSee('Where we meet')
            ->assertDontSee('Park by');
    }

    #[Test]
    public function members_pages_never_reach_somebody_who_is_not_a_verified_member(): void
    {
        $this->page('Rota secrets', ['area' => PageArea::Members, 'slug' => 'rota-secrets']);

        $guest = $this->get('/search?q=rota');
        $guest->assertOk()->assertDontSee('Rota secrets')->assertDontSee('rota-secrets')->assertDontSee('Showing 1');

        Livewire::test(SearchSite::class)
            ->set('q', 'rota')
            ->assertSee('Nothing matches this search')
            ->assertDontSee('Rota secrets');

        Livewire::actingAs(User::factory()->create(['email_verified_at' => null]))->test(SearchSite::class)
            ->set('q', 'rota')
            ->assertDontSee('Rota secrets');

        Livewire::actingAs(User::factory()->create())->test(SearchSite::class)
            ->set('q', 'rota')
            ->assertSee('Rota secrets')
            ->assertSee('Showing 1 result for');
    }

    #[Test]
    public function an_open_page_stops_showing_members_pages_after_signing_out(): void
    {
        $this->page('Rota secrets', ['area' => PageArea::Members]);

        $component = Livewire::actingAs(User::factory()->create())->test(SearchSite::class)
            ->set('q', 'rota')
            ->assertSee('Rota secrets');

        auth()->logout();

        $component->set('q', 'rota secrets')->assertDontSeeHtml('/members/');
    }

    #[Test]
    public function admin_pages_are_never_listed(): void
    {
        $this->page('Hidden draft', ['admin' => 'yes']);

        $this->assertTrue($this->search('hidden', includeMembersArea: true)->isEmpty());
    }

    #[Test]
    public function an_unreleased_sermon_gives_away_neither_itself_nor_its_preacher_and_series(): void
    {
        $preacher = Preacher::factory()->create(['name' => 'Quiet Visitor']);
        Sermon::factory()->withPreacher($preacher)->create([
            'title' => 'Quiet waters',
            'series' => 'Quiet times',
            'publication_state' => SermonPublicationState::Quarantined,
        ]);
        Sermon::factory()->create(['title' => 'Quiet talk', 'content_type' => TalkType::ChildrensTalk]);

        $results = $this->search('quiet', includeMembersArea: true);

        $this->assertTrue($results->isEmpty());
        $this->assertSame(0, $results->sermonTotal);
    }

    #[Test]
    public function a_community_page_links_to_its_meeting_and_is_left_out_without_one(): void
    {
        $page = $this->page('Toddler mornings', ['area' => PageArea::Community, 'slug' => 'toddler-page']);

        $this->assertSame([], $this->search('toddler')->pages);

        Meeting::factory()->create(['page_id' => $page->id, 'slug' => 'toddlers']);

        $this->assertSame('/community/toddlers', $this->search('toddler')->pages[0]['url']);
        $this->get('/community/toddlers')->assertOk();
    }

    #[Test]
    public function a_database_failure_is_reported_and_explained(): void
    {
        Exceptions::fake();
        $this->mock(SiteSearchService::class, fn (MockInterface $mock) => $mock->shouldReceive('search')
            ->andThrow(new QueryException('mysql', 'select 1', [], new PDOException('gone'))));

        Livewire::test(SearchSite::class)->set('q', 'grace')->assertSee('The search did not work');

        Exceptions::assertReported(QueryException::class);
    }

    private function search(string $query, bool $includeMembersArea = false): SiteSearchResults
    {
        return app(SiteSearchService::class)->search($query, $includeMembersArea);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function page(string $heading, array $attributes = []): Page
    {
        return Page::factory()->create([
            'heading' => $heading,
            'description' => 'A page',
            'markdown' => 'Words',
            'area' => PageArea::Church,
            ...$attributes,
        ]);
    }
}
