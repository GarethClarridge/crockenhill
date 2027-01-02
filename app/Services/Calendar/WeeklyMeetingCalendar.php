<?php

declare(strict_types=1);

namespace App\Services\Calendar;

use App\Data\MeetingWeek;
use App\Data\UsualMeetingSlot;
use App\Enums\CalendarEventStatus;
use App\Models\CalendarEvent;
use App\Models\CalendarSync;
use App\Models\Meeting;
use App\Support\CalendarPlace;
use App\Support\CalendarTitle;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Works out what the synced church calendar says about the next date of a weekly meeting.
 *
 * The normal day and time come from the calendar itself: the ones most of the meeting's nearest dates
 * share. A series counts as the meeting going by most of its titles, so renaming one date, or
 * starting a new series with a new ID, changes nothing. Each Bible study group is worked out alone.
 *
 * A wrong answer is worse than none. The meeting is off only if an event says so, or if it has no
 * event that week and nothing else could be it. Either way the calendar must have both an earlier and
 * a later date: without one, the meeting may only be new to the calendar, or have ended.
 */
class WeeklyMeetingCalendar
{
    /** Meetings made up of groups, whose titles say which group they are for. */
    public const array GROUPED = ['bible-study'];

    /** A break longer than this is not a break in a weekly meeting. */
    private const int MONTHS_AHEAD = 4;

    private const int MONTHS_BEHIND = 3;

    /** The nearest dates that settle the normal day and time. Two past ones help when few are to come. */
    private const int PAST_SAMPLE = 2;

    private const int COMING_SAMPLE = 8;

    private const string GROUP = '/\bgroup (\d+)\b/i';

    /** A title that may stand for other groups as well. */
    private const string SEVERAL_GROUPS = '/\b(?:groups|joint|joined|joining|combined|united|together|all|everyone|whole)\b/i';

    private const string ONLINE = '/:\/\/|\b(?:zoom|online|video call|google meet|teams)\b/i';

    /** A title that names a place, so that an empty location cannot mean the usual one. */
    private const string NAMES_A_PLACE = '/\bat (?!\d|the church\b|church\b|crockenhill baptist\b)/i';

    /** @var Collection<int, CalendarEvent> */
    private Collection $events;

    /** @var array<string, string> The meeting each series is, by series ID */
    private array $seriesMeetings = [];

    /** @var array<string, string> The group each series is for, by series ID */
    private array $seriesGroups = [];

    /** @var array<string, string> The usual day and time of each series, by series ID since its last split */
    private array $seriesSlots = [];

    private ?string $loadedFor = null;

    /**
     * @return list<MeetingWeek> One for each group, or one for a meeting without groups. Empty when the
     *                           calendar does not show a weekly meeting.
     */
    public function weeks(string $slug, CarbonImmutable $now, CalendarSync $sync): array
    {
        $this->load($now->toDateString());

        $weeks = [];
        foreach ($this->groups($slug) as $group) {
            $usual = $this->usual($slug, $group, $now->toDateString());
            if ($usual !== null) {
                $weeks[] = $this->week($slug, $usual, $now, $sync);
            }
        }

        return $weeks;
    }

    /**
     * When the meeting, or each of its groups, normally meets, whether or not anything can be said
     * about this week.
     *
     * @return list<UsualMeetingSlot> Empty when no weekly series is still to come
     */
    public function normalSlots(string $slug, CarbonImmutable $now): array
    {
        $today = $now->toDateString();
        $this->load($today);

        $slots = [];
        foreach ($this->groups($slug) ?: [null] as $group) {
            [$past, $coming] = $this->dates($slug, $group, $today);
            $slots[] = $coming->isEmpty() ? null : $this->normal($group, $past, $coming);
        }

        return array_values(array_filter($slots));
    }

    /**
     * Whether every group the calendar is set up for, and any others in it, are among these.
     *
     * @param  list<MeetingWeek>  $weeks
     */
    public function areAllGroups(string $slug, array $weeks): bool
    {
        $configured = array_filter(array_map($this->groupIn(...), $this->patterns($slug)));

        return array_diff([...$configured, ...$this->groups($slug)], array_map(fn (MeetingWeek $week): ?string => $week->usual->group, $weeks)) === [];
    }

