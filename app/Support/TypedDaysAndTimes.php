<?php

declare(strict_types=1);

namespace App\Support;

/** Finds weekdays and clock times typed in a page, which do not change when the calendar does. */
final class TypedDaysAndTimes
{
    private const string WEEKDAY = '\b(?:mon|tues|wednes|thurs|fri|satur|sun)days?\b';

    /** A bare "3:16" is more likely a Bible verse, so without am or pm it needs a word such as "at" before it. */
    private const string CLOCK = '\b\d{1,2}(?:[:.]\d{2})?\s?[ap]\.?m\b|\b\d{1,2}\s?o[\'’]clock\b|\b(?:at|from|until|till|by|before|after)\s+\K(?:[01]?\d|2[0-3]):[0-5]\d\b';

    /** Where a link goes, which visitors do not read. */
    private const string LINK_TARGET = '/\]\([^)]*\)|\b(?:href|src)\s*=\s*(?:"[^"]*"|\'[^\']*\')|https?:\/\/\S+/i';

    /** What to tell whoever saved the text, or null when it has no day or time in it. */
    public static function reminder(string ...$texts): ?string
    {
        $text = (string) preg_replace(self::LINK_TARGET, ' ', implode("\n", $texts));
        preg_match_all('/'.self::WEEKDAY.'|'.self::CLOCK.'/iu', $text, $matches);
        $found = collect($matches[0])->unique(fn (string $match): string => mb_strtolower($match))->take(3)->map(fn (string $match): string => "“{$match}”");

        return $found->isEmpty()
            ? null
            : "This page says {$found->join(', ', ' and ')}. A day or time typed here does not change when the calendar does.";
    }
}
