<?php

declare(strict_types=1);

namespace Tests\Browser;

use App\Enums\TalkType;
use App\Models\Sermon;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Laravel\Dusk\Browser;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\ReadsBrowserHead;
use Tests\DuskTestCase;

class TalksPageTest extends DuskTestCase
{
    use DatabaseTruncation;
    use ReadsBrowserHead;

    #[Test]
    public function a_verified_member_can_switch_to_church_updates(): void
    {
        $user = User::factory()->create();
        Sermon::factory()->create(['title' => 'Dusk Church Update', 'content_type' => TalkType::ChurchUpdate]);
        $this->browse(function (Browser $browser) use ($user): void {
            $browser->loginAs($user)->visit('/christ/talks')
                ->click('@talk-type-church_update')
                ->waitForText('Dusk Church Update')
                ->assertQueryStringHas('type', 'church_update');
        });
    }

    public function test_a_member_switches_to_childrens_talks_on_the_same_page(): void
    {
        $user = User::factory()->create();
        Sermon::factory()->create(['title' => 'Dusk Sunday Sermon', 'content_type' => TalkType::Sermon]);
        Sermon::factory()->create(['title' => 'Dusk Little Listeners', 'content_type' => TalkType::ChildrensTalk]);

        $this->browse(function (Browser $browser) use ($user): void {
            $browser->loginAs($user)
                ->visit('/christ/talks')
                ->assertSee('Dusk Sunday Sermon')
                ->assertDontSee('Dusk Little Listeners')
                ->click('@talk-type-childrens_talk')
                ->waitForText('Dusk Little Listeners')
                ->assertDontSee('Dusk Sunday Sermon')
                ->assertQueryStringHas('type', 'childrens_talk');
        });
    }

    public function test_a_guest_sees_no_type_switch_while_only_sermons_are_public(): void
    {
        Sermon::factory()->create(['title' => 'Dusk Public Sermon', 'content_type' => TalkType::Sermon]);

        $this->browse(function (Browser $browser): void {
            $browser->logout()
                ->visit('/christ/talks')
                ->assertSee('Dusk Public Sermon')
                ->assertMissing('@talk-type-childrens_talk');
        });
    }

    public function test_old_urls_redirect_to_the_talks_page(): void
    {
        $this->browse(function (Browser $browser): void {
            $browser->logout()
                ->visit('/christ/sermons')
                ->waitForLocation('/christ/talks')
                ->assertPathIs('/christ/talks');
        });
    }

    public function test_each_template_renders_on_its_dated_url(): void
    {
        $user = User::factory()->create();
        $sermon = Sermon::factory()->create(['title' => 'Dusk Rich Sermon', 'content_type' => TalkType::Sermon]);
        $talk = Sermon::factory()->create(['title' => 'Dusk Simple Talk', 'content_type' => TalkType::ChildrensTalk]);

        $this->browse(function (Browser $browser) use ($user, $sermon, $talk): void {
            $browser->loginAs($user)
                ->visit('/christ/talks/'.$sermon->date->format('Y/m').'/'.$sermon->slug)
                ->assertSee('Dusk Rich Sermon')
                ->assertDontSee('Back to Family Talks')
                ->visit('/christ/talks/'.$talk->date->format('Y/m').'/'.$talk->slug)
                ->assertSee('Dusk Simple Talk')
                ->assertSee('Back to Family Talks');
        });
    }

