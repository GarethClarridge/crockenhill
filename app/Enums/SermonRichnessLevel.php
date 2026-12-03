<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * @internal Ranks for the SermonCreationService upsert matrix. Higher value = richer.
 *
 * Ranked by what the recording can play, then by how much of the service it
 * was cut from: a whole service cut as sound only ranks above a plain audio
 * upload of the sermon, and below anything with picture.
 */
enum SermonRichnessLevel: int
{
    case Audio = 1;
    case AudioService = 2;
    case Video = 3;
    case Livestream = 4;
}
