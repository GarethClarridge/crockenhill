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
     * `meeting` is the slug of a meeting whose page the event's title links to. `noteLink` turns the
     * first occurrence of `text` in the note into a link to that meeting's page.
     *
     * @var list<array{name: string, start: string, end?: string, note: string, noteLink?: array{text: string, meeting: string}, location?: string, meeting?: string}>
     */
    private const array EVENTS = [
        [
            'name' => 'Christmas Holiday Hopes',
            'start' => '2026-12-05 15:00',
            'end' => '2026-12-05 18:00',
            'note' => "Our women's Christmas event, with crafts, a short talk and afternoon tea.",
        ],
        [
            'name' => 'Alternative Carols',
            'start' => '2026-12-13 18:00',
            'note' => 'A service with a less traditional selection of carols.',
        ],
        [
            'name' => 'Carols at the Chequers',
            'start' => '2026-12-16 19:30',
            'note' => 'Carol singing at the village pub.',
            'location' => 'The Chequers, Crockenhill',
            'meeting' => 'carols-in-the-chequers',
        ],
        [
            'name' => 'Coffee Cup Carols',
            'start' => '2026-12-17 10:30',
            'note' => 'Carol singing at Coffee Cup.',
            'noteLink' => ['text' => 'Coffee Cup', 'meeting' => 'coffee-cup'],
        ],
        [
            'name' => 'Carols by Candlelight',
            'start' => '2026-12-20 18:00',
            'note' => 'A service of readings and carols.',
        ],
        [
            'name' => 'Christmas Day',
            'start' => '2026-12-25 10:30',
            'note' => 'A 45-minute service to celebrate the birth of Jesus together.',
        ],
    ];

    /**
     * @return list<array{name: string, slug: string, start: CarbonImmutable, end: CarbonImmutable|null, time: string, note: string, noteLink: array{text: string, meeting: string}|null, location: string|null, meeting: string|null}>
     */
    public static function all(): array
    {
        return array_values(array_map(static function (array $event): array {
            $start = CarbonImmutable::parse($event['start'], self::TIMEZONE);
            $end = isset($event['end']) ? CarbonImmutable::parse($event['end'], self::TIMEZONE) : null;

            return [
                'name' => $event['name'],
                'slug' => Str::slug($event['name']),
                'start' => $start,
                'end' => $end,
                'time' => self::timeLabel($start, $end),
                'note' => $event['note'],
                'noteLink' => $event['noteLink'] ?? null,
                'location' => $event['location'] ?? null,
                'meeting' => $event['meeting'] ?? null,
            ];
        }, self::EVENTS));
    }

    /**
     * Events whose day has not yet ended in UK time.
     *
     * @return list<array{name: string, slug: string, start: CarbonImmutable, end: CarbonImmutable|null, time: string, note: string, noteLink: array{text: string, meeting: string}|null, location: string|null, meeting: string|null}>
     */
    public static function upcoming(): array
    {
        $today = CarbonImmutable::now(self::TIMEZONE)->startOfDay();

        return array_values(array_filter(
            self::all(),
            static fn (array $event): bool => $event['start']->startOfDay()->greaterThanOrEqualTo($today),
        ));
    }

    /**
     * "6:00pm", or "3:00–6:00pm" when the event has an end time (both ends shown with am/pm if they differ).
     */
    private static function timeLabel(CarbonImmutable $start, ?CarbonImmutable $end): string
    {
        if ($end === null) {
            return $start->format('g:ia');
        }

        $startFormat = $start->format('a') === $end->format('a') ? 'g:i' : 'g:ia';

        return $start->format($startFormat).'–'.$end->format('g:ia');
    }
}
