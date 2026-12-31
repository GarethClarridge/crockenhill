<?php

declare(strict_types=1);

namespace App\Services\Calendar;

use App\Data\CalendarServiceReading;
use App\Data\MeetingChangeNotice;
use App\Data\MeetingWeek;
use App\Enums\CalendarServiceStatus;
use App\Enums\SermonService;
use App\Models\CalendarSync;
use App\Models\Meeting;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * The notice for visitors when a regular meeting's next date is off, moved or at another place.
 *
 * `SundayServiceCalendar` decides what the calendar says about the Sunday services, and
 * `WeeklyMeetingCalendar` about the other meetings. A wrong notice is worse than none, so there is
 * none unless a recent sync copied every event on that day.
 *
 * Worked out once per request. Never keep the answer in a cached read model: it would outlive the
 * meeting.
 */
class MeetingChangeNotices
{
    private const string EVENING_SERVICE = 'sunday-evenings';

    private const string MORNING_SERVICE = 'sunday-mornings';

    /** The other weekly meetings, as they are named in the middle of a sentence. */
    private const array WEEKLY_MEETINGS = [
        'prayer-meeting' => 'prayer meeting',
        'bible-study' => 'Bible study',
        'coffee-cup' => 'Coffee Cup',
        'baby-talk' => 'Baby Talk',
    ];

    /** On Sundays, the UK hour when the evening service's notice moves on to the next Sunday. */
    private const int CHANGEOVER_HOUR = 20;

    /** The sync runs every four hours. After this long without one, the calendar may have changed. */
    private const int TRUSTED_SYNC_HOURS = 24;

    /** @var array<string, MeetingChangeNotice|null> */
    private array $notices = [];

    private ?CalendarSync $sync = null;

    /** @var array<string, array<string, CalendarServiceReading>> */
    private array $sundays = [];

    public function __construct(
        private readonly SundayServiceCalendar $sundayCalendar,
        private readonly WeeklyMeetingCalendar $weeklyCalendar,
    ) {}

    public function forMeeting(string $slug): ?MeetingChangeNotice
    {
        if (! array_key_exists($slug, $this->notices)) {
            $this->notices[$slug] = $this->notice($slug);
        }

        return $this->notices[$slug];
    }

    private function notice(string $slug): ?MeetingChangeNotice
    {
        $isWeekly = array_key_exists($slug, self::WEEKLY_MEETINGS);
        if (! $isWeekly && ! in_array($slug, [self::MORNING_SERVICE, self::EVENING_SERVICE], true)) {
            return null;
        }

        $now = CarbonImmutable::now('Europe/London');
        $sync = $this->sync ??= CalendarSync::query()->first();
        if ($sync === null || $sync->synced_at->lt($now->subHours(self::TRUSTED_SYNC_HOURS))) {
            return null;
        }

        return match (true) {
            $isWeekly => $this->weeklyMeeting($slug, $this->weeklyCalendar->weeks($slug, $now, $sync), $now),
            $slug === self::MORNING_SERVICE => $this->morningService($now, $sync),
            default => $this->eveningService($now, $sync),
        };
    }

    private function eveningService(CarbonImmutable $now, CalendarSync $sync): ?MeetingChangeNotice
    {
        $sunday = $now->isSunday() && $now->hour < self::CHANGEOVER_HOUR ? $now : $now->next(CarbonInterface::SUNDAY);
        $normalStart = Meeting::query()->where('slug', self::EVENING_SERVICE)->first(['id', 'start_time'])?->start_time;

        return $normalStart === null ? null : $this->sundayService(SermonService::Evening, $sunday, $now, $normalStart->format('g:ia'), $sync);
    }

    /** The morning service's record does not always give a time, so its normal time comes from the calendar. */
    private function morningService(CarbonImmutable $now, CalendarSync $sync): ?MeetingChangeNotice
    {
        $week = $this->weeklyCalendar->weeks(self::MORNING_SERVICE, $now, $sync)[0] ?? null;

        if ($week === null || ! $week->isEstablished || ! $week->date->isSunday()) {
            return null;
        }

        // A series changing to another time from some date is normal both before and after it.
        $reading = $this->sundayReading($week->date, $sync, SermonService::Morning);
        if ($reading?->status === CalendarServiceStatus::AtChurch && $week->changed === null) {
            return null;
        }

        return $this->sundayService(SermonService::Morning, $week->date, $now, $this->time($week->usual->start), $sync, $week->backOn);
    }

