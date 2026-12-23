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

            $browser->loginAs($user)->resize(1280, 1000)->visit('/christ/talks');
            $this->assertHeadBecomes($browser, 'Sermons', $archive, '/christ/talks');

            $browser->press('Filter sermons')
                ->waitFor('#sermon-filters')
                ->pause(400)
                ->select('[wire\\:model\\.live="seriesFilter"]', $series);
            $this->assertHeadBecomes($browser, $series.' | Sermons', $inSeries, '/christ/talks?series=Law & "Grace"');

            $browser->scrollIntoView('@nextPage.after')->click('@nextPage.after');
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
}
