<?php

declare(strict_types=1);

namespace App\Services\Calendar;

use App\Data\CalendarServiceReading;
use App\Enums\CalendarEventStatus;
use App\Enums\CalendarServiceStatus;
use App\Enums\SermonService;
use App\Models\CalendarEvent;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Works out what the synced church calendar says about a Sunday's morning or evening service.
 *
 * The one place for the rule in #1553, whose public notices are to use it as well:
 *
 * 1. An event that day matched to the service's meeting, or belonging to its weekly series. A
 *    repeating event's `google_event_id` starts with the series ID, even after it is renamed.
 * 2. Otherwise an event at that time of day matched to no meeting, such as a joint service.
 * 3. Otherwise there is no service, but only if the sync can be trusted for that day: the day's
 *    other service and a later service of this kind are both there. An empty or partial sync
 *    therefore says nothing.
 *
 * Event times are stored as UK wall-clock times.
 */
class SundayServiceCalendar
{
    private const array MEETING_SLUGS = ['morning' => 'sunday-mornings', 'evening' => 'sunday-evenings'];

    private const string CHURCH = 'crockenhill baptist church';

    /** What Google adds to a series ID for one occurrence, and for a series split part-way. */
    private const string OCCURRENCE = '/(?:_R\d{8}(?:T\d{6}Z?)?)?_\d{8}(?:T\d{6}Z?)?$/';

    /**
     * @param  list<string>  $dates  Sundays, as Y-m-d
     * @return array<string, array<string, CalendarServiceReading>> By date, then `morning` or `evening`
     */
    public function read(array $dates): array
    {
        if ($dates === []) {
            return [];
        }

        $series = $latest = [];
        foreach (self::MEETING_SLUGS as $service => $slug) {
            $matched = CalendarEvent::query()->where('meeting_slug', $slug)->get(['google_event_id', 'start_datetime']);
            $series[$service] = array_values($matched->map(fn (CalendarEvent $event): ?string => $this->seriesId($event))->filter()->unique()->all());
            $latest[$service] = $matched->max('start_datetime')?->toDateString() ?? '';
        }

        $eventsByDate = CalendarEvent::query()
            ->where('start_datetime', '>=', min($dates))
            ->where('start_datetime', '<', CarbonImmutable::parse(max($dates))->addDay())
            ->orderBy('start_datetime')
            ->orderBy('id')
            ->get()
            ->groupBy(fn (CalendarEvent $event): string => $event->start_datetime->toDateString());

        $readings = [];
        foreach ($dates as $date) {
            $events = $eventsByDate->get($date, new Collection);
            $found = [];
            foreach (array_keys(self::MEETING_SLUGS) as $service) {
                $found[$service] = $this->candidates($events, $service, $series[$service]);
            }

            foreach (array_keys(self::MEETING_SLUGS) as $service) {
                $other = $service === SermonService::Morning->value ? SermonService::Evening->value : SermonService::Morning->value;
                $syncCoversDay = $latest[$service] > $date
                    && $found[$other]->contains(fn (CalendarEvent $event): bool => ! $this->isCancelled($event, $other));
                $readings[$date][$service] = $this->reading($found[$service], $service, $syncCoversDay);
            }
        }

        return $readings;
    }

    /**
     * The day's events that could be this service, the likeliest first.
     *
     * @param  Collection<int, CalendarEvent>  $events
     * @param  list<string>  $series
     * @return Collection<int, CalendarEvent>
     */
    private function candidates(Collection $events, string $service, array $series): Collection
    {
        $own = $events->filter(fn (CalendarEvent $event): bool => $event->meeting_slug === self::MEETING_SLUGS[$service]
            || in_array($this->seriesId($event), $series, true));

        $unmatched = $events->filter(fn (CalendarEvent $event): bool => $event->meeting_slug === null
            && ($service === SermonService::Morning->value ? $event->start_datetime->hour < 12 : $event->start_datetime->hour >= 17));

        return $own->concat($unmatched)->unique('id')->values();
    }

    /** @param Collection<int, CalendarEvent> $candidates */
    private function reading(Collection $candidates, string $service, bool $syncCoversDay): CalendarServiceReading
    {
        // A cancelled service may be replaced by a separate event, such as a joint service.
        $event = $candidates->first(fn (CalendarEvent $event): bool => ! $this->isCancelled($event, $service));

        if ($event === null) {
            return new CalendarServiceReading(
                $candidates->isNotEmpty() || $syncCoversDay ? CalendarServiceStatus::NotHeld : CalendarServiceStatus::Unknown,
                $candidates->first(),
            );
        }

        return new CalendarServiceReading(match (true) {
            $event->status !== CalendarEventStatus::Confirmed => CalendarServiceStatus::Unknown,
            blank($event->location) || str_contains(mb_strtolower($event->location), self::CHURCH) => CalendarServiceStatus::AtChurch,
            default => CalendarServiceStatus::Elsewhere,
        }, $event);
    }

    /** Whether this service is off. A title may instead cancel the day's other service. */
    private function isCancelled(CalendarEvent $event, string $service): bool
    {
        if ($event->status === CalendarEventStatus::Cancelled) {
            return true;
        }

        $other = $service === SermonService::Morning->value ? SermonService::Evening->value : SermonService::Morning->value;
        $title = preg_replace("/\\b{$other}(?: service)?(?: is)? cancell?ed\\b/i", '', $event->title);

        return preg_match("/\\bcancell?ed\\b|\\bno (?:sunday )?(?:{$service} )?service\\b/i", (string) $title) === 1;
    }

    private function seriesId(CalendarEvent $event): ?string
    {
        $series = preg_replace(self::OCCURRENCE, '', $event->google_event_id);

        return $series === $event->google_event_id ? null : $series;
    }
}
