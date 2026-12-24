<?php

declare(strict_types=1);

namespace App\Services\ChurchService\OutputEdges\SongEnds;

use App\Services\ChurchService\OutputEdges\EdgeTimings;

/** How long a song's sound fades to its cut. */
class SongFade
{
    private const SONG_END_FADE_MAX = 4.0;

    /** The fade of a song's sound ending at its cut: the gap from the last sung sound, bounded. */
    public function length(float $cut, float $lastSound): float
    {
        return round(min(self::SONG_END_FADE_MAX, max(EdgeTimings::SONG_END_FADE_MIN, $cut - $lastSound)), 3);
    }
}
