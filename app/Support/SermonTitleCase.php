<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Str;

/**
 * Title casing for sermon and talk titles cut from filenames.
 *
 * `Str::title()` treats the letters after a number as the start of a word, so
 * "28th June" comes out as "28Th June". Every place that title-cases a filename
 * goes through here.
 */
final class SermonTitleCase
{
    public static function fromFilename(string $title): string
    {
        return self::lowercaseOrdinals(Str::title($title));
    }

    /**
     * Lowercase the suffix of "1St", "2Nd", "3Rd" and "28Th".
     *
     * Only the mixed-case form that `Str::title()` produces: a title typed in
     * capitals is left as the person typed it.
     */
    public static function lowercaseOrdinals(string $title): string
    {
        return preg_replace_callback(
            '/\b(\d+)(St|Nd|Rd|Th)\b/u',
            static fn (array $matches): string => $matches[1].strtolower($matches[2]),
            $title,
        ) ?? $title;
    }
}
