<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Which places in the calendar may be named in a notice. Some meetings are in homes, so a place is
 * named only when it is plainly the church or another public building.
 */
final class CalendarPlace
{
    /** Ways of writing the church itself, or a room in it. */
    private const string AT_CHURCH = '/crockenhill baptist church|\bbr8 ?8js\b'
        .'|^(?:the |our )?(?:crockenhill )?(?:church|main|small|large|back|front|side|upper|lower|upstairs|downstairs)? ?(?:church|hall|room|lounge|building|foyer|kitchen)$/i';

    private const string STREET = '(?:road|rd|lane|ln|street|avenue|ave|close|drive|gardens|crescent|terrace|grove|mews|way)';

    /** "Church Hall Road" is a street, not a hall. */
    private const string PUBLIC_BUILDING = '/\b(?:(?:baptist|parish|free|methodist|evangelical|community) church|(?:church|village|community) (?:hall|centre))\b(?! '.self::STREET.'\b)/i';

    /** A house number and street, with any "at" before it, or a postcode. */
    private const string ADDRESS = '/(?:[\s,–-]*(?:\bat|@)\s+)?\b\d+[a-z]?,?\s+(?:[\p{L}\'’-]+\s+){1,3}'.self::STREET.'\b|\b[a-z]{1,2}\d[a-z\d]?\s*\d[a-z]{2}\b/iu';

    public static function isAtChurch(string $location): bool
    {
        return preg_match(self::AT_CHURCH, trim($location)) === 1;
    }

    public static function isPublicBuilding(string $location): bool
    {
        return preg_match(self::PUBLIC_BUILDING, $location) === 1;
    }

    /** The place as it is read out, without its postcode or street number, or null if it may be a home. */
    public static function named(string $location): ?string
    {
        if (self::isAtChurch($location)) {
            return 'the church';
        }

        $parts = array_filter(
            array_map(trim(...), explode(',', $location)),
            fn (string $part): bool => preg_match('/\d|^(?:uk|united kingdom)?$/i', $part) !== 1,
        );
        $place = implode(', ', $parts);

        return self::isPublicBuilding($place) ? $place : null;
    }

    public static function withoutAddress(string $title): string
    {
        return trim((string) preg_replace(self::ADDRESS, '', $title), " \t,-–");
    }
}
