<?php

declare(strict_types=1);

namespace App\Services\Calendar;

use App\Data\CalendarServiceReading;
use App\Enums\CalendarEventStatus;
use App\Enums\CalendarServiceStatus;
use App\Enums\SermonService;
use App\Models\CalendarEvent;
use App\Models\CalendarSync;
use App\Support\CalendarTitle;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Works out what the synced church calendar says about a Sunday's morning or evening service.
 *
 * The one place for this rule: `MeetingChangeNotices` tells visitors about it, and the rota warns when
 * it disagrees. A wrong answer is worse than none, so anything unclear is `Unknown`:
 *
 * 1. An event that day belonging to the service: in its weekly series, or matched to its meeting. A
 *    repeating event's `google_event_id` starts with the series ID, even after it is renamed or
 *    moved. No event belongs to both services.
 * 2. Otherwise the only separate event at that time of day whose title says it is a shared service,
 *    such as "Joint service" or "5 Churches". No other separate event counts as the service.
 * 3. Otherwise there is no service if the calendar says plainly that it is cancelled. A title that
 *    leaves it in doubt, such as "Evening service cancelled?", is `Unknown`.
 * 4. Otherwise there is no service only if nothing unexplained is on at that time, the day's other
 *    service and a later service of this kind are confirmed, and the sync left out no event that
 *    day. An empty or partial sync therefore says nothing.
 *
 * Event times are stored as UK wall-clock times.
 */
class SundayServiceCalendar
{
    private const array MEETING_SLUGS = ['morning' => 'sunday-mornings', 'evening' => 'sunday-evenings'];

    private const string CHURCH = 'crockenhill baptist church';

    /** A title that is plainly a service shared with other churches, not something arranged around one. */
    private const string SHARED_SERVICE = '/^(?:the )?(?:'
        .'(?:5|five)[ -]churches'
        .'|(?:(?:5|five)[ -]churches|joint|united|combined)(?: (?:joint|united|combined|church|churches|sunday|morning|evening|carol|communion|worship|praise))* service'
        .'(?=\s*[^\w\s]|\s+(?:at|with|in|for)\b|$)(?!.*\b(?:no|not|rehears\w*|practice|prep\w*|plan\w*|meeting|committee|set[ -]?up)\b).*'
        .')$/i';

    /** What a service is called in its own titles, and what a shared service is called. */
    private const array NAMES = [
        'morning' => ['sunday morning service', 'morning services', 'morning service', 'sunday am', 'services', 'service'],
        'evening' => ['sunday evening service', 'evening services', 'evening service', 'sunday pm', 'services', 'service'],
    ];

    private const array SHARED_NAMES = ['joint', 'united', 'combined', '5 churches', 'five churches'];

    /** A title suggesting the service may be elsewhere, so that an empty place cannot mean the church. */
    private const string PERHAPS_ELSEWHERE = '/\b(?:joint|united|combined|(?:5|five)[ -]churches)\b|\bat (?!\d|crockenhill\b)/i';

    /**
     * @param  list<string>  $dates  Sundays, as Y-m-d
     * @return array<string, array<string, CalendarServiceReading>> By date, then `morning` or `evening`
     */
    public function read(array $dates): array
    {
        if ($dates === []) {
            return [];
        }

        $matched = CalendarEvent::query()
            ->whereIn('meeting_slug', self::MEETING_SLUGS)
            ->get(['id', 'google_event_id', 'meeting_slug', 'title', 'start_datetime', 'status', 'is_categorized_automatically']);
        $series = $this->seriesServices($matched);
        $latest = [];
        foreach (array_keys(self::MEETING_SLUGS) as $service) {
            $latest[$service] = $matched
                ->filter(fn (CalendarEvent $event): bool => $event->status === CalendarEventStatus::Confirmed
                    && $this->serviceOf($event, $series) === $service
                    && ! $this->isCancelled($event, $service)
                    && ! $this->isUnclear($event, $service))
                ->max('start_datetime')?->toDateString() ?? '';
        }

        $eventsByDate = CalendarEvent::query()
            ->where('start_datetime', '>=', min($dates))
            ->where('start_datetime', '<', CarbonImmutable::parse(max($dates))->addDay())
            ->orderBy('start_datetime')
            ->orderBy('id')
            ->get()
            ->groupBy(fn (CalendarEvent $event): string => $event->start_datetime->toDateString());

        $sync = CalendarSync::query()->first();

        $readings = [];
        foreach ($dates as $date) {
            $events = $eventsByDate->get($date, new Collection);
            $found = [];
            foreach (array_keys(self::MEETING_SLUGS) as $service) {
                $found[$service] = $this->reading($events, $service, $series);
            }

            foreach (array_keys(self::MEETING_SLUGS) as $service) {
                $readings[$date][$service] = $found[$service] ?? new CalendarServiceReading(
                    $latest[$service] > $date && $sync?->skipped($date) !== true && $this->showsDayIsSynced($found[$this->otherService($service)], $service)
                        ? CalendarServiceStatus::NotHeld
                        : CalendarServiceStatus::Unknown,
                );
            }
        }

        return $readings;
    }

