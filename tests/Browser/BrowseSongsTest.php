<?php

declare(strict_types=1);

namespace Tests\Browser;

use App\Models\Song;
use App\Models\User;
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
}
