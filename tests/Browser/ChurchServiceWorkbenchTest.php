<?php

declare(strict_types=1);

namespace Tests\Browser;

use App\Enums\SermonService;
use App\Enums\ServiceSectionType;
use App\Models\ChurchService;
use App\Models\ChurchServiceItem;
use App\Models\MediaProcessingLog;
use App\Models\Sermon;
use App\Models\User;
use Facebook\WebDriver\WebDriverKeys;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Laravel\Dusk\Browser;
use PHPUnit\Framework\Attributes\Test;
use Tests\DuskTestCase;

/**
 * The service review screen's own actions: the plan editor, the technical details and the upload
 * deletion they hold (docs/plans/SERVICE-WORKBENCH-REDESIGN-2026-07-23.md, delivery 2).
 */
class ChurchServiceWorkbenchTest extends DuskTestCase
{
    use DatabaseTruncation;

    private const string DELETE_QUESTION = 'Delete this livestream upload? This will remove the processing run, projected service items, and any sermons or assets created from it.';

    #[Test]
    public function an_admin_can_edit_and_save_the_plan(): void
    {
        $service = $this->service('2026-03-01');
        $this->plannedItem($service, 1, 'Welcome');
        $this->plannedItem($service, 2, 'Closing prayer');

        $this->browse(function (Browser $browser) use ($service): void {
            $browser->loginAs(User::factory()->crockenhillAdmin()->create())
                ->visit("/admin/services/{$service->id}")
                ->waitForText('Order of service')
                ->press('Edit plan')
                ->waitFor('#form-items-1-title')
                ->assertInputValue('#form-items-0-title', 'Welcome')
                ->type('#form-items-0-title', 'Welcome and notices')
                ->press('Add item')
                ->waitFor('#form-items-2-title')
                // A new item starts as a song; the catalogue hint goes once the server has the new type.
                ->select('#form-items-2-section_type', ServiceSectionType::BibleReading->value)
                ->waitUntilMissingText('Search the song catalogue')
                ->type('#form-items-2-title', 'Psalm 23')
                ->press('Save plan')
                ->waitForText('Service updated')
                ->waitUntilMissing('#edit-plan-heading')
                ->assertSeeIn('#service-record', 'Welcome and notices')
                ->assertSeeIn('#service-record', 'Psalm 23')
                ->assertSee('Edit plan');
        });

        $this->assertSame([
            [1, 'Welcome and notices'],
            [2, 'Closing prayer'],
            [3, 'Psalm 23'],
        ], $service->items()->orderBy('position')->get()
            ->map(fn (ChurchServiceItem $item): array => [$item->position, $item->title])->all());
        $this->assertSame(
            ServiceSectionType::BibleReading,
            $service->items()->where('position', 3)->sole()->semanticSectionType(),
        );
    }

    #[Test]
    public function the_technical_details_open_and_close_from_the_keyboard(): void
    {
        $service = $this->service('2026-03-08');
        $run = $this->upload($service);
        $details = "#processing-run-{$run->id} > details:last-of-type";

        $this->browse(function (Browser $browser) use ($service, $run, $details): void {
            $browser->loginAs(User::factory()->crockenhillAdmin()->create())
                ->visit("/admin/services/{$service->id}")
                ->waitFor("{$details} > summary")
                ->assertSeeIn("{$details} > summary", 'Technical processing details')
                ->assertDontSee($run->processing_id);

            // Tab on from the page's first action, so the test fails if the keyboard cannot get there.
            $browser->script("[...document.querySelectorAll('button')].find(button => button.textContent.includes('Edit plan')).focus()");
            for ($presses = 0; $presses < 20 && ! $this->hasFocus($browser, "{$details} > summary"); $presses++) {
                $this->pressKey($browser, WebDriverKeys::TAB);
            }

            $browser->assertFocused("{$details} > summary");
            $this->pressKey($browser, WebDriverKeys::ENTER);
            $browser->waitFor("{$details}[open]")
                ->waitForText($run->processing_id)
                ->assertSeeIn($details, 'Delete upload')
                ->assertFocused("{$details} > summary");

            $this->pressKey($browser, WebDriverKeys::SPACE);
            $browser->waitUntilMissing("{$details}[open]")
                ->assertDontSee($run->processing_id);
        });
    }