    /**
     * What the day's events say about the service, or null when none of them bears on it.
     *
     * @param  Collection<int, CalendarEvent>  $events
     * @param  array<string, string>  $series
     */
    private function reading(Collection $events, string $service, array $series): ?CalendarServiceReading
    {
        $own = $events->filter(fn (CalendarEvent $event): bool => $this->serviceOf($event, $series) === $service);
        $undecided = $own->first(fn (CalendarEvent $event): bool => ! in_array($event->status, [CalendarEventStatus::Confirmed, CalendarEventStatus::Cancelled], true));

        if ($undecided !== null) {
            return new CalendarServiceReading(CalendarServiceStatus::Unknown, $undecided, inDoubt: $this->notCancelled($own, $service));
        }

        [$cancelled, $running] = $own->partition(fn (CalendarEvent $event): bool => $this->isCancelled($event, $service));
        $unclear = $running->first(fn (CalendarEvent $event): bool => $this->isUnclear($event, $service));

        if ($unclear !== null) {
            return new CalendarServiceReading(CalendarServiceStatus::Unknown, $unclear, inDoubt: array_values($running->all()));
        }

        if ($running->isNotEmpty()) {
            $places = $running->map(fn (CalendarEvent $event): CalendarServiceStatus => $this->place($event))->unique(null, true);
            $status = $places->count() === 1 && ! $this->contradict($cancelled, $running) ? $places->firstOrFail() : CalendarServiceStatus::Unknown;

            return new CalendarServiceReading(
                $status,
                $running->first(),
                $running->unique(fn (CalendarEvent $event): string => $event->start_datetime->format('H:i').' '.$this->placeName($event))->count() === 1,
                inDoubt: $status === CalendarServiceStatus::Unknown ? array_values($running->all()) : [],
            );
        }

        $separate = $events->filter(fn (CalendarEvent $event): bool => $event->status !== CalendarEventStatus::Cancelled
            && $event->meeting_slug === null
            && $this->serviceOf($event, $series) === null
            && ! $this->startsInWindow($event, $this->otherService($service)));
        $replacements = $separate->filter(fn (CalendarEvent $event): bool => preg_match(self::SHARED_SERVICE, $event->title) === 1
            && ! $this->isCancelled($event, $service, self::SHARED_NAMES));

        if ($replacements->isNotEmpty()) {
            $replacement = $replacements->firstOrFail();
            $isClear = $replacements->count() === 1
                && $replacement->status === CalendarEventStatus::Confirmed
                && $this->startsInWindow($replacement, $service)
                && ! CalendarTitle::isUnclear($replacement->title);

            return new CalendarServiceReading($isClear ? $this->place($replacement) : CalendarServiceStatus::Unknown, $replacement, isServiceEvent: false);
        }

        if ($cancelled->isNotEmpty()) {
            return new CalendarServiceReading(CalendarServiceStatus::NotHeld, $cancelled->first());
        }

        $unexplained = $separate->first(fn (CalendarEvent $event): bool => $this->startsInWindow($event, $service));

        return $unexplained === null ? null : new CalendarServiceReading(CalendarServiceStatus::Unknown, $unexplained, isServiceEvent: false);
    }

    /**
     * @param  Collection<int, CalendarEvent>  $events
     * @return list<CalendarEvent>
     */
    private function notCancelled(Collection $events, string $service): array
    {
        return array_values($events->reject(fn (CalendarEvent $event): bool => $this->isCancelled($event, $service))->all());
    }

