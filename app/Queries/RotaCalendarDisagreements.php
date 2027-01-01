<?php

declare(strict_types=1);

namespace App\Queries;

use App\Data\CalendarServiceReading;
use App\Enums\CalendarServiceStatus;
use App\Models\RotaServicePlan;
use App\Models\RotaSunday;
use App\Services\Calendar\SundayServiceCalendar;
use Illuminate\Support\Collection;

/**
 * Where the rota and the church calendar disagree about whether a service is held at the church.
 *
 * Only a warning for admins: the calendar stays the source for public notices, and nothing here
 * writes to it.
 */
class RotaCalendarDisagreements
{
    public function __construct(private readonly SundayServiceCalendar $calendar) {}

    /**
     * @param  Collection<int, RotaSunday>  $sundays
     * @return array<int, string> What disagrees, by service plan ID
     */
    public function for(Collection $sundays): array
    {
        $readings = $this->calendar->read(array_values($sundays->map(fn (RotaSunday $sunday): string => $sunday->date->toDateString())->all()));
        $warnings = [];

        foreach ($sundays as $sunday) {
            foreach ($sunday->servicePlans as $plan) {
                $reading = $readings[$sunday->date->toDateString()][$plan->service->value] ?? null;
                $warning = $reading === null ? null : $this->warning($plan, $reading);

                if ($warning !== null) {
                    $warnings[$plan->id] = $warning;
                }
            }
        }

        return $warnings;
    }

    private function warning(RotaServicePlan $plan, CalendarServiceReading $reading): ?string
    {
        $event = $reading->event;

        if ($plan->not_held_here) {
            return $reading->status === CalendarServiceStatus::AtChurch && $event !== null
                ? "The calendar still has “{$event->title}” at {$event->start_datetime->format('g:ia')}."
                : null;
        }

        return match ($reading->status) {
            CalendarServiceStatus::NotHeld => "The calendar has no {$plan->service->value} service.",
            CalendarServiceStatus::Elsewhere => "The calendar has this service at {$event?->location}.",
            default => null,
        };
    }
}