    #[Test]
    public function confirming_a_deletion_removes_only_that_upload(): void
    {
        $service = $this->service('2026-03-15');
        $this->plannedItem($service, 1, 'Welcome');
        $run = $this->upload($service);
        $sermon = Sermon::factory()->fromLivestream()->create(['livestream_processing_id' => $run->processing_id]);
        $projected = ChurchServiceItem::factory()->livestream()->create([
            'church_service_id' => $service->id,
            'position' => 2,
            'title' => 'Sermon',
            'livestream_processing_id' => $run->processing_id,
        ]);
        $otherRun = $this->upload($this->service('2026-03-22'));
        $otherSermon = Sermon::factory()->fromLivestream()->create(['livestream_processing_id' => $otherRun->processing_id]);

        $this->browse(function (Browser $browser) use ($service, $run): void {
            $this->askToDelete($browser, $service, $run)
                ->acceptDialog()
                ->waitForText('Broken livestream upload deleted. Removed 1 sermon and 1 projected item.')
                ->waitUntilMissing("#processing-run-{$run->id}")
                ->assertPathIs("/admin/services/{$service->id}")
                ->assertSeeIn('#service-record', 'Welcome');
        });

        $this->assertModelMissing($run);
        $this->assertModelMissing($sermon);
        $this->assertModelMissing($projected);
        $this->assertSame(['Welcome'], $service->items()->pluck('title')->all());
        $this->assertModelExists($otherRun);
        $this->assertModelExists($otherSermon);
    }

    #[Test]
    public function cancelling_a_deletion_keeps_the_upload(): void
    {
        $service = $this->service('2026-03-15');
        $run = $this->upload($service);
        $sermon = Sermon::factory()->fromLivestream()->create(['livestream_processing_id' => $run->processing_id]);

        $this->browse(function (Browser $browser) use ($service, $run): void {
            $this->askToDelete($browser, $service, $run)
                ->dismissDialog()
                // A later action's answer shows that no deletion was sent ahead of it.
                ->press('Edit plan')
                ->waitFor('#edit-plan-heading')
                ->assertPresent("#processing-run-{$run->id}")
                ->assertDontSee('Broken livestream upload deleted');
        });

        $this->assertModelExists($run);
        $this->assertModelExists($sermon);
    }

    /** Open the upload's technical details and press Delete, leaving the browser's question open. */
    private function askToDelete(Browser $browser, ChurchService $service, MediaProcessingLog $run): Browser
    {
        $details = "#processing-run-{$run->id} > details:last-of-type";

        return $browser->loginAs(User::factory()->crockenhillAdmin()->create())
            ->visit("/admin/services/{$service->id}")
            ->waitFor("{$details} > summary")
            ->click("{$details} > summary")
            ->waitForText('Delete upload')
            ->within($details, fn (Browser $panel) => $panel->press('Delete upload'))
            ->waitForDialog()
            ->assertDialogOpened(self::DELETE_QUESTION);
    }

    private function hasFocus(Browser $browser, string $selector): bool
    {
        return $browser->script("return document.activeElement === document.querySelector('{$selector}')")[0] === true;
    }

    /** Send a key to whatever has focus, as a keyboard does. */
    private function pressKey(Browser $browser, string $key): void
    {
        $browser->driver->getKeyboard()->sendKeys($key);
    }

    private function service(string $date): ChurchService
    {
        return ChurchService::factory()->create(['date' => $date, 'service' => SermonService::Morning->value]);
    }

    private function upload(ChurchService $service): MediaProcessingLog
    {
        return MediaProcessingLog::factory()->livestream()->completed()->create(['church_service_id' => $service->id]);
    }

    private function plannedItem(ChurchService $service, int $position, string $title): ChurchServiceItem
    {
        return ChurchServiceItem::factory()->create([
            'church_service_id' => $service->id,
            'position' => $position,
            'title' => $title,
            'source_title' => null,
            'openlp_search_title' => null,
            'metadata' => null,
        ]);
    }
}
