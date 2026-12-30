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
    ) {}
}