    private function sundayService(SermonService $service, CarbonImmutable $sunday, CarbonImmutable $now, string $normalTime, CalendarSync $sync, ?CarbonImmutable $backOn = null): ?MeetingChangeNotice
    {
        $reading = $this->sundayReading($sunday, $sync, $service);
        if ($reading === null) {
            return null;
        }

        $isToday = $sunday->isSameDay($now);
        $day = $sunday->format('j F');
        $cardDay = $isToday ? "today, {$day}" : "on {$day}";

        if ($reading->status === CalendarServiceStatus::NotHeld) {
            return new MeetingChangeNotice(
                ($isToday ? "There is no {$service->value} service today, Sunday {$day}." : "There is no {$service->value} service this Sunday, {$day}.").$this->back($backOn),
                "Not {$cardDay}".$this->cardBack($backOn),
            );
        }

        $event = $reading->event;
        if ($event === null || ! $reading->isOneTimeAndPlace || $reading->status === CalendarServiceStatus::Unknown) {
            return null;
        }

        $subject = $isToday ? "Today's {$service->value} service, Sunday {$day}," : "This Sunday's {$service->value} service, {$day},";

        return $this->changed($subject, $cardDay, $event->start_datetime->format('g:ia'), $normalTime, $reading->status === CalendarServiceStatus::Elsewhere ? (string) $event->location : null, 'at Crockenhill');
    }

    /** Null when the sync left out an event that day. */
    private function sundayReading(CarbonImmutable $sunday, CalendarSync $sync, SermonService $service): ?CalendarServiceReading
    {
        $date = $sunday->toDateString();
        if ($sync->skipped($date)) {
            return null;
        }

        return ($this->sundays[$date] ??= $this->sundayCalendar->read([$date])[$date])[$service->value];
    }

    /**
     * @param  list<MeetingWeek>  $weeks  One for each group
     */
    private function weeklyMeeting(string $slug, array $weeks, CarbonImmutable $now): ?MeetingChangeNotice
    {
        $name = self::WEEKLY_MEETINGS[$slug];
        $off = array_values(array_filter($weeks, fn (MeetingWeek $week): bool => $week->isOff));

        // One group's next meeting can be a week after another's, which may be on in that week.
        $isOneWeek = count(array_unique(array_map(fn (MeetingWeek $week): string => $week->date->format('o-W'), $off))) === 1;

        if (count($off) > 1 && $isOneWeek && $this->weeklyCalendar->areAllGroups($slug, $off)) {
            return $this->everyGroupOff($name, $off, $now);
        }

        $notices = array_values(array_filter(array_map(fn (MeetingWeek $week): ?MeetingChangeNotice => $this->weekNotice($name, $week, $now), $weeks)));

        return $notices === [] ? null : new MeetingChangeNotice(
            implode(' ', array_column($notices, 'message')),
            implode('. ', array_column($notices, 'cardLine')),
        );
    }

