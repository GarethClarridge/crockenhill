<?php

declare(strict_types=1);

namespace App\Data;

/** How a regular meeting's next date differs from normal, in words for visitors. */
final readonly class MeetingChangeNotice
{
    public function __construct(
        /** A full sentence, for beside text that describes the meeting. */
        public string $message,
        /** A few words, for the meeting's card. */
        public string $cardLine,
    ) {}
}
