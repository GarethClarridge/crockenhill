<?php

declare(strict_types=1);

namespace Tests\Feature\Songs;

use App\Livewire\Church\Songs\BrowseSongs;
use App\Models\ChurchService;
use App\Models\ChurchServiceItem;
use App\Models\Song;
use App\Models\SongScriptureReference;
use App\Models\User;
use App\Services\Public\PublicSongCatalogService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

class SongPassageSearchTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, array{string, list<string>}> */
    public static function searches(): array
    {
        return [
            'the exact passage' => ['Romans 8:31-39', ['No Condemnation', 'All of Romans Eight']],
            'an overlapping range' => ['Romans 8:38-9:5', ['No Condemnation', 'All of Romans Eight', 'Chosen']],
            'one verse inside a range' => ['Rom 8:35', ['No Condemnation', 'All of Romans Eight']],
            // Same chapter, no shared verse: still found, after those that share one.
            'another verse of the chapter' => ['Romans 8:1', ['All of Romans Eight', 'No Condemnation']],
            'several books' => ['John 10; Romans 9', ['Chosen', 'Good Shepherd']],
            'a passage across chapters' => ['Isaiah 53', ['Man of Sorrows']],
            'the chapter where a passage starts' => ['Isaiah 52:1', ['Man of Sorrows']],
            'a neighbouring chapter' => ['Isaiah 54', []],
            'the same chapter of another book' => ['1 John 10', []],
        ];
    }

    /** @param list<string> $expected */
    #[Test]
    #[DataProvider('searches')]
    public function a_passage_finds_the_songs_linked_to_it(string $search, array $expected): void
    {
        foreach ([
            'All of Romans Eight' => 'Romans 8',
            'No Condemnation' => 'Romans 8:31-39',
            'Chosen' => 'Romans 9:1-13',
            'Good Shepherd' => 'John 10:11-18',
            'Man of Sorrows' => 'Isaiah 52:13-53:12',
        ] as $title => $passage) {
            $this->song($title, $passage);
        }

        $found = app(PublicSongCatalogService::class)->query('all', $search)->pluck('title')->all();

        if ($search !== 'Romans 8:1') {
            // Equal matches follow the catalogue's usual order, which ends with the title.
            sort($found);
            sort($expected);
        }

        $this->assertSame($expected, $found);
    }

    #[Test]
    public function linked_songs_come_before_word_matches_and_the_page_says_so(): void
    {
        $this->song('Zion Song', 'Psalm 23:4');
        $this->song('Psalm 23 (Townend)', null);
        $this->song('Something Else', 'Psalm 24');

        $component = Livewire::test(BrowseSongs::class)
            ->set('range', 'all')
            ->set('search', 'ps 23:4')
            ->assertSee('1 song linked to Psalm 23:4.')
            ->assertSee('Linked to Psalm 23:4')
            ->assertDontSee('Something Else');

        $component->set('search', 'Psalm 23')
            ->assertSee('1 song linked to Psalm 23, then songs that match your words.')
            ->assertSeeInOrder(['Zion Song', 'Psalm 23 (Townend)'])
            ->assertDontSee('Something Else');
    }

    #[Test]
    public function links_added_by_hand_come_before_surer_suggestions(): void
    {
        config(['songs.scripture.show_suggestions' => true]);
        $this->song('Alpha', null)->scriptureReferences()->save(SongScriptureReference::factory()->passage('Psalm 23')->suggested(0.85)->make());
        $this->song('Beta', null)->scriptureReferences()->save(SongScriptureReference::factory()->passage('Psalm 23')->suggested(0.99)->make());
        $this->song('Gamma', null)->scriptureReferences()->save(SongScriptureReference::factory()->passage('Psalm 23:5')->suggested(0.99)->make());
        $this->song('Delta', 'Psalm 23');
        $this->song('Omega', 'Psalm 23:6');

        $titles = app(PublicSongCatalogService::class)->query('all', 'Psalm 23:1-3')->pluck('title')->all();

        $this->assertSame(['Delta', 'Omega', 'Beta', 'Alpha', 'Gamma'], $titles);
    }

    #[Test]
    public function suggestions_stay_hidden_until_switched_on_and_then_only_the_sure_ones_show(): void
    {
        $member = User::factory()->create();
        $sure = $this->song('Sure', null);
        $unsure = $this->song('Unsure', null);
        $sure->scriptureReferences()->save(SongScriptureReference::factory()->suggested(0.9)->make());
        $unsure->scriptureReferences()->save(SongScriptureReference::factory()->suggested(0.5)->make());

        $search = fn () => app(PublicSongCatalogService::class)->query('all', 'Psalm 23')->pluck('title')->all();

        $this->assertSame([], $search());
        $this->actingAs($member)->get(route('church.songs.show', $sure))->assertOk()->assertDontSee('Bible passages');

        config(['songs.scripture.show_suggestions' => true]);

        $this->assertSame(['Sure'], $search());
        $this->get(route('church.songs.show', $sure))->assertSee('Bible passages');
        $this->get(route('church.songs.show', $unsure))->assertDontSee('Bible passages');
    }

    #[Test]
    public function an_empty_search_says_whether_older_songs_were_left_out(): void
    {
        $this->song('Zion Song', 'Psalm 23');

        Livewire::test(BrowseSongs::class)
            ->set('search', 'Psalm 23')
            ->assertSee('No songs found for Psalm 23')
            ->assertSee('No songs sung in the last 3 years are linked to this passage.')
            ->assertSee('Show all time')
            ->set('range', 'all')
            ->assertSee('Zion Song')
            ->set('search', 'Psalm 24')
            ->assertSee('No songs are linked to this passage yet.');
    }

    #[Test]
    public function the_date_and_hymnbook_filters_still_apply_to_linked_songs(): void
    {
        $sung = $this->song('Sung Lately', 'Psalm 23');
        $this->song('Never Sung', 'Psalm 23');
        ChurchServiceItem::factory()->create([
            'church_service_id' => ChurchService::factory()->create(['date' => today()])->id,
            'type' => 'songs',
            'song_id' => $sung->id,
        ]);

        $component = Livewire::test(BrowseSongs::class)
            ->set('search', 'Psalm 23')
            ->assertSee('1 song sung in the last 3 years linked to Psalm 23.')
            ->assertDontSee('Never Sung')
            ->set('range', 'all')
            ->assertSee('2 songs linked to Psalm 23.');

        $sung->forceFill(['praise_number' => '23'])->save();
        $component->set('notInPraise', true)
            ->assertSee('1 song linked to Psalm 23.')
            ->assertDontSee('Sung Lately');
    }

    #[Test]
    public function a_title_that_only_looks_like_a_reference_stays_a_word_search(): void
    {
        $this->song('10,000 Reasons', 'Psalm 103');
        $this->song('Acts of Love', 'John 13');

        Livewire::test(BrowseSongs::class)
            ->set('range', 'all')
            ->set('search', '10,000 Reasons')
            ->assertSee('10,000 Reasons')
            ->assertDontSee('linked to')
            ->set('search', 'Acts')
            ->assertSee('Acts of Love')
            ->assertDontSee('linked to');
    }

    #[Test]
    public function switched_off_everything_is_a_word_search_again(): void
    {
        config(['songs.scripture.enabled' => false]);
        $song = $this->song('Zion Song', 'Psalm 23');

        Livewire::test(BrowseSongs::class)
            ->set('range', 'all')
            ->set('search', 'Psalm 23')
            ->assertSee('No songs match your search')
            ->assertDontSee('Zion Song');

        $this->actingAs(User::factory()->create())->get(route('church.songs.show', $song))->assertOk()->assertDontSee('Bible passages');
    }

    #[Test]
    public function a_song_page_lists_its_passages_and_each_opens_its_search(): void
    {
        config(['songs.scripture.show_suggestions' => true]);
        $song = $this->song('Zion Song', 'Romans 8');
        $song->scriptureReferences()->save(SongScriptureReference::factory()->passage('Psalm 23')->make());
        $song->scriptureReferences()->save(SongScriptureReference::factory()->passage('Psalm 23')->suggested()->make());

        $page = $this->actingAs(User::factory()->create())->get(route('church.songs.show', $song))
            ->assertOk()
            ->assertSeeInOrder(['Bible passages', 'Psalm 23', 'Romans 8']);

        $address = route('church.songs.index', ['q' => 'Psalm 23', 'range' => 'all']);
        $this->assertSame(1, substr_count((string) $page->getContent(), 'href="'.e($address).'"'));

        $this->get($address)->assertOk()->assertSee('Zion Song')->assertSee('1 song linked to Psalm 23.');
    }

    // Songs stay visible to signed-in members only.

    #[Test]
    public function guests_cannot_reach_the_search_or_a_songs_passages(): void
    {
        $song = $this->song('Zion Song', 'Psalm 23');

        $this->get(route('church.songs.index', ['q' => 'Psalm 23', 'range' => 'all']))
            ->assertRedirect(route('login'))->assertDontSee('Zion Song');
        $this->get(route('church.songs.show', $song))
            ->assertRedirect(route('login'))->assertDontSee('Psalm 23');
    }

    #[Test]
    public function an_open_search_answers_a_member(): void
    {
        $this->song('Zion Song', 'Psalm 23');

        $this->searchAgain($this->openSearch(User::factory()->create()))->assertOk()->assertSee('Zion Song');
    }

    #[Test]
    public function an_open_search_stops_answering_after_signing_out(): void
    {
        $this->song('Zion Song', 'Psalm 23');
        $snapshot = $this->openSearch(User::factory()->create());

        $this->app['auth']->forgetGuards();
        $this->flushSession();
        $this->assertGuest();

        $this->searchAgain($snapshot)->assertUnauthorized()->assertDontSee('Zion Song');
    }

    #[Test]
    public function an_open_search_stops_answering_an_unverified_address(): void
    {
        $this->song('Zion Song', 'Psalm 23');
        $member = User::factory()->create();
        $snapshot = $this->openSearch($member);

        $member->forceFill(['email_verified_at' => null])->save();
        $this->actingAs($member->refresh());

        $this->searchAgain($snapshot)->assertForbidden()->assertDontSee('Zion Song');
    }

    private function openSearch(User $member): string
    {
        $page = $this->actingAs($member)->get(route('church.songs.index'))->assertOk();
        preg_match_all('/wire:snapshot="([^"]+)"/', (string) $page->getContent(), $matches);
        $snapshots = array_values(array_filter(
            array_map(html_entity_decode(...), $matches[1]),
            fn (string $snapshot): bool => str_contains($snapshot, 'browse-songs'),
        ));
        $this->assertCount(1, $snapshots);

        return $snapshots[0];
    }

    /** @return TestResponse<Response> */
    private function searchAgain(string $snapshot): TestResponse
    {
        // Posted as a browser does, because Livewire::test() skips route middleware.
        return $this->withHeaders(['X-Livewire' => 'true'])->postJson(Livewire::getUpdateUri(), [
            'components' => [[
                'snapshot' => $snapshot,
                'updates' => ['search' => 'Psalm 23', 'range' => 'all'],
                'calls' => [],
            ]],
        ]);
    }

    private function song(string $title, ?string $passage): Song
    {
        $song = Song::factory()->create(['title' => $title, 'alternate_title' => null, 'ccli_number' => null, 'praise_number' => null]);

        if ($passage !== null) {
            SongScriptureReference::factory()->passage($passage)->create(['song_id' => $song->id]);
        }

        return $song;
    }
}