    #[Test]
    public function the_document_head_follows_filters_pages_types_and_links(): void
    {
        $series = 'Law & "Grace"';
        $user = User::factory()->create();
        Sermon::factory()->count(25)->create(['series' => $series, 'content_type' => TalkType::Sermon]);
        $talk = Sermon::factory()->create(['title' => 'Noah\'s "ark" & rainbow', 'content_type' => TalkType::ChildrensTalk]);

        $this->browse(function (Browser $browser) use ($user, $series, $talk): void {
            $archive = 'Explore the sermon archive at Crockenhill Baptist Church. Watch or listen to Bible teaching from our Sunday services, filtered by scripture, preacher, or series.';
            $inSeries = "Watch or listen to Bible-based sermons in the '{$series}' series from Crockenhill Baptist Church. Explore recent teaching from our morning and evening services.";

            $browser->loginAs($user)->resize(390, 844)->visit('/christ/talks');
            $this->assertHeadBecomes($browser, 'Sermons', $archive, '/christ/talks');

            $browser->press('Filter sermons')
                ->waitFor('#sermon-filters')
                ->pause(400)
                ->select('[wire\\:model\\.live="seriesFilter"]', $series);
            $this->assertHeadBecomes($browser, $series.' | Sermons', $inSeries, '/christ/talks?series=Law & "Grace"');

            $browser->scrollIntoView('@nextPage.before')->click('@nextPage.before');
            $this->assertHeadBecomes($browser, $series.' | Sermons (Page 2)', $inSeries.' - Page 2', '/christ/talks?series=Law & "Grace"&page=2');

            $browser->back();
            $this->assertHeadBecomes($browser, $series.' | Sermons', $inSeries, '/christ/talks?series=Law & "Grace"');

            $browser->press('Clear filters');
            $this->assertHeadBecomes($browser, 'Sermons', $archive, '/christ/talks');

            // Family talks are for members, so search engines are told to leave them alone.
            $familyTalks = 'Watch or listen to family talks from Sunday services at Crockenhill Baptist Church.';
            $browser->scrollIntoView('@talk-type-childrens_talk')->click('@talk-type-childrens_talk');
            $this->assertHeadBecomes($browser, 'Family Talks', $familyTalks, '/christ/talks?type=childrens_talk', 'noindex');

            $browser->click('@talk-type-sermon');
            $this->assertHeadBecomes($browser, 'Sermons', $archive, '/christ/talks');

            $browser->click('@talk-type-childrens_talk');
            $this->assertHeadBecomes($browser, 'Family Talks', $familyTalks, '/christ/talks?type=childrens_talk', 'noindex');

            $browser->click('#sermon-results a[href*="'.$talk->slug.'"]')
                ->waitUntil('document.title.startsWith("Noah\'s \\"ark\\" & rainbow")')
                ->assertPathIs('/christ/talks/'.$talk->date->format('Y/m').'/'.$talk->slug);
        });
    }

    /**
     * Everything after the first visit is done from the keyboard, as a visitor without a mouse would.
     */
    #[Test]
    public function a_visitor_searches_filters_and_clears_from_the_keyboard(): void
    {
        $plain = ['preacher' => 'Plain Preacher', 'reference' => 'Ruth 1:1', 'content_type' => TalkType::Sermon];
        Sermon::factory()->create([...$plain, 'title' => 'Dusk Zebra Crossing', 'series' => 'Dusk Animals']);
        Sermon::factory()->create([...$plain, 'title' => 'Dusk Zebra Finch', 'series' => 'Dusk Birds']);
        Sermon::factory()->create([...$plain, 'title' => 'Dusk Quokka', 'series' => 'Dusk Animals']);

        $this->browse(function (Browser $browser): void {
            $archive = 'Explore the sermon archive at Crockenhill Baptist Church. Watch or listen to Bible teaching from our Sunday services, filtered by scripture, preacher, or series.';
            $about = fn (string $what): string => "Watch or listen to Bible-based sermons {$what} from Crockenhill Baptist Church. Explore recent teaching from our morning and evening services.";

            $browser->logout()->visit('/christ/talks')
                ->waitForText('Dusk Quokka')
                ->keys('', '/')
                ->waitUntil('document.activeElement.id === "sermon-search"')
                ->type('#sermon-search', 'zebra')
                ->waitUntilMissingText('Dusk Quokka')
                ->assertSee('Dusk Zebra Crossing')
                ->assertSee('Dusk Zebra Finch')
                ->assertQueryStringHas('q', 'zebra');
            $this->assertHeadBecomes($browser, 'zebra | Sermons', $about("matching 'zebra'"), '/christ/talks', 'noindex, follow');
            $this->assertAnnounced($browser, 'Showing 2 sermons');

            $browser->press('Filter sermons')
                ->waitFor('#sermon-filters')
                ->pause(400)
                ->select('[wire\\:model\\.live="seriesFilter"]', 'Dusk Animals')
                ->waitUntilMissingText('Dusk Zebra Finch')
                ->assertSee('Dusk Zebra Crossing')
                ->assertDontSee('Dusk Quokka');
            $this->assertHeadBecomes($browser, 'zebra | Dusk Animals | Sermons', $about("matching 'zebra' in the 'Dusk Animals' series"), '/christ/talks?series=Dusk Animals', 'noindex, follow');

            $browser->keys('[aria-label="Remove filter: “zebra”"]', '{enter}')
                ->waitForText('Dusk Quokka')
                ->assertInputValue('#sermon-search', '')
                ->assertQueryStringMissing('q');
            $this->assertSearchBoxHasFocus($browser);
            $this->assertHeadBecomes($browser, 'Dusk Animals | Sermons', $about("in the 'Dusk Animals' series"), '/christ/talks?series=Dusk Animals');

            $browser->type('#sermon-search', 'aardvark')->waitForText('No sermons match this search and these filters');
            $this->assertAnnounced($browser, 'No sermons match this search and these filters');

            $browser->keys('#sermon-results button[wire\\:click="clearFilters"]', '{enter}')
                ->waitForText('Dusk Zebra Finch')
                ->assertInputValue('#sermon-search', '');
            $this->assertSearchBoxHasFocus($browser);
            $this->assertHeadBecomes($browser, 'Sermons', $archive, '/christ/talks');
            $this->assertAnnounced($browser, 'Showing 3 sermons');

            $browser->type('#sermon-search', 'aardvark')->waitForText('No sermons match this search')
                ->keys('#sermon-search', '{escape}')
                ->waitForText('Dusk Zebra Finch')
                ->assertInputValue('#sermon-search', '')
                ->assertQueryStringMissing('q');
            $this->assertSearchBoxHasFocus($browser);
        });
    }

