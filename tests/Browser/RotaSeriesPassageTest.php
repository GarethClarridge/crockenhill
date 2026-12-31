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

/** Gaps and overlaps when a sermon's passage in a series changes, in the browser (#1605). */
class RotaSeriesPassageTest extends DuskTestCase
{
    use DatabaseTruncation;

    private const string PREVIEW = '[data-rota-move=preview]';

    /** @var list<string> */
    private array $sundays = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->sundays = array_slice(RotaDateRange::upcoming()->fromToday()?->sundays() ?? [], 0, 3);
        app(AddRotaSundays::class)->execute(RotaDateRange::between($this->sundays[0], $this->sundays[2]));
        $series = RotaSeries::factory()->sermons()->create(['name' => 'Mark']);

        foreach (['Mark 1:1-8', 'Mark 1:9-13', 'Mark 1:14-20'] as $week => $passage) {
            $plan = $this->morning($week);
            $plan->update(['sermon_series' => 'Mark', 'sermon_title' => ['The messenger', 'The Son', 'The call'][$week], 'passage' => $passage]);
            RotaSeriesItem::factory()->on($plan)->create(['rota_series_id' => $series->id]);
        }
    }

    public function test_a_phone_previews_a_covered_sermon_then_accepts_and_undoes_it(): void
    {
        $this->browse(function (Browser $browser): void {
            $edit = "[data-rota-cards] button[wire\\:click='editService({$this->morning(0)->id})']";
            $browser->loginAs(User::factory()->crockenhillAdmin()->create())->resize(390, 844)->visit('/admin/rota')
                ->waitFor($edit)->click($edit)
                ->waitFor('#serviceForm-passage')
                ->type('#serviceForm-passage', 'Mark 1:1-13')
                ->press('Save')
                ->waitFor(self::PREVIEW)
                ->assertSeeIn('[data-rota-passages]', 'This sermon would now cover all of “The Son · Mark 1:9-13”.')
                ->assertRadioSelected('choices-sermon', 'mark_covered')
                ->assertSeeIn("[data-rota-move-date='{$this->sundays[1]}']", 'The call · Mark 1:14-20')
                ->assertScript('return document.querySelector("[data-rota-move] form").scrollWidth <= window.innerWidth')
                ->press('Back to the service')
                ->waitFor('#serviceForm-passage')
                ->assertInputValue('#serviceForm-passage', 'Mark 1:1-13');
            $this->assertPassages(['Mark 1:1-8', 'Mark 1:9-13', 'Mark 1:14-20']);

            $browser->press('Save')
                ->waitFor(self::PREVIEW)
                ->press('Save all of this')
                ->waitUntilMissing(self::PREVIEW)
                ->waitFor('[data-rota-last-move]')
                ->assertSeeIn('[data-rota-last-move]', 'as covered by Mark 1:1-13');
            $this->assertPassages(['Mark 1:1-13', 'Mark 1:14-20', null]);

            $browser->press('Undo this move')
                ->waitFor('[data-rota-undo]')
                ->within('[data-rota-undo]', fn (Browser $dialog) => $dialog->press('Undo this move'))
                ->waitUntilMissing('[data-rota-undo]')
                ->waitUntilMissing('[data-rota-last-move]')
                ->resize(1920, 1080);
            $this->assertPassages(['Mark 1:1-8', 'Mark 1:9-13', 'Mark 1:14-20']);
        });
    }

    public function test_a_gap_is_ignored_and_then_an_overlap_taken_up_by_keyboard_on_one_sundays_page(): void
    {
        $this->browse(function (Browser $browser): void {
            $edit = "button[wire\\:click='editService({$this->morning(0)->id})']";
            $browser->loginAs(User::factory()->crockenhillAdmin()->create())->resize(1366, 900)->visit("/admin/rota/{$this->sundays[0]}")
                ->waitFor($edit)->keys($edit, WebDriverKeys::ENTER)
                ->waitFor('#serviceForm-passage')
                ->type('#serviceForm-passage', 'Mark 1:1-5')
                ->keys('#serviceForm-passage', WebDriverKeys::ENTER)
                ->waitFor(self::PREVIEW)
                ->assertSeeIn('[data-rota-passages]', 'Mark 1:6-8 would be missed')
                ->assertSeeIn(self::PREVIEW, 'Change the next one to Mark 1:6-13')
                ->keys('#choices-sermon-start_next', WebDriverKeys::ARROW_DOWN)
                ->waitForTextIn('[data-rota-move-summary]', '1 Sunday changes')
                ->keys('#choices-sermon-leave', WebDriverKeys::ENTER)
                ->waitUntilMissing(self::PREVIEW)
                ->waitUntilMissing('[data-rota-editor]')
                ->assertMissing('[data-rota-last-move]');
            $this->assertPassages(['Mark 1:1-5', 'Mark 1:9-13', 'Mark 1:14-20']);

            $browser->keys($edit, WebDriverKeys::ENTER)
                ->waitFor('#serviceForm-passage')
                ->type('#serviceForm-passage', 'Mark 1:1-10')
                ->keys('#serviceForm-passage', WebDriverKeys::ENTER)
                ->waitFor(self::PREVIEW)
                ->assertSeeIn('[data-rota-passages]', 'Mark 1:9-10 would be in both')
                ->keys('#choices-sermon-start_next', WebDriverKeys::ENTER)
                ->waitUntilMissing(self::PREVIEW)
                ->waitFor('[data-rota-last-move]')
                ->resize(1920, 1080);
            $this->assertPassages(['Mark 1:1-10', 'Mark 1:11-13', 'Mark 1:14-20']);
        });
    }

    private function morning(int $sunday): RotaServicePlan
    {
        return RotaServicePlan::forService($this->sundays[$sunday], SermonService::Morning) ?? $this->fail('Not on the rota.');
    }

    /** @param  list<string|null>  $passages */
    private function assertPassages(array $passages): void
    {
        $this->assertSame($passages, array_map(fn (int $sunday): ?string => $this->morning($sunday)->passage, array_keys($this->sundays)));
    }
}
