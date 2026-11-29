<?php

declare(strict_types=1);

namespace App\Support;

use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * This year's Christmas events, shown on /christmas and in the home page banner.
 *
 * Copied from the "Christmas services" notice in the cbc-screens repository; update both together
 * each year. An event stays listed until the end of its own day, as it does on the screens, so the
 * home page banner disappears by itself once the last event has passed.
 */
final class ChristmasEvents
{
    private const string TIMEZONE = 'Europe/London';

    /**
     * @var list<array{name: string, start: string, location?: string}>
     */
    private const array EVENTS = [
        ['name' => 'Alternative Carols', 'start' => '2026-12-13 18:00'],
        ['name' => 'Carols at the Chequers', 'start' => '2026-12-16 19:30', 'location' => 'The Chequers, Crockenhill'],
        ['name' => 'Coffee Cup Carols', 'start' => '2026-12-17 10:30'],
        ['name' => 'Carols by Candlelight', 'start' => '2026-12-20 18:00'],
        ['name' => 'Christmas Day', 'start' => '2026-12-25 10:30'],
    ];

    /**
     * @return list<array{name: string, slug: string, start: CarbonImmutable, location: string|null}>
     */
    public static function all(): array
    {
        return array_map(static fn (array $event): array => [
            'name' => $event['name'],
            'slug' => Str::slug($event['name']),
            'start' => CarbonImmutable::parse($event['start'], self::TIMEZONE),
            'location' => $event['location'] ?? null,
        ], self::EVENTS);
    }

    /**
     * Events whose day has not yet ended in UK time.
     *
     * @return list<array{name: string, slug: string, start: CarbonImmutable, location: string|null}>
     */
    public static function upcoming(): array
    {
        $today = CarbonImmutable::now(self::TIMEZONE)->startOfDay();

        return array_values(array_filter(
            self::all(),
            static fn (array $event): bool => $event['start']->startOfDay()->greaterThanOrEqualTo($today),
        ));
    }
}