    /**
     * Whether the day's other service shows that the sync covers the day. It does not when it is on
     * at this service's time, as it may then be standing in for both.
     */
    private function showsDayIsSynced(?CalendarServiceReading $other, string $service): bool
    {
        return $other?->event !== null
            && in_array($other->status, [CalendarServiceStatus::AtChurch, CalendarServiceStatus::Elsewhere], true)
            && ! $this->startsInWindow($other->event, $service);
    }

    /**
     * Which service each weekly series is, going by most of its occurrences: one renamed "Evening
     * service (morning service cancelled)" is matched to the wrong meeting.
     *
     * @param  Collection<int, CalendarEvent>  $matched
     * @return array<string, string> `morning` or `evening`, by series ID
     */
    private function seriesServices(Collection $matched): array
    {
        $counts = [];
        foreach ($matched as $event) {
            $id = $event->seriesId();
            if ($id !== null) {
                $counts[$id] ??= ['morning' => 0, 'evening' => 0];
                $counts[$id][$event->meeting_slug === self::MEETING_SLUGS['morning'] ? 'morning' : 'evening']++;
            }
        }

        return array_map(
            fn (array $count): string => $count['morning'] > $count['evening'] ? 'morning' : 'evening',
            array_filter($counts, fn (array $count): bool => $count['morning'] !== $count['evening']),
        );
    }

    /**
     * The one service an event belongs to, if any. A meeting an admin chose outranks the series.
     *
     * @param  array<string, string>  $series
     */
    private function serviceOf(CalendarEvent $event, array $series): ?string
    {
        $matched = array_search($event->meeting_slug, self::MEETING_SLUGS, true) ?: null;

        if ($event->meeting_slug !== null && ! $event->is_categorized_automatically) {
            return $matched;
        }

        return $series[$event->seriesId() ?? ''] ?? $matched;
    }

    private function place(CalendarEvent $event): CalendarServiceStatus
    {
        return match (true) {
            blank($event->location) => preg_match(self::PERHAPS_ELSEWHERE, $event->title) === 1 ? CalendarServiceStatus::Unknown : CalendarServiceStatus::AtChurch,
            str_contains(mb_strtolower($event->location), self::CHURCH) => CalendarServiceStatus::AtChurch,
            default => CalendarServiceStatus::Elsewhere,
        };
    }

    /**
     * Whether a separate "No evening service" sits beside the usual weekly event. A separate event
     * replacing a cancelled weekly one is no contradiction.
     *
     * @param  Collection<int, CalendarEvent>  $cancelled
     * @param  Collection<int, CalendarEvent>  $running
     */
    private function contradict(Collection $cancelled, Collection $running): bool
    {
        return $running->contains(fn (CalendarEvent $event): bool => $event->seriesId() !== null)
            && $cancelled->contains(fn (CalendarEvent $event): bool => $event->status === CalendarEventStatus::Confirmed && $event->seriesId() === null);
    }

    /** Only another church is told apart by name: the church itself is written in several ways. */
    private function placeName(CalendarEvent $event): string
    {
        return $this->place($event) === CalendarServiceStatus::Elsewhere ? mb_strtolower((string) $event->location) : '';
    }

    private function startsInWindow(CalendarEvent $event, string $service): bool
    {
        return $service === SermonService::Morning->value ? $event->start_datetime->hour < 12 : $event->start_datetime->hour >= 17;
    }

    private function otherService(string $service): string
    {
        return $service === SermonService::Morning->value ? SermonService::Evening->value : SermonService::Morning->value;
    }

    /**
     * @param  list<string>  $otherNames
     */
    private function isCancelled(CalendarEvent $event, string $service, array $otherNames = []): bool
    {
        return $event->status === CalendarEventStatus::Cancelled
            || CalendarTitle::saysItIsOff($this->titleFor($event, $service), [...self::NAMES[$service], ...$otherNames]);
    }

    /** Whether the title of a service that is not cancelled leaves that in doubt. */
    private function isUnclear(CalendarEvent $event, string $service): bool
    {
        return CalendarTitle::isUnclear($this->titleFor($event, $service));
    }

    /** The title without any words that cancel only the day's other service. */
    private function titleFor(CalendarEvent $event, string $service): string
    {
        $other = $this->otherService($service);

        return (string) preg_replace("/\\b(?:{$other}(?: service)?(?: is)? cancell?ed|no (?:sunday )?{$other}(?: service)?)\\b/i", '', $event->title);
    }
}
