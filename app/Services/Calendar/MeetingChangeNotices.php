<?php

declare(strict_types=1);

namespace App\Services\Calendar;

use App\Data\MeetingChangeNotice;
use App\Enums\CalendarServiceStatus;
use App\Enums\SermonService;
use App\Models\CalendarSync;
use App\Models\Meeting;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * The notice for visitors when a regular meeting's next date is off, moved or at another place.
 * Covers the Sunday evening service (#1553); #1555 adds the other meetings.
 *
 * `SundayServiceCalendar` decides what the calendar says. A wrong notice is worse than none, so there
 * is none unless a recent sync copied every event on that day.
 *
 * Worked out once per request. Never keep the answer in a cached read model: it would outlive 8pm.
 */
class MeetingChangeNotices
{
    private const string EVENING_SERVICE = 'sunday-evenings';

    /** On Sundays, the UK hour when notices move on to the next Sunday. */
    private const int CHANGEOVER_HOUR = 20;

    /** The sync runs every four hours. After this long without one, the calendar may have changed. */
    private const int TRUSTED_SYNC_HOURS = 24;

    /** @var array<string, MeetingChangeNotice|null> */
    private array $notices = [];

    public function __construct(private readonly SundayServiceCalendar $calendar) {}

    public function forMeeting(string $slug): ?MeetingChangeNotice
    {
        if ($slug !== self::EVENING_SERVICE) {
            return null;
        }

        if (! array_key_exists($slug, $this->notices)) {
            $this->notices[$slug] = $this->eveningService();
        }

        return $this->notices[$slug];
    }

    private function eveningService(): ?MeetingChangeNotice
    {
        $now = CarbonImmutable::now('Europe/London');
        $isToday = $now->isSunday() && $now->hour < self::CHANGEOVER_HOUR;
        $sunday = $isToday ? $now : $now->next(CarbonInterface::SUNDAY);
        $date = $sunday->toDateString();

        $sync = CalendarSync::query()->first();
        if ($sync === null || $sync->synced_at->lt($now->subHours(self::TRUSTED_SYNC_HOURS)) || $sync->skipped($date)) {
            return null;
        }

        $normalStart = Meeting::query()->where('slug', self::EVENING_SERVICE)->first(['id', 'start_time'])?->start_time;
        if ($normalStart === null) {
            return null;
        }

        $reading = $this->calendar->read([$date])[$date][SermonService::Evening->value];
        $day = $sunday->format('j F');
        $cardDay = $isToday ? "today, {$day}" : "on {$day}";

        if ($reading->status === CalendarServiceStatus::NotHeld) {
            return new MeetingChangeNotice(
                $isToday ? "There is no evening service today, Sunday {$day}." : "There is no evening service this Sunday, {$day}.",
                "Not {$cardDay}",
            );
        }

        $event = $reading->event;
        if ($event === null || ! $reading->isOneTimeAndPlace || $reading->status === CalendarServiceStatus::Unknown) {
            return null;
        }

        $service = $isToday ? "Today's evening service, Sunday {$day}," : "This Sunday's evening service, {$day},";
        $time = $event->start_datetime->format('g:ia');
        $normalTime = $normalStart->format('g:ia');
        $isElsewhere = $reading->status === CalendarServiceStatus::Elsewhere;

        return match (true) {
            $isElsewhere && $time !== $normalTime => new MeetingChangeNotice(
                "{$service} is at {$event->location} at {$time}, not at Crockenhill at {$normalTime}.",
                "At {$time} at a different place {$cardDay}",
            ),
            $isElsewhere => new MeetingChangeNotice(
                "{$service} is at {$event->location} at {$time}, not at Crockenhill.",
                "At a different place {$cardDay}",
            ),
            $time !== $normalTime => new MeetingChangeNotice(
                "{$service} is at {$time} instead of {$normalTime}.",
                "At {$time} {$cardDay}",
            ),
            default => null,
        };
    }
}
