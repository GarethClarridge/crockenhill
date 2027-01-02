<?php

declare(strict_types=1);

namespace Tests\Browser;

use App\Models\Song;
use App\Models\SongScriptureReference;
use App\Models\User;
use Facebook\WebDriver\Exception\TimeoutException;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Laravel\Dusk\Browser;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\ReadsBrowserHead;
use Tests\DuskTestCase;

class BrowseSongsTest extends DuskTestCase
{
    use DatabaseTruncation;
    use ReadsBrowserHead;

    #[Test]
    public function hymnbook_toggle_filters_songs_and_survives_reload(): void
    {
        Song::factory()->create(['title' => 'Numbered Hymn', 'praise_number' => '123']);
        Song::factory()->create(['title' => 'Unnumbered Song', 'praise_number' => null]);
        $user = User::factory()->create();

        $this->browse(function (Browser $browser) use ($user): void {
            $browser->loginAs($user)
                ->resize(390, 844)
                ->visit('/church/songs?range=all')
                ->assertSee('Numbered Hymn')
                ->assertSee('Unnumbered Song')
                ->keys('#notInPraise', '{SPACE}')
                ->waitUntilMissingText('Numbered Hymn')
                ->assertSee('Unnumbered Song')
                ->assertAttribute('#notInPraise', 'aria-checked', 'true')
                ->screenshot('song-hymnbook-filter-mobile')
                ->assertQueryStringHas('not-in-praise', 'true')
                ->refresh()
                ->assertDontSee('Numbered Hymn')
                ->assertSee('Unnumbered Song')
                ->assertAttribute('#notInPraise', 'aria-checked', 'true')
                ->click('#notInPraise')
                ->waitForText('Numbered Hymn')
                ->assertAttribute('#notInPraise', 'aria-checked', 'false')
                ->assertQueryStringMissing('not-in-praise');
        });
    }

    #[Test]
    public function the_document_head_follows_filters_pages_and_links(): void
    {
        Song::factory()->count(25)->create(['praise_number' => null]);
        Song::factory()->create(['title' => 'Abba\'s "love" & mercy', 'praise_number' => '123']);
        $user = User::factory()->create();

        $this->browse(function (Browser $browser) use ($user): void {
            $catalogue = 'Browse the full song catalogue of Crockenhill Baptist Church.';
            $notInPraise = $catalogue.' Showing songs without a Praise! hymnbook number.';

            $browser->loginAs($user)->resize(390, 844)->visit('/church/songs?range=all');
            $this->assertHeadBecomes($browser, 'All Songs', $catalogue, '/church/songs?range=all');

            $browser->click('#notInPraise');
            $this->assertHeadBecomes($browser, 'All Songs | Not in Praise!', $notInPraise, '/church/songs?range=all&not-in-praise=1');

            $browser->scrollIntoView('@nextPage.before')->click('@nextPage.before');
            $this->assertHeadBecomes($browser, 'All Songs | Not in Praise! (Page 2)', $notInPraise.' - Page 2', '/church/songs?range=all&not-in-praise=1&page=2');

            $browser->back();
            $this->assertHeadBecomes($browser, 'All Songs | Not in Praise!', $notInPraise, '/church/songs?range=all&not-in-praise=1');

            $browser->scrollIntoView('#notInPraise')->click('#notInPraise');
            $this->assertHeadBecomes($browser, 'All Songs', $catalogue, '/church/songs?range=all');

            $browser->type('[aria-label="Search songs"]', 'Abba\'s');
            $this->assertHeadBecomes($browser, 'Abba\'s | Songs', "Browse songs matching 'Abba's' at Crockenhill Baptist Church.", '/church/songs?q=Abba\'s&range=all');

            $browser->click('#song-results a[aria-label^="Abba"]')->waitForText('Abba\'s "love" & mercy');
            $song = Song::query()->where('praise_number', '123')->sole();
            $this->assertHeadBecomes(
                $browser,
                'Abba\'s "love" & mercy | Songs',
                'Lyrics and recent usage for Abba\'s "love" & mercy at Crockenhill Baptist Church.',
                (string) parse_url(route('church.songs.show', $song), PHP_URL_PATH),
            );
        });
    }

    #[Test]
    public function a_passage_added_by_hand_can_be_searched_and_followed_from_the_song(): void
    {
        // No random words or numbers: by chance they can match "ps 23" and change what the page says.
        $unsearchable = ['alternate_title' => null, 'ccli_number' => null];
        $song = Song::factory()->create(['title' => 'The Shepherd Song', ...$unsearchable]);
        SongScriptureReference::factory()->passage('Romans 8:31-39')->create(['song_id' => $song->id]);
        Song::factory()->create(['title' => 'Unlinked Song', ...$unsearchable]);
        $admin = User::factory()->crockenhillAdmin()->create();

        $this->browse(function (Browser $browser) use ($song, $admin): void {
            $browser->loginAs($admin)
                ->resize(1280, 1000)
                ->visit(route('admin.services.songs.show', $song, false))
                ->type('#newPassages', 'Psalm 151')
                ->keys('#newPassages', '{ENTER}')
                ->waitForText('not a Bible passage we recognise')
                ->clear('#newPassages')
                ->type('#newPassages', 'Psalm 23')
                ->keys('#newPassages', '{ENTER}')
                ->waitFor('[aria-label="Remove Psalm 23"]')
                ->assertInputValue('#newPassages', '')
                ->screenshot('song-passages-admin')
                ->resize(390, 844)
                ->visit('/church/songs?range=all')
                ->type('[aria-label="Search songs"]', 'ps 23');

            try {
                $browser->waitForText('1 song linked to Psalm 23.');
            } catch (TimeoutException $exception) {
                // The CI log then shows what was typed and found, without the screenshot.
                $this->fail($exception->getMessage().' Search box: "'.$browser->inputValue('[aria-label="Search songs"]').'". Results: '.$browser->text('#song-results'));
            }

            $browser->assertDontSee('Unlinked Song')
                ->assertQueryStringHas('q', 'ps 23')
                ->screenshot('song-passage-search-mobile')
                ->refresh()
                ->assertSee('1 song linked to Psalm 23.')
                ->click('#song-results a[aria-label="The Shepherd Song"]')
                ->waitFor('[aria-label="Find songs for Romans 8:31-39"]')
                ->screenshot('song-passages-mobile')
                ->keys('[aria-label="Find songs for Romans 8:31-39"]', '{ENTER}')
                ->waitForText('1 song linked to Romans 8:31-39.')
                ->assertQueryStringHas('q', 'Romans 8:31-39')
                ->assertSee('The Shepherd Song');
        });
    }
}
