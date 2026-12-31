<?php

declare(strict_types=1);

namespace App\Services\Rota;

use App\Data\NoticeEvent;
use App\Data\NoticeLine;
use App\Data\SundayNotice;
use App\Models\RotaNotice;
use App\Models\RotaNoticeCalendar;
use App\Models\RotaSunday;
use Carbon\CarbonImmutable;

/**
 * One Sunday's notices: the calendar's own, with what admins have changed put over them.
 *
 * An admin's change stays with its calendar events whatever happens to them. When they are no longer
 * as they were, the notice is marked and shows what the calendar says now.
 */
class SundayNotices
{
    /** The last day a Sunday's notices look ahead to: one calendar month later, that day included. */
    public static function lastDay(RotaSunday $sunday): CarbonImmutable
    {
        return CarbonImmutable::parse($sunday->date->toDateString(), 'UTC')->addMonthNoOverflow();
    }

    /** @return list<SundayNotice> In date order, then those an admin added. Removed ones are included. */
    public function for(RotaSunday $sunday): array
    {
        $calendar = RotaNoticeCalendar::query()->where('rota_sunday_id', $sunday->id)->first()?->noticeEvents() ?? [];
        $notices = [];
        $spokenFor = [];

        foreach (RotaNotice::query()->where('rota_sunday_id', $sunday->id)->orderBy('id')->get() as $change) {
            $keys = array_column($change->noticeEvents(), 'key');
            $events = array_values(array_filter($calendar, fn (NoticeEvent $event): bool => in_array($event->key, $keys, true)));
            $spokenFor = [...$spokenFor, ...$keys];

            // Nothing is left to say about a removed notice once its events have gone too.
            if ($change->is_removed && $change->events !== null && $events === []) {
                continue;
            }

            $notices[] = [$events[0]->first ?? $change->noticeEvents()[0]->first ?? '9999', $this->changed($change, $events)];
        }

        foreach (NoticeLine::from(array_values(array_filter($calendar, fn (NoticeEvent $event): bool => ! in_array($event->key, $spokenFor, true)))) as $line) {
            $notices[] = [$line->events[0]->first, new SundayNotice('c-'.NoticeEvent::fingerprint($line->events), $line->text, $line->events)];
        }

        usort($notices, fn (array $a, array $b): int => $a[0] <=> $b[0]);

        return array_column($notices, 1);
    }

    /** @param  list<NoticeEvent>  $events */
    private function changed(RotaNotice $change, array $events): SundayNotice
    {
        $now = NoticeEvent::fingerprint($events);
        $isOutOfDate = $change->events !== null && $now !== NoticeEvent::fingerprint($change->noticeEvents());
        $calendarText = $events === [] ? null : self::words($events);

        return new SundayNotice(
            "n-{$change->id}-{$change->version}-{$now}",
            $change->text ?? (string) $calendarText,
            $events,
            $change->id,
            isAdded: $change->events === null,
            isRemoved: $change->is_removed,
            isReworded: $change->text !== null,
            isOutOfDate: $isOutOfDate,
            calendarText: $calendarText,
        );
    }

    /** @param  list<NoticeEvent>  $events */
    public static function words(array $events): string
    {
        return implode('. ', array_column(NoticeLine::from($events), 'text'));
    }
}