    private function load(string $today): void
    {
        if ($this->loadedFor === $today) {
            return;
        }

        $day = CarbonImmutable::parse($today);
        $this->events = CalendarEvent::query()
            ->where('start_datetime', '>=', $day->subMonths(self::MONTHS_BEHIND))
            ->where('start_datetime', '<', $day->addMonths(self::MONTHS_AHEAD))
            ->orderBy('start_datetime')
            ->orderBy('id')
            ->get(['id', 'google_event_id', 'meeting_slug', 'title', 'location', 'start_datetime', 'end_datetime', 'status', 'is_categorized_automatically']);

        $inSeries = $this->events->filter(fn (CalendarEvent $event): bool => $event->seriesId() !== null);
        $bySeries = $inSeries->groupBy(fn (CalendarEvent $event): string => (string) $event->seriesId());
        $this->seriesMeetings = $bySeries->map(fn (Collection $events): string => $this->mostCommon($events->pluck('meeting_slug')->filter()))->all();
        $this->seriesGroups = $bySeries->map(fn (Collection $events): string => $this->mostCommon($events->map(fn (CalendarEvent $event): ?string => $this->groupIn($event->title))->filter()))->all();
        $this->seriesSlots = $inSeries
            ->groupBy(fn (CalendarEvent $event): string => (string) $event->seriesId(sinceSplit: true))
            ->map(fn (Collection $events): string => $this->mostCommon($events->map($this->slot(...))))
            ->all();
        $this->loadedFor = $today;
    }

    /** @return list<string|null> */
    private function groups(string $slug): array
    {
        if (! in_array($slug, self::GROUPED, true)) {
            return [null];
        }

        return array_values($this->events
            ->filter(fn (CalendarEvent $event): bool => $this->isInSeriesOf($event, $slug, null))
            ->map($this->groupOf(...))
            ->filter()
            ->unique()
            ->sort()
            ->all());
    }

    /**
     * @param  string|null  $group  Null for any group
     * @return array{Collection<int, CalendarEvent>, Collection<int, CalendarEvent>} The dates before today, and the rest
     */
    private function dates(string $slug, ?string $group, string $today): array
    {
        [$past, $coming] = $this->events
            ->filter(fn (CalendarEvent $event): bool => $this->isInSeriesOf($event, $slug, $group) && $this->isRunning($event))
            ->partition(fn (CalendarEvent $event): bool => $event->start_datetime->toDateString() < $today);

        return [$past->slice(-self::PAST_SAMPLE), $coming->take(self::COMING_SAMPLE)];
    }

    /** What this week's meeting is compared with, or null when there is nothing certain. */
    private function usual(string $slug, ?string $group, string $today): ?UsualMeetingSlot
    {
        [$past, $coming] = $this->dates($slug, $group, $today);
        $normal = $this->normal($group, $past, $coming);
        if ($normal === null) {
            return null;
        }

        // The series is moving to another day, but not yet: which day this week's meeting is on is not certain.
        $pastDays = $past->map(fn (CalendarEvent $event): int => $event->start_datetime->isoWeekday())->unique();
        $firstAtSlot = $past->concat($coming)->first(fn (CalendarEvent $event): bool => $this->slot($event) === $normal->key());
        if ($pastDays->count() === 1 && $pastDays->first() !== $normal->weekday && $firstAtSlot !== null
            && $firstAtSlot->start_datetime->toDateString() > CarbonImmutable::parse($today)->endOfWeek(CarbonInterface::SUNDAY)->toDateString()) {
            return null;
        }

        return $normal;
    }

    /**
     * @param  Collection<int, CalendarEvent>  $past
     * @param  Collection<int, CalendarEvent>  $coming
     */
    private function normal(?string $group, Collection $past, Collection $coming): ?UsualMeetingSlot
    {
        $sample = $past->concat($coming);

        // A change from a later date is not normal until the meeting before it is over. One of the last
        // two dates may have been moved on its own, and so may the next one.
        $next = $coming->first();
        $pastSlots = $past->map($this->slot(...));
        $isCurrent = $next !== null && $pastSlots->contains($this->slot($next)) && (
            ($past->count() === self::PAST_SAMPLE && $pastSlots->unique()->count() === 1)
            || $this->seriesSlots[(string) $next->seriesId(sinceSplit: true)] === $this->slot($next)
        );
        $slot = $isCurrent ? $this->slot($next) : $this->mostCommon($sample->map($this->slot(...)));
        $atSlot = $sample->filter(fn (CalendarEvent $event): bool => $this->slot($event) === $slot);
        if ($atSlot->count() < 2) {
            return null;
        }

        [$weekday, $start] = explode(' ', $slot);

        return new UsualMeetingSlot(
            $group,
            (int) $weekday,
            $start,
            $this->mostCommon($atSlot->map(fn (CalendarEvent $event): string => $event->end_datetime->format('H:i'))),
            $this->mostCommon($atSlot->map(fn (CalendarEvent $event): string => mb_strtolower($event->title))),
            $this->mostCommon($sample->map(fn (CalendarEvent $event): string => mb_strtolower((string) $event->location))),
        );
    }

