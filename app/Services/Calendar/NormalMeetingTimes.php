<?php

declare(strict_types=1);

namespace App\Services\Calendar;

use App\Data\MeetingTime;
use App\Data\MeetingTimes;
use App\Data\UsualMeetingSlot;
use App\Models\CalendarEvent;
use App\Models\CalendarSync;
use App\Models\Meeting;
use Carbon\CarbonImmutable;

/**
 * The normal day and time of each regular meeting, for every public page that gives one.
 *
 * `WeeklyMeetingCalendar` works it out from the synced calendar, as it does for the notices. The day
 * and time typed in the meeting form are used only when there is no weekly series. A series with
 * nothing to come gives no time at all, rather than an old one, unless the calendar is empty or
 * incomplete. The Sunday services always have a time: failing all else, the one in `config/church.php`.
 *
 * Worked out once per request, so the next page after a sync is right. Never keep it in a cached read model.
 */
class NormalMeetingTimes
{
    public const string MORNING_SERVICE = 'sunday-mornings';

    public const string EVENING_SERVICE = 'sunday-evenings';

    /** @var array<string, MeetingTimes> */
    private array $times = [];

    public function __construct(
        private readonly WeeklyMeetingCalendar $calendar,
    ) {}

    /** Whether the calendar is set up to match events to this meeting. Others are occasional. */
    public function isWeekly(string $slug): bool
    {
        return config("calendar.meeting_patterns.{$slug}") !== null;
    }

    /** @param  Meeting|null  $meeting  Its record, if it is already loaded */
    public function forMeeting(string $slug, ?Meeting $meeting = null): MeetingTimes
    {
        return $this->times[$slug] ??= $this->workOut($slug, $meeting);
    }

    /** When a Sunday service normally starts, such as "10:30am". */
    public function sundayStart(string $slug): string
    {
        return (string) MeetingTime::format($this->sunday($slug)->start);
    }

    /**
     * `church.opening_hours`, with the Sunday services at their normal times.
     *
     * @return array<string, list<array{opens: string, closes: string}>>
     */
    public function openingHours(): array
    {
        /** @var array<string, list<array{opens: string, closes: string, meeting?: string}>> $days */
        $days = config()->array('church.opening_hours', []);

        return array_map(fn (array $slots): array => array_map(function (array $slot): array {
            $time = isset($slot['meeting']) ? $this->sunday($slot['meeting']) : null;

            return [
                'opens' => $time->start ?? $slot['opens'],
                'closes' => $time->end ?? $slot['closes'],
            ];
        }, $slots), $days);
    }

    private function workOut(string $slug, ?Meeting $meeting): MeetingTimes
    {
        if (in_array($slug, [self::MORNING_SERVICE, self::EVENING_SERVICE], true)) {
            return new MeetingTimes([$this->workOutSunday($slug, $meeting)]);
        }

        if (! $this->isWeekly($slug)) {
            return $this->typed($slug, $meeting);
        }

        $slots = $this->calendar->normalSlots($slug, $this->now());

        return match (true) {
            $slots !== [] => new MeetingTimes(array_map($this->fromCalendar(...), $slots)),
            $this->hasFinished($slug) => new MeetingTimes([]),
            default => $this->typed($slug, $meeting),
        };
    }

    private function sunday(string $slug): MeetingTime
    {
        return $this->forMeeting($slug)->times[0];
    }

    private function workOutSunday(string $slug, ?Meeting $meeting): MeetingTime
    {
        $slot = $this->calendar->normalSlots($slug, $this->now())[0] ?? null;
        if ($slot !== null && $slot->weekday === 7) {
            return $this->fromCalendar($slot);
        }

        $typed = $this->typed($slug, $meeting)->times[0] ?? null;
        /** @var list<array{opens: string, closes: string, meeting?: string}> $services */
        $services = config()->array('church.opening_hours.sunday');
        $service = collect($services)->firstWhere('meeting', $slug);

        return $typed?->start !== null
            ? new MeetingTime(null, 'Sundays', $typed->start, $typed->end)
            : new MeetingTime(null, 'Sundays', $service['opens'] ?? null, $service['closes'] ?? null);
    }

    private function fromCalendar(UsualMeetingSlot $slot): MeetingTime
    {
        $weekday = CarbonImmutable::now()->startOfWeek(CarbonImmutable::MONDAY)->addDays($slot->weekday - 1);

        return new MeetingTime($slot->group, $weekday->format('l').'s', $slot->start, $slot->end);
    }

    private function typed(string $slug, ?Meeting $meeting): MeetingTimes
    {
        $meeting ??= Meeting::query()->where('slug', $slug)->first(['id', 'slug', 'day', 'start_time', 'end_time']);
        if ($meeting === null || (blank($meeting->day) && $meeting->start_time === null)) {
            return new MeetingTimes([]);
        }

        return new MeetingTimes([new MeetingTime(null, (string) $meeting->day, $meeting->start_time?->format('H:i'), $meeting->end_time?->format('H:i'))]);
    }

    /** Whether the meeting had a weekly series and a full copy of the calendar has no more of it. */
    private function hasFinished(string $slug): bool
    {
        $sync = CalendarSync::query()->first();
        // Google adds "_" and the date to the ID of each date in a series.
        $series = CalendarEvent::query()->where('meeting_slug', $slug)->where('google_event_id', 'like', '%\_%');

        return $sync !== null
            && ($sync->failed_dates ?? []) === []
            && CalendarEvent::query()->upcoming()->exists()
            && $series->clone()->exists()
            // With only one date to come, its normal time is not known, but it has not finished.
            && $series->clone()->upcoming()->confirmed()->doesntExist();
    }

    private function now(): CarbonImmutable
    {
        return CarbonImmutable::now('Europe/London');
    }
}
