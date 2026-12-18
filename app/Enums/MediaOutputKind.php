<?php

declare(strict_types=1);

namespace App\Enums;

use App\Enums\Concerns\HasValues;

/**
 * The playable media a publication is cut as. Decided before rendering from the
 * source's probed capabilities, never inferred afterwards from a missing file.
 */
enum MediaOutputKind: string
{
    use HasValues;

    case Audio = 'audio';
    case Video = 'video';
    case None = 'none';

    public function hasVideo(): bool
    {
        return $this === self::Video;
    }

    public function hasAudio(): bool
    {
        return $this !== self::None;
    }
}
