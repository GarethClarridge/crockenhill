<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\PageArea;
use App\Models\Meeting;
use App\Models\Page;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** Visitors can ask to be invited to the next course (#1401). */
class ChristianityExploredInterestTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        foreach (['christianity-explored', 'coffee-cup'] as $slug) {
            $page = Page::factory()->create(['slug' => $slug, 'area' => PageArea::Community, 'admin' => 'no']);
            Meeting::factory()->create(['slug' => $slug, 'page_id' => $page->id]);
        }
    }

    #[Test]
    public function the_course_page_offers_an_email_to_register_interest(): void
    {
        $this->get('/community/christianity-explored')
            ->assertOk()
            ->assertSeeText('Register interest')
            ->assertSeeText('We will send you an invitation once we know the dates.')
            ->assertSeeText(config('church.email_public'))
            ->assertSee('href="mailto:'.config('church.email_public').'?subject=Christianity%20Explored"', false);
    }

    #[Test]
    public function other_meeting_pages_do_not(): void
    {
        $this->get('/community/coffee-cup')
            ->assertOk()
            ->assertDontSeeText('Register interest');
    }
}
