<?php

declare(strict_types=1);

namespace Tests\Browser;

use App\Actions\AddRotaSundays;
use App\Data\RotaDateRange;
use App\Enums\SermonService;
use App\Models\RotaSeries;
use App\Models\RotaSeriesItem;
use App\Models\RotaServicePlan;
use App\Models\User;
use Facebook\WebDriver\WebDriverKeys;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Laravel\Dusk\Browser;
use Tests\DuskTestCase;

/** Moving a series around a one-off, and undoing it, in the browser (#1604). */
class RotaSeriesMoveTest extends DuskTestCase
{
    use DatabaseTruncation;

    private const string PREVIEW = '[data-rota-move=preview]';

    /** @var list<string> */
    private array $sundays = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->sundays = array_slice(RotaDateRange::upcoming()->fromToday()?->sundays() ?? [], 0, 6);
        app(AddRotaSundays::class)->execute(RotaDateRange::between($this->sundays[0], $this->sundays[5]));
        $series = RotaSeries::factory()->create();

        foreach (['Genesis', 'Exodus', 'Leviticus', 'Numbers', 'Deuteronomy'] as $week => $title) {
            $plan = $this->morning($week);
            $plan->update(['childrens_talk_series' => 'Books of the Bible', 'childrens_talk_subject' => $title]);
            RotaSeriesItem::factory()->on($plan)->create(['rota_series_id' => $series->id]);
        }
        $this->morning(2)->update(['childrens_talk_speaker' => 'Tam Talker']);
    }

    public function test_a_phone_previews_cancels_confirms_and_undoes_a_move(): void
    {
        $this->browse(function (Browser $browser): void {
            $edit = "[data-rota-cards] button[wire\\:click='editService({$this->morning(2)->id})']";
            $browser->loginAs(User::factory()->crockenhillAdmin()->create())->resize(390, 844)->visit('/admin/rota')
                ->waitFor($edit)->click($edit)
                ->waitFor('#serviceForm-childrensTalkTitle')
                ->keys('#serviceForm-childrensTalkSeries', [WebDriverKeys::CONTROL, 'a'], WebDriverKeys::BACKSPACE)
                ->type('#serviceForm-childrensTalkTitle', 'Mission special')
                ->press('Save')
                ->waitFor(self::PREVIEW)
                ->assertMissing('[data-rota-editor]')
                ->assertRadioSelected('choices-childrens_talk', 'move_on')
                ->assertSeeIn("[data-rota-move-date='{$this->sundays[2]}']", 'Leviticus')
                ->assertSeeIn("[data-rota-move-date='{$this->sundays[2]}']", 'Mission special')
                ->assertSeeIn("[data-rota-move-date='{$this->sundays[5]}']", 'Deuteronomy')
                ->assertScript('return document.querySelector("[data-rota-move] form").scrollWidth <= window.innerWidth')
                ->press('Back to the service')
                ->waitFor('#serviceForm-childrensTalkTitle')
                ->assertInputValue('#serviceForm-childrensTalkTitle', 'Mission special')
                ->assertMissing(self::PREVIEW);
            $this->assertTalks(['Genesis', 'Exodus', 'Leviticus', 'Numbers', 'Deuteronomy', null]);

            $browser->press('Save')
                ->waitFor(self::PREVIEW)
                ->check('#withSpeakers-childrens_talk')
                ->waitForText('Speakers who change date')
                ->assertSee('Tam Talker, from')
                ->uncheck('#withSpeakers-childrens_talk')
                ->waitUntilMissingText('Speakers who change date')
                ->press('Save all of this')
                ->waitUntilMissing(self::PREVIEW)
                ->waitFor('[data-rota-last-move]')
                ->assertMissing('[data-rota-editor]')
                ->waitUntil('document.activeElement?.hasAttribute("data-rota-last-move")')
                ->assertSeeIn('[data-rota-cards]', 'Mission special');
            $this->assertTalks(['Genesis', 'Exodus', 'Mission special', 'Leviticus', 'Numbers', 'Deuteronomy']);

            $browser->press('Undo this move')
                ->waitFor('[data-rota-undo]')
                ->assertSeeIn('[data-rota-undo]', 'Mission special → Leviticus')
                ->assertScript('return document.querySelector("[data-rota-undo] form").scrollWidth <= window.innerWidth')
                ->within('[data-rota-undo]', fn (Browser $dialog) => $dialog->press('Undo this move'))
                ->waitUntilMissing('[data-rota-undo]')
                ->waitUntilMissing('[data-rota-last-move]')
                ->assertDontSeeIn('[data-rota-cards]', 'Mission special')
                ->resize(1920, 1080);
            $this->assertTalks(['Genesis', 'Exodus', 'Leviticus', 'Numbers', 'Deuteronomy', null]);
        });
    }

    public function test_a_talk_is_postponed_and_the_move_undone_by_keyboard_on_one_sundays_page(): void
    {
        $this->browse(function (Browser $browser): void {
            $edit = "button[wire\\:click='editService({$this->morning(2)->id})']";
            $focusIsIn = fn (string $selector): string => 'document.activeElement?.closest('.json_encode($selector).') !== null';
            $browser->loginAs(User::factory()->crockenhillAdmin()->create())->resize(1366, 900)->visit("/admin/rota/{$this->sundays[2]}")
                ->waitFor($edit)
                ->keys($edit, WebDriverKeys::ENTER)
                ->waitFor("[wire\\:click=\"postpone('childrens_talk')\"]")
                ->keys("[wire\\:click=\"postpone('childrens_talk')\"]", WebDriverKeys::ENTER)
                ->waitFor(self::PREVIEW)
                ->waitUntil($focusIsIn(self::PREVIEW))
                // Down from “move on” to “keep”, and back up.
                ->keys('#choices-childrens_talk-move_on', WebDriverKeys::ARROW_DOWN)
                ->waitForTextIn('[data-rota-move-summary]', '1 has no date')
                ->waitUntil($focusIsIn(self::PREVIEW))
                ->keys('', WebDriverKeys::ESCAPE)
                ->waitUntilMissing(self::PREVIEW)
                ->waitFor('[data-rota-editor]')
                ->waitUntil($focusIsIn('[data-rota-editor]'))
                ->keys("[wire\\:click=\"postpone('childrens_talk')\"]", WebDriverKeys::ENTER)
                ->waitFor(self::PREVIEW)
                ->keys('#choices-childrens_talk-move_on', WebDriverKeys::ENTER)
                ->waitUntilMissing(self::PREVIEW)
                ->waitUntil('document.activeElement?.hasAttribute("data-rota-last-move")');
            $this->assertTalks(['Genesis', 'Exodus', null, 'Leviticus', 'Numbers', 'Deuteronomy']);

            $browser->keys('[data-rota-last-move] button', WebDriverKeys::ENTER)
                ->waitFor('[data-rota-undo]')
                ->waitUntil($focusIsIn('[data-rota-undo]'))
                ->keys('[data-rota-undo] button[type=submit]', WebDriverKeys::ENTER)
                ->waitUntilMissing('[data-rota-undo]')
                ->waitForText('Leviticus')
                ->resize(1920, 1080);
            $this->assertTalks(['Genesis', 'Exodus', 'Leviticus', 'Numbers', 'Deuteronomy', null]);
        });
    }

    private function morning(int $sunday): RotaServicePlan
    {
        return RotaServicePlan::forService($this->sundays[$sunday], SermonService::Morning) ?? $this->fail('Not on the rota.');
    }

    /** @param list<string|null> $titles */
    private function assertTalks(array $titles): void
    {
        $this->assertSame($titles, array_map(fn (int $sunday): ?string => $this->morning($sunday)->childrens_talk_subject, array_keys($this->sundays)));
    }
}
