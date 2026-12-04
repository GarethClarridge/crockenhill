<?php

declare(strict_types=1);

namespace Tests\Feature;

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ChristmasSeoTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function christmas_page_has_correct_metadata_and_structured_data(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-29 12:00', 'Europe/London'));

        $response = $this->get(route('pages.christmas'));

        $response->assertStatus(200);

        $response->assertSee('<title>Christmas | Crockenhill Baptist Church</title>', false);
        $response->assertSee('<meta name="description" content="Join us this Christmas at Crockenhill Baptist Church: our women&#039;s Christmas event, Alternative Carols, Carols at the Chequers, Coffee Cup Carols, Carols by Candlelight and our Christmas Day service.">', false);
        $response->assertSee('<meta property="og:image" content="http://localhost/images/christmas/leaflet-2026.webp">', false);

        $response->assertSee('"@type": "WebPage"', false);
        $response->assertSee('"@type": "BreadcrumbList"', false);
        $response->assertSee('"@type": "ItemList"', false);
        $response->assertSee('"@type": "Event"', false);

        $response->assertSee('"startDate": "2026-12-05T15:00:00+00:00"', false);
        $response->assertSee('"endDate": "2026-12-05T18:00:00+00:00"', false);
        $response->assertSee('"startDate": "2026-12-13T18:00:00+00:00"', false);
        $response->assertSee('"url": "http://localhost/community/carols-in-the-chequers"', false);
        $response->assertSee('"startDate": "2026-12-16T19:30:00+00:00"', false);
        $response->assertSee('"name": "The Chequers, Crockenhill"', false);
        $response->assertSee('"startDate": "2026-12-17T10:30:00+00:00"', false);
        $response->assertSee('"startDate": "2026-12-20T18:00:00+00:00"', false);
        $response->assertSee('"startDate": "2026-12-25T10:30:00+00:00"', false);
        $response->assertSee('"@id": "http://localhost/christmas#event-carols-by-candlelight"', false);
        $response->assertSee('"description": "Carol singing at Coffee Cup."', false);

        $response->assertDontSee('2024-', false);
    }

    #[Test]
    public function christmas_page_lists_this_years_events_in_order(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-29 12:00', 'Europe/London'));

        $this->get(route('pages.christmas'))
            ->assertOk()
            ->assertSeeInOrder([
                'Christmas Holiday Hopes', 'Sat', '5', 'Dec', '3:00–6:00pm', 'At the church',
                "Our women's Christmas event, with crafts, a short talk and afternoon tea.",
                'Alternative Carols', 'Sun', '13', 'Dec', '6:00pm',
                'A service with a less traditional selection of carols.',
                'Carols at the Chequers', '7:30pm', 'The Chequers, Crockenhill',
                'Carol singing at the village pub.',
                'Coffee Cup Carols', '10:30am', 'Carol singing at',
                'Carols by Candlelight', '6:00pm', 'A service of readings and carols.',
                'Christmas Day', 'Fri', '25', 'Dec', '10:30am',
                'A 45-minute service to celebrate the birth of Jesus together.',
            ])
            ->assertSee('>Coffee Cup</a>.', false)
            ->assertSee('href="'.route('meetings.show', 'coffee-cup').'"', false)
            ->assertSee('id="event-carols-at-the-chequers"', false)
            ->assertSee('href="'.route('meetings.show', 'carols-in-the-chequers').'"', false)
            ->assertSee('alt="great"', false)
            ->assertDontSee('Eynsford Road, Crockenhill, BR8 8JS</p>', false)
            ->assertDontSee('Sign up');
    }

    #[Test]
    public function holiday_hopes_page_is_linked_and_shows_the_event_details(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-05 14:30', 'Europe/London'));

        $eventUrl = route('pages.christmas-holiday-hopes');

        $this->get(route('pages.christmas'))
            ->assertOk()
            ->assertSee('href="'.$eventUrl.'"', false);

        $this->get(route('home'))
            ->assertOk()
            ->assertSee('href="'.$eventUrl.'" wire:navigate', false);

        $this->get($eventUrl)
            ->assertOk()
            ->assertSee('Christmas Holiday Hopes')
            ->assertSee('Saturday 5 December 2026')
            ->assertSee('3:00–6:00pm')
            ->assertSee('Helen Lodge')
            ->assertSee('Finding hope that doesn’t fade')
            ->assertSee('Directions and parking')
            ->assertDontSee('booking')
            ->assertDontSee('Sign up');
    }

    #[Test]
    public function holiday_hopes_page_redirects_after_the_event_day(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-06 00:01', 'Europe/London'));

        $this->get(route('pages.christmas-holiday-hopes'))->assertRedirect(route('pages.christmas'));
        $this->get(route('pages.christmas'))->assertDontSee('Christmas Holiday Hopes');
        $this->get(route('home'))->assertDontSee('Christmas Holiday Hopes');
    }

    #[Test]
    public function an_event_stays_listed_on_its_own_day_and_leaves_the_day_after(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-13 21:00', 'Europe/London'));
        $this->get(route('pages.christmas'))->assertSee('id="event-alternative-carols"', false);

        $this->travelTo(CarbonImmutable::parse('2026-12-14 00:05', 'Europe/London'));
        $this->get(route('pages.christmas'))
            ->assertDontSee('id="event-alternative-carols"', false)
            ->assertDontSee('/christmas#event-alternative-carols', false)
            ->assertSee('/christmas#event-carols-at-the-chequers', false)
            ->assertSee('id="event-carols-at-the-chequers"', false);
    }

    #[Test]
    public function christmas_page_says_the_services_have_finished_once_every_event_has_passed(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-26 09:00', 'Europe/London'));

        $this->get(route('pages.christmas'))
            ->assertOk()
            ->assertSee('Our Christmas services have finished for this year.')
            ->assertDontSee('id="event-christmas-day"', false)
            ->assertDontSee('"@type": "Event"', false);
    }
}
