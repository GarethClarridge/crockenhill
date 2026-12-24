<?php

declare(strict_types=1);

namespace Tests\Browser;

use App\Enums\PageArea;
use App\Models\Page;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Laravel\Dusk\Browser;
use PHPUnit\Framework\Attributes\Test;
use Tests\DuskTestCase;

class SiteSearchTest extends DuskTestCase
{
    use DatabaseTruncation;

    protected function setUp(): void
    {
        parent::setUp();

        Page::factory()->create([
            'heading' => 'Dusk baptism page',
            'slug' => 'dusk-baptism',
            'area' => PageArea::Church,
            'navigation' => false,
        ]);
    }

    #[Test]
    public function a_visitor_on_a_computer_goes_from_the_menu_to_a_result(): void
    {
        // Clicked by script for the reason given in NavigationTest: the browser in CI often
        // refuses to grow wide enough to show the desktop menu.
        $this->browse(function (Browser $browser): void {
            $browser->logout()->resize(1280, 800)->visit('/')
                ->tap(fn (Browser $page) => $page->script("document.querySelector('nav[aria-label=\"Main navigation\"] a[href=\"/search\"]').click()"));

            $this->findBaptismPage($browser);
        });
    }

    #[Test]
    public function a_visitor_on_a_phone_goes_from_the_menu_to_a_result(): void
    {
        $this->browse(function (Browser $browser): void {
            $browser->logout()->resize(375, 812)->visit('/')
                ->click('button[aria-controls="mobile-menu"]')
                ->waitFor('#mobile-menu a[href="/search"]')
                ->click('#mobile-menu a[href="/search"]');

            $this->findBaptismPage($browser);
        });
    }

    private function findBaptismPage(Browser $browser): void
    {
        $browser->waitForLocation('/search')
            ->waitFor('#site-search')
            ->type('#site-search', 'dusk baptism')
            ->waitForLink('Dusk baptism page')
            ->assertQueryStringHas('q', 'dusk baptism')
            ->clickLink('Dusk baptism page')
            ->waitForLocation('/church/dusk-baptism')
            ->assertPathIs('/church/dusk-baptism');
    }
}
