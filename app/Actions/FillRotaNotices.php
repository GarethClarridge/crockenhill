<?php

declare(strict_types=1);

namespace App\Actions;

use App\Data\NoticeEvent;
use App\Data\RotaDateRange;
use App\Models\CalendarEvent;
use App\Models\CalendarSync;
use App\Models\RotaNoticeCalendar;
use App\Models\RotaSunday;
use App\Services\Calendar\CalendarNoticeEvents;
use App\Services\Rota\SundayNotices;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;

/**
 * Gives every coming Sunday on the rota its own copy of the calendar for the month its notices cover.
 * Run after each finished sync, and when Sundays are added. It never touches an admin's changes or a
 * Sunday that has passed.
 *
 * What the calendar shows is always taken. An event that has gone is only believed to be deleted when
 * the sync finished with nothing it could not place, and the calendar still has something on a later
 * day: Google lists events in date order, so an empty or cut-short answer has nothing after the gap.
 * One the calendar still has, but which must not be shown, always goes.
 */
class FillRotaNotices
{
    public function __construct(
        private readonly CalendarNoticeEvents $calendar,
    ) {}

    /** @param  list<string>  $hiddenEventIds  Google IDs of events the calendar has made private, or otherwise not for showing */
    public function execute(array $hiddenEventIds = []): void
    {
        $today = RotaDateRange::today();
        $sundays = RotaSunday::query()->where('date', '>=', $today->toDateString())->orderBy('date')->get(['id', 'date']);
        $last = $sundays->last();

        if ($last === null) {
            return;
        }

        $events = $this->calendar->between($today, SundayNotices::lastDay($last));
        $known = CalendarEvent::query()->pluck('google_event_id')->map(CalendarEvent::lastingKey(...))->flip()->all();
        $hidden = array_flip(array_map(CalendarEvent::lastingKey(...), $hiddenEventIds));
        $lastCopied = CalendarEvent::query()->max('start_datetime');
        $lastCopiedDay = is_string($lastCopied) ? CarbonImmutable::parse($lastCopied)->toDateString() : '';
        $sync = CalendarSync::query()->first();
        /** @var Collection<int, RotaNoticeCalendar> $copies */
        $copies = RotaNoticeCalendar::query()->whereIn('rota_sunday_id', $sundays->modelKeys())->get()->keyBy('rota_sunday_id');

        foreach ($sundays as $sunday) {
            $date = $sunday->date->toDateString();
            $copy = $copies->get($sunday->id);

            // The calendar is copied a year ahead, so it says nothing yet about a Sunday after that.
            if ($copy === null && $lastCopiedDay < $date) {
                continue;
            }

            $current = array_values(array_filter($events, fn (NoticeEvent $event): bool => $event->isWithin($date, SundayNotices::lastDay($sunday)->toDateString())));
            $unexplained = array_values(array_filter($copy?->noticeEvents() ?? [], fn (NoticeEvent $event): bool => ! isset($known[$event->key]) && ! isset($hidden[$event->key])
                && ($sync === null || $event->first >= $lastCopiedDay)));

            $isWhole = $sync !== null && $unexplained === [] && ! $sync->failedBetween($date, SundayNotices::lastDay($sunday)->toDateString());

            RotaNoticeCalendar::query()->updateOrCreate(['rota_sunday_id' => $sunday->id], [
                'events' => array_map(fn (NoticeEvent $event): array => $event->toArray(), [...$current, ...$unexplained]),
                'read_at' => $isWhole ? $sync->synced_at : $copy?->read_at,
            ]);
        }
    }
}
