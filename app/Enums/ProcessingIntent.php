<?php

declare(strict_types=1);

namespace App\Enums;

use App\Enums\Concerns\HasValues;

/**
 * What a processing run was submitted to produce, independent of its medium.
 *
 * A whole-service run is put through service detection (sections, songs, talks,
 * edges) whatever its medium; a sermon run is a recording of the sermon alone.
 * Runs recorded before the intent existed have none and resolve from their
 * medium: a livestream was always a whole service, everything else a sermon.
 */
enum ProcessingIntent: string
{
    use HasValues;

    case Sermon = 'sermon';
    case WholeService = 'whole_service';

    public static function legacyFor(MediaType $mediaType): self
    {
        return $mediaType === MediaType::Livestream ? self::WholeService : self::Sermon;
    }
}
