<?php

declare(strict_types=1);

namespace App\Data;

use App\Enums\CalendarServiceStatus;
use App\Models\CalendarEvent;

final readonly class CalendarServiceReading
{
    public function __construct(
        public CalendarServiceStatus $status,
        public ?CalendarEvent $event = null,
        /** False when several events are the service and they differ, so `event` is only one answer. */
        public bool $isOneTimeAndPlace = true,
        /** False when `event` is a separate one that only may stand in for the service. */
        public bool $isServiceEvent = true,
        /** @var list<CalendarEvent> Every event that is the service or may be, when `Unknown` because of what they say */
        public array $inDoubt = [],
    ) {}
}