    private function weekNotice(string $name, MeetingWeek $week, CarbonImmutable $now): ?MeetingChangeNotice
    {
        $isToday = $week->date->isSameDay($now);
        $day = $week->date->format('j F');
        $weekday = $week->date->format('l');
        $group = $week->usual->group;
        $cardDay = $isToday ? "today, {$day}" : "on {$day}";
        $onDay = $isToday ? "today, {$weekday} {$day}" : "on {$weekday} {$day}";

        if ($week->isOff) {
            return new MeetingChangeNotice(
                match (true) {
                    $group !== null => "{$name} {$group} is not meeting {$onDay}.",
                    $isToday => "There is no {$name} {$onDay}.",
                    default => "There is no {$name} this {$weekday}, {$day}.",
                }.$this->back($week->backOn),
                ($group === null ? 'Not' : "{$group}: not")." {$cardDay}".$this->cardBack($week->backOn),
            );
        }

        if ($week->changed === null) {
            return null;
        }

        $time = $week->changed->start_datetime->format('g:ia');
        $normalTime = $this->time($week->usual->start);
        $cardGroup = $group === null ? '' : "{$group}: ";

        if ($week->changed->start_datetime->toDateString() !== $week->date->toDateString()) {
            $place = $week->place === null ? '' : " at {$week->place}";
            $verb = $week->changed->start_datetime->toDateTimeString() < $now->toDateTimeString() ? 'was' : 'is';
            $normally = $time === $normalTime ? '' : " at {$normalTime}";

            return new MeetingChangeNotice(
                ($group === null ? "This week's {$name}" : "{$name} {$group}")." {$verb} on {$week->changed->start_datetime->format('l j F')} at {$time}{$place}, not {$onDay}{$normally}.",
                $cardGroup.($group === null ? 'On ' : 'on ')."{$week->changed->start_datetime->format('l j F')}, not {$cardDay}",
            );
        }

        $subject = match (true) {
            $group !== null => "{$name} {$group} {$onDay}",
            $isToday => "Today's {$name}, {$weekday} {$day},",
            default => "This {$weekday}'s {$name}, {$day},",
        };
        $notice = $this->changed($subject, $cardDay, $time, $normalTime, $week->place, $group === null ? 'at the church' : 'at the usual place');

        return $notice === null || $group === null ? $notice : new MeetingChangeNotice($notice->message, $cardGroup.lcfirst($notice->cardLine));
    }

    /**
     * @param  non-empty-list<MeetingWeek>  $weeks
     */
    private function everyGroupOff(string $name, array $weeks, CarbonImmutable $now): MeetingChangeNotice
    {
        $dates = collect($weeks)->map(fn (MeetingWeek $week): CarbonImmutable => $week->date)->sort()->unique(fn (CarbonImmutable $date): string => $date->toDateString())->values();
        $returning = collect($weeks)->filter(fn (MeetingWeek $week): bool => $week->backOn !== null)->values();
        $back = $returning->map(fn (MeetingWeek $week, int $index): string => $week->usual->group.($index === 0 ? ' is back on ' : ' on ').$week->backOn?->format('l j F'));

        return new MeetingChangeNotice(
            "There is no {$name} on ".$dates->map(fn (CarbonImmutable $date): string => $date->format('l j F'))->join(', ', ' or ').'.'
                .($back->isEmpty() ? '' : " {$back->join(', ', ' and ')}."),
            'Not on '.$dates->map(fn (CarbonImmutable $date): string => $date->format('j F'))->join(', ', ' or ')
                .($returning->count() < count($weeks) ? '' : ", back from {$returning->min(fn (MeetingWeek $week): ?CarbonImmutable => $week->backOn)?->format('j F')}"),
        );
    }

    /** A different time, place or both on the usual day, or null when neither differs. */
    private function changed(string $subject, string $cardDay, string $time, string $normalTime, ?string $place, string $normalPlace): ?MeetingChangeNotice
    {
        return match (true) {
            $place !== null && $time !== $normalTime => new MeetingChangeNotice(
                "{$subject} is at {$place} at {$time}, not {$normalPlace} at {$normalTime}.",
                "At {$time} at a different place {$cardDay}",
            ),
            $place !== null => new MeetingChangeNotice(
                "{$subject} is at {$place} at {$time}, not {$normalPlace}.",
                "At a different place {$cardDay}",
            ),
            $time !== $normalTime => new MeetingChangeNotice(
                "{$subject} is at {$time} instead of {$normalTime}.",
                "At {$time} {$cardDay}",
            ),
            default => null,
        };
    }

    private function back(?CarbonImmutable $date): string
    {
        return $date === null ? '' : " Back on {$date->format('l j F')}.";
    }

    private function cardBack(?CarbonImmutable $date): string
    {
        return $date === null ? '' : ", back on {$date->format('j F')}";
    }

    private function time(string $time): string
    {
        return CarbonImmutable::parse($time)->format('g:ia');
    }
}
