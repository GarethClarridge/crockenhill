<?php

declare(strict_types=1);

namespace App\Support;

/** An array read from JSON or metadata, typed as the string-keyed object it was written as. */
final class StringKeyedArray
{
    /**
     * @param  array<array-key, mixed>  $value
     * @return array<string, mixed>
     */
    public static function from(array $value): array
    {
        $typed = [];

        foreach ($value as $key => $item) {
            $typed[(string) $key] = $item;
        }

        return $typed;
    }
}
