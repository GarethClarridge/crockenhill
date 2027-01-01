<?php

declare(strict_types=1);

namespace App\Services\Calendar;

use App\Data\NoticeEvent;
use App\Enums\CalendarEventStatus;
use App\Enums\CalendarServiceStatus;
use App\Enums\NoticeEventState;
use App\Models\CalendarEvent;
use App\Support\CalendarPlace;
use App\Support\CalendarTitle;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Every event in the synced calendar over some days, as it may be read out in a notice.
 *
 * `SundayServiceCalendar` decides whether a Sunday service is on, and `CalendarTitle` what any other
 * title says. An event is never given as on when the calendar says, or may be saying, that it is not.
 *
 * Event times are stored as UK wall-clock times.
 */
class CalendarNoticeEvents
{
    /** An event that runs on past midnight, but not past this hour, belongs to the day it started. */
    private const int LATE_NIGHT_HOURS = 6;

    public function __construct(
        private readonly SundayServiceCalendar $sundayCalendar,
    ) {}

    /** @return list<NoticeEvent> */
    public function between(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $events = CalendarEvent::query()
            ->where('start_datetime', '<', $to->addDay())
            ->where('end_datetime', '>=', $from)
            ->orderBy('start_datetime')
            ->orderBy('id')
            ->get()
            ->toBase();

        $states = $this->states($events);

        return array_values(array_filter(
            $events->map(fn (CalendarEvent $event): NoticeEvent => $this->noticeEvent($event, $states[$event->id]))->all(),
            fn (NoticeEvent $event): bool => $event->isWithin($from->toDateString(), $to->toDateString()),
        ));
    }

    private function noticeEvent(CalendarEvent $event, NoticeEventState $state): NoticeEvent
    {
        $title = $state === NoticeEventState::Off ? CalendarTitle::withoutCancellation($event->title) : $event->title;
        $name = CalendarPlace::withoutAddress($title);
        $location = (string) $event->location;
        $place = $location === '' ? null : CalendarPlace::named($location);
        $isUsuallyInHomes = in_array($event->meeting_slug, WeeklyMeetingCalendar::GROUPED, true);
        $first = $event->start_datetime->toDateString();
        $last = $event->end_datetime->copy()->subHours(self::LATE_NIGHT_HOURS)->toDateString();

        return new NoticeEvent(
            CalendarEvent::lastingKey($event->google_event_id),
            $name === '' ? 'Event' : $name,
            $first,
            $last > $first ? $last : null,
            $event->start_datetime->format('H:i'),
            $place,
            $state,
            $name !== $title || ($location !== '' && $place === null && ! $isUsuallyInHomes),
        );
    }

    /**
     * @param  Collection<int, CalendarEvent>  $events
     * @return array<int, NoticeEventState> By event ID
     */
    private function states(Collection $events): array
    {
        $usualTitles = $events
            ->filter(fn (CalendarEvent $event): bool => $event->seriesId() !== null)
            ->groupBy(fn (CalendarEvent $event): string => (string) $event->seriesId())
            ->map(fn (Collection $series): string => (string) $series->countBy('title')->sortDesc()->keys()->first());
        $byDay = $events->groupBy($this->day(...));

        $states = [];
        foreach ($events as $event) {
            /** @var list<string> $names */
            $names = [
                ...array_values(config("calendar.meeting_patterns.{$event->meeting_slug}.patterns", [])),
                ...$byDay[$this->day($event)]->pluck('title')->all(),
                $usualTitles[$event->seriesId() ?? ''] ?? '',
            ];
            $states[$event->id] = $this->state($event, $names);
        }

        foreach ($byDay as $day) {
            foreach ($day as $event) {
                if ($states[$event->id] === NoticeEventState::On && $day->contains(fn (CalendarEvent $other): bool => $this->castsDoubtOn($event, $other, $states[$other->id]))) {
                    $states[$event->id] = NoticeEventState::Unclear;
                }
            }
        }

        return $this->withServices($events, $states);
    }

    /** @param  list<string>  $names  What the event may be called */
    private function state(CalendarEvent $event, array $names): NoticeEventState
    {
        $names = array_filter($names, fn (string $name): bool => $name !== '' && strcasecmp($name, $event->title) !== 0);
        usort($names, fn (string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));

        return match (true) {
            $event->status === CalendarEventStatus::Cancelled => NoticeEventState::Off,
            // A cancellation that is itself not confirmed is only a doubt.
            $event->status === CalendarEventStatus::Confirmed && CalendarTitle::saysItIsOff($event->title, $names) => NoticeEventState::Off,
            CalendarTitle::isUnclear($event->title) => NoticeEventState::Unclear,
            $event->status !== CalendarEventStatus::Confirmed => NoticeEventState::Tentative,
            default => NoticeEventState::On,
        };
    }

    /**
     * Whether a separate event that day, such as "No prayer meeting", may be saying this one is off:
     * the usual weekly event is easily left in the calendar beside it.
     */
    private function castsDoubtOn(CalendarEvent $event, CalendarEvent $other, NoticeEventState $otherState): bool
    {
        if ($other->id === $event->id || $other->seriesId() !== null || $other->status !== CalendarEventStatus::Confirmed
            || ! in_array($otherState, [NoticeEventState::Off, NoticeEventState::Unclear], true)) {
            return false;
        }

        $group = $this->group($event);
        $otherGroup = $this->group($other);

        return ($otherGroup === null || $otherGroup === $group)
            && (($event->meeting_slug !== null && $event->meeting_slug === $other->meeting_slug) || str_contains(mb_strtolower($other->title), mb_strtolower($event->title)));
    }

    /**
     * @param  Collection<int, CalendarEvent>  $events
     * @param  array<int, NoticeEventState>  $states
     * @return array<int, NoticeEventState>
     */
    private function withServices(Collection $events, array $states): array
    {
        $sundays = array_values(array_unique($events->filter(fn (CalendarEvent $event): bool => $event->start_datetime->isSunday())->map($this->day(...))->all()));

        foreach ($this->sundayCalendar->read($sundays) as $services) {
            foreach ($services as $reading) {
                $id = $reading->event?->id;
                if ($id === null || ! $reading->isServiceEvent || ! array_key_exists($id, $states)) {
                    continue;
                }

                $states[$id] = match ($reading->status) {
                    CalendarServiceStatus::NotHeld => NoticeEventState::Off,
                    CalendarServiceStatus::Unknown => $states[$id] === NoticeEventState::Tentative ? NoticeEventState::Tentative : NoticeEventState::Unclear,
                    CalendarServiceStatus::AtChurch, CalendarServiceStatus::Elsewhere => NoticeEventState::On,
                };

                foreach ($reading->inDoubt as $event) {
                    if (($states[$event->id] ?? null) === NoticeEventState::On) {
                        $states[$event->id] = NoticeEventState::Unclear;
                    }
                }
            }
        }

        return $states;
    }

    private function group(CalendarEvent $event): ?string
    {
        return preg_match('/\bgroup (\d+)\b/i', $event->title, $matches) === 1 ? $matches[1] : null;
    }

    private function day(CalendarEvent $event): string
    {
        return $event->start_datetime->toDateString();
    }
}