    private function week(string $slug, UsualMeetingSlot $usual, CarbonImmutable $now, CalendarSync $sync): MeetingWeek
    {
        // An hour after it normally ends, this week's meeting is over and the next is a week later.
        $today = $now->startOfDay();
        $isToday = $today->isoWeekday() === $usual->weekday && $now->lt($today->setTimeFromTimeString($usual->end)->addHour());
        $date = $isToday ? $today : $today->addDays((($usual->weekday - $today->isoWeekday() + 6) % 7) + 1);
        $day = $date->toDateString();

        $next = $this->events->first(fn (CalendarEvent $event): bool => $event->start_datetime->toDateString() > $day
            && $this->isTheMeeting($event, $slug, $usual)
            && $this->isRunning($event));
        $isEstablished = $next !== null && $this->events->contains(fn (CalendarEvent $event): bool => $event->start_datetime->toDateString() < $day
            && $this->isInSeriesOf($event, $slug, $usual->group)
            && $this->isRunning($event));
        // A date the sync left out an event on may have an old copy of it, so it is not given as the return.
        $isReturnInDoubt = $next !== null && ($sync->skipped($next->start_datetime->toDateString())
            || $this->events->contains(fn (CalendarEvent $event): bool => $event->seriesId() === null
                && $event->start_datetime->toDateString() === $next->start_datetime->toDateString()
                && $this->mentions($event, $slug, $usual)
                && $this->isCancelled($event, $slug)));
        $backOn = $next === null || $isReturnInDoubt ? null : $this->ukDay($next);
        // In the week of the return, the returning event itself is not a sign of anything else.
        $returnWeek = $backOn?->startOfWeek(CarbonInterface::MONDAY);
        for ($between = $date->addWeek(); $backOn !== null && $between->lt($backOn); $between = $between->addWeek()) {
            if ($sync->skipped($between->toDateString())
                || $sync->failedBetween($between->startOfWeek(CarbonInterface::MONDAY)->toDateString(), $between->endOfWeek(CarbonInterface::SUNDAY)->toDateString())
                || ($between->startOfWeek(CarbonInterface::MONDAY)->lt($returnWeek) && $this->mayBeOn($between, $slug, $usual))) {
                $backOn = null;
            }
        }

        $week = fn (bool $isOff = false, ?CalendarEvent $changed = null, ?string $place = null): MeetingWeek => new MeetingWeek($usual, $date, $isEstablished, $backOn, $isOff, $changed, $place);

        $own = $this->eventsInWeekOf($date)->filter(fn (CalendarEvent $event): bool => $this->isTheMeeting($event, $slug, $usual)
            || ($event->seriesId() === null && $this->mentions($event, $slug, $usual) && $this->saysItIsOff($event, $slug)));
        [$cancelled, $others] = $own->partition(fn (CalendarEvent $event): bool => $this->isCancelled($event, $slug));

        if ($sync->skipped($day) || $others->contains(fn (CalendarEvent $event): bool => ! $this->isRunning($event) || $this->maySpeakForOtherGroups($event, $usual))) {
            return $week();
        }

        if ($others->isEmpty()) {
            $isOff = $isEstablished
                // A private event is no sign that the meeting moved to its day, but one that failed to copy may be the meeting.
                && ! $sync->failedBetween($date->startOfWeek(CarbonInterface::MONDAY)->toDateString(), $date->endOfWeek(CarbonInterface::SUNDAY)->toDateString())
                && ! $this->mayBeElsewhereInWeek($date, $slug, $usual)
                && ($cancelled->isNotEmpty() || ! $this->isSlotTaken($date, $usual));

            return $week($isOff);
        }

        // The weekly event left as it was, beside a separate one saying that it is off.
        $isContradicted = $others->contains(fn (CalendarEvent $event): bool => $event->seriesId() !== null)
            && $cancelled->contains(fn (CalendarEvent $event): bool => $event->seriesId() === null && $event->status === CalendarEventStatus::Confirmed);
        $event = $others->firstOrFail();
        $isOneTimeAndPlace = $others->unique(fn (CalendarEvent $event): string => $event->start_datetime->format('Y-m-d H:i').' '.mb_strtolower((string) $event->location))->count() === 1;
        $place = $this->place($event, $slug, $usual);

        if ($isContradicted || ! $isOneTimeAndPlace || $place === false || $sync->skipped($event->start_datetime->toDateString())) {
            return $week();
        }

        $isAsUsual = $place === null && $event->start_datetime->format('Y-m-d H:i') === "{$day} {$usual->start}";

        return $isAsUsual ? $week() : $week(changed: $event, place: $place);
    }

