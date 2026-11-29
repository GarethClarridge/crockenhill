<?php

declare(strict_types=1);

namespace Tests\Unit\Support;

use App\Support\ChristmasEvents;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ChristmasEventsTest extends TestCase
{
    #[Test]
    public function it_lists_this_years_events_in_uk_time_with_slugs(): void
    {
        $events = ChristmasEvents::all();

        $this->assertSame(
            ['alternative-carols', 'carols-at-the-chequers', 'coffee-cup-carols', 'carols-by-candlelight', 'christmas-day'],
            array_column($events, 'slug'),
        );
        $this->assertSame('2026-12-16T19:30:00+00:00', $events[1]['start']->toIso8601String());
        $this->assertSame('The Chequers, Crockenhill', $events[1]['location']);
        $this->assertNull($events[0]['location']);
    }

    #[Test]
    public function an_event_stays_upcoming_until_the_end_of_its_own_day(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-13 23:59', 'Europe/London'));
        $this->assertSame('alternative-carols', ChristmasEvents::upcoming()[0]['slug']);

        $this->travelTo(CarbonImmutable::parse('2026-12-14 00:00', 'Europe/London'));
        $this->assertSame('carols-at-the-chequers', ChristmasEvents::upcoming()[0]['slug']);
    }

    #[Test]
    public function nothing_is_upcoming_once_christmas_day_has_passed(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-25 23:00', 'Europe/London'));
        $this->assertCount(1, ChristmasEvents::upcoming());

        $this->travelTo(CarbonImmutable::parse('2026-12-26 00:00', 'Europe/London'));
        $this->assertSame([], ChristmasEvents::upcoming());
    }
}
