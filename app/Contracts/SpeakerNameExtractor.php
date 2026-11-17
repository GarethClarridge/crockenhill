<?php

declare(strict_types=1);

namespace App\Contracts;

use App\Data\SpeakerNameDocument;
use App\Data\SpeakerNameReading;

/**
 * Reads who a service document names as preaching, giving a talk or leading (W12 step 3, P9).
 *
 * The result is evidence only and never assigns a preacher. A genuine provider rate limit
 * propagates; a malformed, empty, refused or truncated answer is a `failed` reading.
 */
interface SpeakerNameExtractor
{
    public const string VERSION = 'speaker-names-1';

    public function read(SpeakerNameDocument $document): SpeakerNameReading;
}