    /**
     * A shared search must open the same way, heading included, once it has been cleared.
     */
    #[Test]
    public function a_shared_search_opens_ready_to_change(): void
    {
        $plain = ['preacher' => 'Plain Preacher', 'series' => null, 'reference' => 'Ruth 1:1', 'content_type' => TalkType::Sermon];
        Sermon::factory()->create([...$plain, 'title' => 'Dusk Zebra Crossing']);
        Sermon::factory()->create([...$plain, 'title' => 'Dusk Quokka']);

        $this->browse(function (Browser $browser): void {
            $browser->logout()->visit('/christ/sermons?q=zebra')
                ->waitForText('Dusk Zebra Crossing')
                ->assertPathIs('/christ/talks')
                ->assertDontSee('Dusk Quokka')
                ->assertInputValue('#sermon-search', 'zebra')
                ->assertMissing('#sermon-search ~ div kbd')
                ->assertSeeIn('h1', 'Sermons')
                ->assertDontSeeIn('h1', 'zebra')
                ->assertMissing('#sermon-filters')
                ->click('[aria-label="Clear Search sermons"]')
                ->waitForText('Dusk Quokka')
                ->assertQueryStringMissing('q');
            $this->assertSearchBoxHasFocus($browser);
        });
    }

    #[Test]
    public function the_updating_message_shows_only_while_a_slow_search_is_running(): void
    {
        $plain = ['preacher' => 'Plain Preacher', 'series' => null, 'reference' => 'Ruth 1:1', 'content_type' => TalkType::Sermon];
        Sermon::factory()->create([...$plain, 'title' => 'Dusk Zebra Crossing']);
        Sermon::factory()->create([...$plain, 'title' => 'Dusk Quokka']);

        $this->browse(function (Browser $browser): void {
            $browser->logout()->visit('/christ/talks')
                ->waitForText('Dusk Quokka')
                ->assertDontSee('Updating sermons…');

            $browser->script(<<<'JS'
                const send = window.fetch;
                window.fetch = async (...request) => {
                    await new Promise((resolve) => setTimeout(resolve, 2000));
                    return send(...request);
                };
                JS);

            $browser->type('#sermon-search', 'zebra')
                ->waitForText('Updating sermons…')
                ->assertSee('Dusk Quokka')
                ->waitUntilMissingText('Dusk Quokka')
                ->waitUntilMissingText('Updating sermons…')
                ->assertSee('Dusk Zebra Crossing');
        });
    }

    private function assertSearchBoxHasFocus(Browser $browser): void
    {
        $this->assertSame('sermon-search', $browser->script('return document.activeElement.id;')[0]);
    }

    /**
     * The words a screen reader is given when the results change.
     */
    private function assertAnnounced(Browser $browser, string $message): void
    {
        $this->assertSame($message, $browser->script(<<<'JS'
            return document.querySelector('#sermon-results > [aria-live="polite"]').textContent.replace(/\s+/g, ' ').trim();
            JS)[0]);
    }
}
