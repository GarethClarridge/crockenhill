<?php

declare(strict_types=1);

namespace App\Services\Calendar;

use App\Actions\FillRotaNotices;
use App\Exceptions\CalendarSyncAlreadyRunning;
use App\Models\CalendarEvent;
use App\Models\CalendarSync;
use App\Models\Meeting;
use App\Models\ProjectorCalendarSlot;
use App\Services\Public\PublicMeetingReadModelCache;
use App\Traits\SanitizesLogData;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Google\Service\Calendar\EventDateTime;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Spatie\GoogleCalendar\Event;

class GoogleCalendarSyncService
{
    use SanitizesLogData;

    /** Held by every sync, whether the scheduler, the command or the admin button starts it. */
    public const string LOCK_NAME = 'calendar-sync';

    /** A run that never releases the lock stops blocking others after this long. */
    public const int LOCK_SECONDS = 1800;

    /** @var array<int, string>|null */
    private ?array $knownMeetingSlugs = null;

    private const array PROJECTOR_NOTICE_SLUGS = ['members-meeting', 'trustees-meeting'];

    public function __construct(
        private readonly PublicMeetingReadModelCache $publicMeetingReadModelCache,
        private readonly FillRotaNotices $fillRotaNotices,
    ) {}

    /**
     * @return array<string, mixed>
     *
     * @throws CalendarSyncAlreadyRunning
     * @throws \Exception
     */
    public function syncFromGoogleCalendar(): array
    {
        $lock = Cache::lock(self::LOCK_NAME, self::LOCK_SECONDS);

        if (! $lock->get()) {
            throw new CalendarSyncAlreadyRunning;
        }

        try {
            return $this->performSync();
        } finally {
            $lock->release();
        }
    }

