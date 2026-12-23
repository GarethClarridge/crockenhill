<?php

declare(strict_types=1);

namespace App\Services\Media\Thumbnail;

use Illuminate\Support\Str;

final class ThumbnailSeriesPalette
{
    private const array GROUNDS = ['#145557', '#16324F', '#4A2145', '#6B0F1A', '#7E2E16', '#6E4E0E', '#2C5532'];

    public const string INK = '#F7F2E8';

    public static function key(?string $series): string
    {
        return Str::lower(Str::squish($series ?? ''));
    }

    public static function background(?string $series): string
    {
        $key = self::key($series);

        // Content-derived rather than row-order-dependent, so workers and re-renders agree.
        $index = $key === '' ? 0 : (int) (hexdec(substr(hash('sha256', $key), 0, 7)) % count(self::GROUNDS));

        return self::GROUNDS[$index];
    }
}