    /**
     * From Monday to Sunday. A date moved out of its week leaves that week without one.
     *
     * @return Collection<int, CalendarEvent>
     */
    private function eventsInWeekOf(CarbonImmutable $date): Collection
    {
        $monday = $date->startOfWeek(CarbonInterface::MONDAY)->toDateString();
        $sunday = $date->endOfWeek(CarbonInterface::SUNDAY)->toDateString();

        return $this->events->filter(fn (CalendarEvent $event): bool => $event->start_datetime->toDateString() >= $monday
            && $event->start_datetime->toDateString() <= $sunday);
    }

    /** @param  string|null  $group  Null for any group */
    private function isInSeriesOf(CalendarEvent $event, string $slug, ?string $group): bool
    {
        return $event->seriesId() !== null
            && $this->meetingOf($event) === $slug
            && ($group === null || $this->groupOf($event) === $group);
    }

    /** One date of the usual weekly series, an event at the usual time, or a separate one with exactly the usual title. */
    private function isTheMeeting(CalendarEvent $event, string $slug, UsualMeetingSlot $usual): bool
    {
        if ($this->meetingOf($event) !== $slug || ($usual->group !== null && $this->groupOf($event) !== $usual->group)) {
            return false;
        }

        if ($this->slot($event) === $usual->key()) {
            return true;
        }

        return $event->seriesId() === null
            ? mb_strtolower($event->title) === $usual->title
            : $this->seriesSlots[(string) $event->seriesId(sinceSplit: true)] === $usual->key();
    }

    /** Whether something in a week without the meeting could be the meeting under another name or time. */
    private function mayBeElsewhereInWeek(CarbonImmutable $date, string $slug, UsualMeetingSlot $usual): bool
    {
        return $this->eventsInWeekOf($date)->contains(fn (CalendarEvent $event): bool => ! $this->isCancelled($event, $slug) && $this->mentions($event, $slug, $usual));
    }

    /** Whether an event nobody has matched to a meeting is on at the usual time. */
    private function isSlotTaken(CarbonImmutable $date, UsualMeetingSlot $usual): bool
    {
        $day = $date->toDateString();

        return $this->events->contains(fn (CalendarEvent $event): bool => $event->status !== CalendarEventStatus::Cancelled
            && $this->meetingOf($event) === null
            && $event->start_datetime->format('Y-m-d H:i') < "{$day} {$usual->end}"
            && $event->end_datetime->format('Y-m-d H:i') > "{$day} {$usual->start}");
    }

    private function mayBeOn(CarbonImmutable $date, string $slug, UsualMeetingSlot $usual): bool
    {
        return $this->mayBeElsewhereInWeek($date, $slug, $usual) || $this->isSlotTaken($date, $usual);
    }

    /** Whether an event could be about the meeting, or this group of it, whatever it was matched to. */
    private function mentions(CalendarEvent $event, string $slug, UsualMeetingSlot $usual): bool
    {
        $title = mb_strtolower($event->title);
        $group = $this->groupOf($event);
        $isAboutMeeting = $this->meetingOf($event) === $slug
            || collect($this->patterns($slug))->contains(fn (string $pattern): bool => str_contains($title, $pattern))
            || ($usual->group !== null && $group !== null);

        return $isAboutMeeting && (
            $usual->group === null
            || $group === $usual->group
            // Another group's event renamed "Christmas social" may be for every group.
            || $this->groupIn($event->title) === null
            || $this->maySpeakForOtherGroups($event, $usual)
        );
    }