    /**
     * @return array<string, mixed>
     *
     * @throws \Exception
     */
    private function performSync(): array
    {
        $syncedAt = now();
        $startDate = now()->subMonths(config('calendar.sync_window.past_months', 3));
        $endDate = now()->addYears(config('calendar.sync_window.future_years', 2));

        try {
            $googleEvents = $this->fetchEventsFromGoogle($startDate, $endDate);
        } catch (\Exception $e) {
            Log::error('Failed to fetch events from Google Calendar', $this->sanitizeArrayForLog([
                'error' => $e->getMessage(),
            ]));
            throw $e;
        }

        $existingEventIds = CalendarEvent::query()->whereBetween('start_datetime', [$startDate, $endDate])
            ->pluck('google_event_id')
            ->toArray();

        // Track seen and processed separately: an event that Google returned but failed
        // to process must NOT be deleted — only events absent from Google entirely should be.
        $seenUpstreamIds = [];
        $processedEventIds = [];
        $nonPublicIds = [];
        $projectorSlots = [];
        $unusableProjectorSlots = 0;
        $skippedEvents = [];
        $failedEvents = [];

        foreach ($googleEvents as $googleEvent) {
            $title = trim((string) $googleEvent->googleEvent->getSummary());
            $visibility = $googleEvent->googleEvent->getVisibility();
            $projectorOnly = str_starts_with(strtolower($title), '[projector');
            $publishable = in_array($visibility, [null, 'default', 'public'], true)
                && $title !== '' && strcasecmp($title, 'Busy') !== 0;

            if (! $publishable || $projectorOnly) {
                $nonPublicIds[] = (string) $googleEvent->googleEvent->getId();

                if ($publishable && $googleEvent->googleEvent->getStatus() === 'confirmed'
                    && preg_match('/^\[projector:([a-z-]+)\]\s+\S/Di', $title, $matches) === 1
                    && in_array(strtolower($matches[1]), self::PROJECTOR_NOTICE_SLUGS, true)) {
                    try {
                        $rawStart = $this->timedValue($googleEvent->googleEvent->getStart());
                        $rawEnd = $this->timedValue($googleEvent->googleEvent->getEnd());
                        if (! $rawStart || ! $rawEnd) {
                            $unusableProjectorSlots++;
                            $this->logUnusableProjectorSlot($googleEvent, 'it has no start or end time');
                            $skippedEvents[] = $googleEvent;

                            continue;
                        }
                        $start = Carbon::parse($rawStart);
                        $end = Carbon::parse($rawEnd);

                        if ($end->gt($start)) {
                            $projectorSlots[] = [
                                'notice_slug' => strtolower($matches[1]),
                                'start_datetime' => $start->copy()->setTimezone('Europe/London')->toDateTimeString(),
                                'end_datetime' => $end->copy()->setTimezone('Europe/London')->toDateTimeString(),
                            ];

                            continue;
                        }

                        $unusableProjectorSlots++;
                        $this->logUnusableProjectorSlot($googleEvent, 'it does not end after it starts');
                    } catch (\Exception) {
                        // Never let one invalid projector time block the visibility cleanup.
                        $unusableProjectorSlots++;
                        $this->logUnusableProjectorSlot($googleEvent, 'its times could not be read');
                    }
                }

                $skippedEvents[] = $googleEvent;

                continue;
            }

            /** @phpstan-ignore property.notFound (read through Event::__get) */
            $seenUpstreamIds[] = $googleEvent->id;
            try {
                $this->syncSingleEvent($googleEvent);
                /** @phpstan-ignore property.notFound (read through Event::__get) */
                $processedEventIds[] = $googleEvent->id;
            } catch (\Throwable $e) {
                $skippedEvents[] = $googleEvent;
                // An all-day event is never copied, which matters only when there is a copy from before it was one.
                if (! $this->isAllDay($googleEvent->googleEvent->getStart()) || in_array($googleEvent->googleEvent->getId(), $existingEventIds, true)) {
                    $failedEvents[] = $googleEvent;
                }
                Log::warning('Failed to sync single event', $this->sanitizeArrayForLog([
                    /** @phpstan-ignore property.notFound (read through Event::__get) */
                    'event_id' => (string) $googleEvent->id,
                    'error' => $e->getMessage(),
                ]));
            }
        }

        // A visibility change must remove the public copy even if it previously
        // had a different date outside the current sync window.
        $deletedEventIds = array_values(array_unique(array_merge(
            array_diff($existingEventIds, $seenUpstreamIds),
            array_filter($nonPublicIds),
        )));

        // A mass delete dispatches no per-model events, so CalendarEventObserver
        // never sees the removals — capture the affected meetings first and forget
        // their public read models explicitly.
        $affectedMeetingSlugs = CalendarEvent::query()
            ->whereIn('google_event_id', $deletedEventIds)
            ->whereNotNull('meeting_slug')
            ->distinct()
            ->pluck('meeting_slug');

        $skippedDates = $this->skippedDates($skippedEvents, $startDate, $endDate);
        $failedDates = $this->skippedDates($failedEvents, $startDate, $endDate);

        $deletedCount = DB::transaction(function () use ($deletedEventIds, $projectorSlots, $skippedDates, $failedDates, $syncedAt): int {
            $deleted = CalendarEvent::query()->whereIn('google_event_id', $deletedEventIds)->delete();

            // Store only the fields the public projector feed needs. No event
            // title, description, location or guests are copied to this table.
            ProjectorCalendarSlot::query()->delete();
            foreach (array_chunk($projectorSlots, 250) as $batch) {
                ProjectorCalendarSlot::query()->insert($batch);
            }

            CalendarSync::query()->delete();
            if ($skippedDates !== null) {
                CalendarSync::query()->create(['synced_at' => $syncedAt, 'skipped_dates' => $skippedDates, 'failed_dates' => $failedDates]);
            }

            return $deleted;
        });

        foreach ($affectedMeetingSlugs as $meetingSlug) {
            $this->publicMeetingReadModelCache->forgetBySlug($meetingSlug);
        }

        try {
            $this->fillRotaNotices->execute($nonPublicIds);
        } catch (\Throwable $e) {
            // The calendar itself is copied, and the rota keeps the notices it had.
            report($e);
        }

        $uncategorizedCount = CalendarEvent::query()->whereBetween('start_datetime', [$startDate, $endDate])
            ->whereNull('meeting_slug')
            ->count();

        $skippedCount = count(array_diff($seenUpstreamIds, $processedEventIds)) + $unusableProjectorSlots;

        Log::info('Google Calendar sync completed', $this->sanitizeArrayForLog([
            'processed_events' => count($processedEventIds),
            'skipped_events' => $skippedCount,
            'deleted_events' => $deletedCount,
            'uncategorized_events' => $uncategorizedCount,
            'sync_window' => [$startDate->format('Y-m-d'), $endDate->format('Y-m-d')],
        ]));

        return [
            'processed_events' => count($processedEventIds),
            'skipped_events' => $skippedCount,
            'deleted_events' => $deletedCount,
            'uncategorized_events' => $uncategorizedCount,
            'start_date' => $startDate->format('Y-m-d'),
            'end_date' => $endDate->format('Y-m-d'),
        ];
    }

    /**
     * The UK days on which this sync left out an event, so that nothing is concluded from a gap in
     * the copied calendar on those days. A projector-only notice that was understood is no gap.
     *
     * @param  list<Event>  $events
     * @return list<string>|null Null when an event's day cannot be read, as it could be any day
     */
    private function skippedDates(array $events, Carbon $windowStart, Carbon $windowEnd): ?array
    {
        $dates = [];

        try {
            foreach ($events as $event) {
                $start = $this->ukTime($event->googleEvent->getStart());
                $end = $this->ukTime($event->googleEvent->getEnd());
                if ($start === null || $end === null) {
                    return null;
                }

                // An event ends as its last moment passes, so one ending at midnight is not on the next day.
                $lastDay = $end->subSecond()->min($windowEnd)->toDateString();
                for ($day = $start->max($windowStart)->startOfDay(); $day->toDateString() <= $lastDay; $day = $day->addDay()) {
                    $dates[] = $day->toDateString();
                }

                $dates[] = $start->toDateString();
            }
        } catch (\Exception) {
            return null;
        }

        // An event that failed keeps its earlier copy, which may be on a different day.
        $copies = CalendarEvent::query()
            ->whereIn('google_event_id', array_map(fn (Event $event): string => (string) $event->googleEvent->getId(), $events))
            ->get(['start_datetime'])
            ->map(fn (CalendarEvent $event): string => $event->start_datetime->toDateString())
            ->all();

        return array_values(array_unique([...$dates, ...$copies]));
    }

