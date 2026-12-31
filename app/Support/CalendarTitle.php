<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Reads whether a calendar event's title says that its meeting is off. The one rule for every meeting
 * and service: a word such as "cancelled" is not enough, as in "Baby Talk cancelled?".
 */
final class CalendarTitle
{
    /** A title that leaves it unclear whether, when or where the meeting is on, unless it says plainly that it is off. */
    private const string UNCLEAR = '/\?|\b(?:cancel\w*|no|not|off|postponed|tbc|tba|to be (?:confirmed|arranged|decided)|provisional(?:ly)?|possibl[ey]|maybe|perhaps)\b/i';

    /** A date, or a reason, which does not change what comes before it. */
    private const string DATE = '/\b\d{1,2}(?:st|nd|rd|th)? (?:january|february|march|april|may|june|july|august|september|october|november|december)(?: \d{4})?\b/';

    private const string REASON = '/\b(?:due to|because|owing to)\b.*$/';

    /** Words that can sit beside "no" or "cancelled" without changing the meaning. */
    private const array FILLER = ['the', 'is', 'are', 'a', 'on', 'and', 'or', 'this', 'week', 'today', 'tonight', 'meeting', 'morning', 'afternoon', 'evening',
        'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'];

    /**
     * Whether the title says only that the meeting is off: "No Baby Talk", "Coffee Cup cancelled due to snow".
     *
     * @param  list<string>  $names  What the meeting is called, the longest first
     */
    public static function saysItIsOff(string $title, array $names): bool
    {
        $words = self::words($title);
        if (str_contains($title, '?') || str_contains(" {$words} ", ' is on ')) {
            return false;
        }

        foreach ([...array_map(fn (string $name): string => preg_quote(self::words($name), '/'), $names), 'group \d+'] as $name) {
            $words = (string) preg_replace("/\\b{$name}\\b/", ' ', $words);
        }
        $words = (string) preg_replace([self::DATE, self::REASON], ' ', $words);
        $left = array_values(array_diff(explode(' ', self::words($words)), self::FILLER, ['']));

        return in_array($left, [['no'], ['cancelled'], ['canceled']], true);
    }

    /** Whether the title raises a doubt. Ask `saysItIsOff()` first: a plain cancellation is no doubt. */
    public static function isUnclear(string $title): bool
    {
        return preg_match(self::UNCLEAR, $title) === 1;
    }

    /** What the meeting is called, once the words that cancel it, a date and any reason are taken out. */
    public static function withoutCancellation(string $title): string
    {
        $name = (string) preg_replace([self::REASON.'i', self::DATE.'i', '/\b(?:no|cancell?ed)\b/i', '/[(\[]\s*[)\]]/'], ' ', $title);
        $name = (string) preg_replace(['/\s+/', '/^[\s\p{P}]+|[\s\p{P}]+$/u', '/\s(?:is|are)$/i'], [' ', '', ''], $name);

        return trim($name);
    }

    private static function words(string $text): string
    {
        return trim((string) preg_replace('/[^a-z0-9]+/', ' ', mb_strtolower($text)));
    }
}
