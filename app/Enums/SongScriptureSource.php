<?php

declare(strict_types=1);

namespace App\Enums;

enum SongScriptureSource: string
{
    /** Added by hand. Nothing automatic changes or removes it. */
    case Curated = 'curated';

    /** Suggested by a model from the song's words. */
    case Ai = 'ai';
}