    private function ukTime(?EventDateTime $value): ?CarbonImmutable
    {
        $time = $value?->getDateTime() ?: $value?->getDate();

        return blank($time) ? null : CarbonImmutable::parse($time, 'Europe/London')->setTimezone('Europe/London');
    }

    private function logUnusableProjectorSlot(Event $googleEvent, string $reason): void
    {
        Log::warning('Skipped projector calendar slot', $this->sanitizeArrayForLog([
            'event_id' => (string) $googleEvent->googleEvent->getId(),
            'reason' => $reason,
        ]));
    }

    private function isAllDay(?EventDateTime $start): bool
    {
        return (string) $start?->getDate() !== '';
    }

    private function timedValue(?EventDateTime $value): ?string
    {
        return $value?->getDateTime();
    }

    /**
     * Fetch events from the Google Calendar API for the given window.
     *
     * Extracted as a protected method so tests can substitute a known event list
     * without requiring a live Google Calendar connection.
     *
     * @return Collection<int, Event>
     */
    protected function fetchEventsFromGoogle(Carbon $startDate, Carbon $endDate): Collection
    {
        return Event::get(
            $startDate,
            $endDate,
            [
                'singleEvents' => true,
                'orderBy' => 'startTime',
            ]
        );
    }

    public function syncSingleEvent(Event $googleEvent): CalendarEvent
    {
        if ($this->isAllDay($googleEvent->googleEvent->getStart())) {
            throw new \RuntimeException('All-day events are not supported: give the event a start and end time.');
        }

        $meetingSlug = $this->determineMeetingSlug($googleEvent);

        // Access extended properties from the underlying Google Calendar event
        $extendedProperties = $googleEvent->googleEvent->getExtendedProperties();
        $speaker = null;

        /** @phpstan-ignore if.alwaysTrue (Google types this as always set, but an event can have none) */
        if ($extendedProperties) {
            $speaker = $extendedProperties['private']['speaker_name'] ?? null;
        }

        $attributes = [
            'meeting_slug' => $meetingSlug,
            /** @phpstan-ignore property.notFound (read through Event::__get) */
            'title' => $googleEvent->name,
            /** @phpstan-ignore property.notFound (read through Event::__get) */
            'description' => $googleEvent->description,
            'speaker' => $speaker,
            /** @phpstan-ignore property.notFound (read through Event::__get) */
            'location' => $googleEvent->location,
            /** @phpstan-ignore property.notFound (read through Event::__get) */
            'start_datetime' => $googleEvent->startDateTime,
            /** @phpstan-ignore property.notFound (read through Event::__get) */
            'end_datetime' => $googleEvent->endDateTime,
            'status' => $googleEvent->status ?? 'confirmed',
            'is_categorized_automatically' => true,
        ];

        // The manual-categorisation check and the write must be atomic: an
        // administrator can categorise the event between an unlocked read and
        // the upsert, and the sync would then overwrite that manual choice
        // with its pattern-derived slug. Locking the row for the duration of
        // the decision makes a concurrent manual write wait until this
        // transaction commits (after which the manual write wins), or commit
        // first (in which case the locked read sees the manual flag).
        return DB::transaction(function () use ($googleEvent, $attributes): CalendarEvent {
            $existingEvent = CalendarEvent::query()
                /** @phpstan-ignore property.notFound (read through Event::__get) */
                ->where('google_event_id', $googleEvent->id)
                ->lockForUpdate()
                ->first();

            if ($existingEvent?->is_categorized_automatically === false) {
                unset($attributes['meeting_slug'], $attributes['is_categorized_automatically']);
            }

            return CalendarEvent::query()->updateOrCreate(
                /** @phpstan-ignore property.notFound (read through Event::__get) */
                ['google_event_id' => $googleEvent->id],
                $attributes
            );
        });
    }

    private function determineMeetingSlug(Event $googleEvent): ?string
    {
        /** @phpstan-ignore property.notFound (read through Event::__get) */
        $title = strtolower($googleEvent->name);
        $patterns = config('calendar.meeting_patterns');

        foreach ($patterns as $meetingSlug => $config) {
            foreach ($config['patterns'] as $pattern) {
                $searchPattern = $config['case_insensitive'] ? strtolower($pattern) : $pattern;
                if (str_contains($title, $searchPattern)) {
                    return $this->isKnownMeetingSlug($meetingSlug) ? $meetingSlug : null;
                }
            }
        }

        return null;
    }

    private function isKnownMeetingSlug(string $slug): bool
    {
        if ($this->knownMeetingSlugs === null) {
            $this->knownMeetingSlugs = Meeting::query()
                ->orderBy('slug')
                ->pluck('slug')
                ->all();
        }

        return in_array($slug, $this->knownMeetingSlugs, true);
    }
}
