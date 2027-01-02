<?php

declare(strict_types=1);

namespace Tests\Integration\Presenters;

use App\Enums\CalendarEventStatus;
use App\Enums\PageArea;
use App\Models\CalendarEvent;
use App\Models\Meeting;
use App\Models\Page;
use App\Presenters\RelatedPagePresenter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class RelatedPagePresenterTest extends TestCase
{
    use RefreshDatabase;

    private RelatedPagePresenter $presenter;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        $this->presenter = app(RelatedPagePresenter::class);
    }

    #[Test]
    public function it_returns_presented_links_in_slug_order_for_an_area(): void
    {
        Page::factory()->create(['area' => PageArea::Church, 'slug' => 'beta', 'admin' => 'no']);
        Page::factory()->create(['area' => PageArea::Church, 'slug' => 'alpha', 'admin' => 'no']);
        Page::factory()->create(['area' => PageArea::Community, 'slug' => 'gamma', 'admin' => 'no']);

        $results = $this->presenter->ordered('church', null, null);

        $this->assertSame(['alpha', 'beta'], $results->pluck('slug')->all());
    }

    #[Test]
    public function it_excludes_requested_slugs_and_admin_pages(): void
    {
        Page::factory()->create(['area' => PageArea::Church, 'slug' => 'alpha', 'admin' => 'no']);
        Page::factory()->create(['area' => PageArea::Church, 'slug' => 'beta', 'admin' => 'no']);
        Page::factory()->create(['area' => PageArea::Church, 'slug' => 'gamma', 'admin' => 'no']);
        Page::factory()->create(['area' => PageArea::Church, 'slug' => 'private', 'admin' => 'yes']);

        $results = $this->presenter->ordered(
            linkArea: 'church',
            slugToExclude: 'alpha',
            secondSlugToExclude: 'beta',
            excludeAdminPages: true,
            extraExcludedSlugs: ['gamma'],
        );

        $this->assertCount(0, $results);
    }

    #[Test]
    public function it_returns_an_empty_collection_for_an_empty_area(): void
    {
        $this->assertCount(0, $this->presenter->ordered('', null, null));
        $this->assertCount(0, $this->presenter->random('', null, null));
    }

    #[Test]
    public function it_limits_random_links(): void
    {
        Page::factory()->count(10)->create(['area' => PageArea::Church, 'admin' => 'no']);

        $results = $this->presenter->random('church', null, null, false, [], 3);

        $this->assertCount(3, $results);
    }

    #[Test]
    public function it_offers_visitors_the_preferred_pages_first_and_the_rest_by_slug(): void
    {
        $this->createPages(PageArea::Church, ['members-handbook', 'history', 'links', 'pastor', 'find-us', 'what-we-believe']);

        $expected = ['find-us', 'what-we-believe', 'pastor', 'history', 'links', 'members-handbook'];

        $this->assertSame($expected, $this->visitorSlugs('church', limit: null));
        $this->assertSame($expected, $this->visitorSlugs('church', limit: null));
        $this->assertSame(['find-us', 'what-we-believe', 'pastor', 'history', 'links'], $this->visitorSlugs('church'));
    }

    #[Test]
    public function it_offers_visitors_neither_policies_nor_admin_pages_nor_the_current_page(): void
    {
        $this->createPages(PageArea::Church, [
            'find-us',
            'pastor',
            'policies',
            'privacy-notice',
            'data-protection-complaints-process',
            'safeguarding-policy',
            'members-handbook',
        ]);
        Page::factory()->create(['area' => PageArea::Church, 'slug' => 'private', 'admin' => 'yes']);

        $this->assertSame(['pastor', 'members-handbook'], $this->visitorSlugs('church', 'find-us'));
    }

    #[Test]
    public function it_offers_a_seasonal_page_only_while_it_has_a_confirmed_upcoming_event(): void
    {
        $this->travelTo('2027-01-15 09:00:00');
        $this->createPages(PageArea::Community, ['carols-in-the-chequers']);
        $meeting = Meeting::factory()->create(['slug' => 'carols-in-the-chequers']);

        $this->assertSame([], $this->visitorSlugs('community'));

        CalendarEvent::factory()->forMeeting($meeting)->past()->create();
        CalendarEvent::factory()->forMeeting($meeting)->upcoming()->create(['status' => CalendarEventStatus::Cancelled]);

        $this->assertSame([], $this->visitorSlugs('community'));

        CalendarEvent::factory()->forMeeting($meeting)->upcoming()->create(['status' => CalendarEventStatus::Confirmed]);

        $this->assertSame(['carols-in-the-chequers'], $this->visitorSlugs('community'));
    }

    /**
     * @param  list<string>  $slugs
     */
    private function createPages(PageArea $area, array $slugs): void
    {
        foreach ($slugs as $slug) {
            Page::factory()->create(['area' => $area, 'slug' => $slug, 'admin' => 'no']);
        }
    }

    /**
     * @return list<string>
     */
    private function visitorSlugs(string $area, ?string $currentSlug = null, ?int $limit = 5): array
    {
        return $this->presenter->forVisitors($area, $currentSlug, $limit)->pluck('slug')->all();
    }
}
