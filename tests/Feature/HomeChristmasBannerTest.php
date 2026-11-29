<?php

declare(strict_types=1);

namespace Tests\Feature;

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class HomeChristmasBannerTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function home_page_shows_the_christmas_banner_with_the_remaining_events(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-15 12:00', 'Europe/London'));

        $this->get(route('home'))
            ->assertOk()
            ->assertSee('id="christmas-banner-heading"', false)
            ->assertSee('alt="great"', false)
            ->assertSee('href="'.route('pages.christmas').'"', false)
            ->assertDontSee('Alternative Carols')
            ->assertSeeInOrder([
                'Carols at the Chequers', 'Wed 16 Dec, 7:30pm',
                'Coffee Cup Carols', 'Thu 17 Dec, 10:30am',
                'Carols by Candlelight', 'Sun 20 Dec, 6:00pm',
                'Christmas Day', 'Fri 25 Dec, 10:30am',
            ]);
    }

    #[Test]
    public function home_page_banner_shows_the_womens_event_and_links_the_chequers_carols(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-29 12:00', 'Europe/London'));

        $this->get(route('home'))
            ->assertOk()
            ->assertSeeInOrder([
                'Christmas Holiday Hopes', 'Sat 5 Dec, 3:00–6:00pm',
                'Alternative Carols', 'Sun 13 Dec, 6:00pm',
            ])
            ->assertDontSee('afternoon tea')
            ->assertSee('href="'.route('meetings.show', 'carols-in-the-chequers').'"', false);
    }

    #[Test]
    public function home_page_drops_the_banner_once_christmas_day_has_passed(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-26 09:00', 'Europe/London'));

        $this->get(route('home'))
            ->assertOk()
            ->assertDontSee('christmas-banner-heading', false)
            ->assertSee('Welcome');
    }
}