    /** Whether a group's event may also stand for others, such as "Groups 2 and 3 together". */
    private function maySpeakForOtherGroups(CalendarEvent $event, UsualMeetingSlot $usual): bool
    {
        if ($usual->group === null) {
            return false;
        }

        preg_match_all(self::GROUP, $event->title, $matches);

        return preg_match(self::SEVERAL_GROUPS, $event->title) === 1
            || array_diff(array_map(fn (string $number): string => "Group {$number}", $matches[1]), [$this->groupOf($event)]) !== [];
    }

    /** The meeting an event belongs to, if any. A meeting an admin chose outranks the series. */
    private function meetingOf(CalendarEvent $event): ?string
    {
        if ($event->meeting_slug !== null && ! $event->is_categorized_automatically) {
            return $event->meeting_slug;
        }

        return ($this->seriesMeetings[$event->seriesId() ?? ''] ?? null) ?: $event->meeting_slug;
    }

    private function groupOf(CalendarEvent $event): ?string
    {
        return ($this->seriesGroups[$event->seriesId() ?? ''] ?? null) ?: $this->groupIn($event->title);
    }

    private function groupIn(string $title): ?string
    {
        return preg_match(self::GROUP, $title, $matches) === 1 ? "Group {$matches[1]}" : null;
    }

    private function slot(CalendarEvent $event): string
    {
        return $event->start_datetime->format('N H:i');
    }

    private function isRunning(CalendarEvent $event): bool
    {
        return $event->status === CalendarEventStatus::Confirmed && ! CalendarTitle::isUnclear($event->title);
    }

    private function isCancelled(CalendarEvent $event, string $slug): bool
    {
        return $event->status === CalendarEventStatus::Cancelled
            || ($event->status === CalendarEventStatus::Confirmed && $this->saysItIsOff($event, $slug));
    }

    private function saysItIsOff(CalendarEvent $event, string $slug): bool
    {
        return CalendarTitle::saysItIsOff($event->title, $this->patterns($slug));
    }

    /** Where the event is if that is not the usual place, null if it is, or false if that is unclear. */
    private function place(CalendarEvent $event, string $slug, UsualMeetingSlot $usual): string|false|null
    {
        $title = mb_strtolower($event->title);
        $location = (string) $event->location;

        if ($location === '') {
            return $title !== $usual->title && preg_match(self::NAMES_A_PLACE, $title) === 1 ? false : null;
        }

        if (mb_strtolower($location) === $usual->location) {
            return null;
        }

        if (preg_match(self::ONLINE, $location) === 1) {
            return false;
        }

        if ($usual->group !== null) {
            // Bible study is in homes, whose addresses do not belong in a notice.
            return match (true) {
                CalendarPlace::isAtChurch($location) => 'the church',
                CalendarPlace::isPublicBuilding($location) => $location,
                default => null,
            };
        }

        $usualPlace = Meeting::query()->where('slug', $slug)->value('location');

        return CalendarPlace::isAtChurch($location) || strcasecmp($location, (string) $usualPlace) === 0 ? null : $location;
    }

    /** Event times are stored as UK wall-clock times. */
    private function ukDay(CalendarEvent $event): CarbonImmutable
    {
        return CarbonImmutable::parse($event->start_datetime->toDateString(), 'Europe/London');
    }

    /** @return list<string> In lower case */
    private function patterns(string $slug): array
    {
        return array_map(mb_strtolower(...), array_values(config("calendar.meeting_patterns.{$slug}.patterns", [])));
    }

    /**
     * The value that comes up most. Of several, the one that appears last.
     *
     * @param  Collection<int, covariant string>  $values
     */
    private function mostCommon(Collection $values): string
    {
        $counts = [];
        foreach ($values as $value) {
            $count = ($counts[$value] ?? 0) + 1;
            unset($counts[$value]);
            $counts[$value] = $count;
        }

        $most = $counts === [] ? 0 : max($counts);

        return (string) collect($counts)->filter(fn (int $count): bool => $count === $most)->keys()->last();
    }
}
