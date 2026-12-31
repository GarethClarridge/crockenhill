<?php

declare(strict_types=1);

namespace App\Services\Rota;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Validator;
use RuntimeException;

/**
 * The England and Wales bank holidays kept in resources/bank-holidays.json, whole years at a time.
 */
class BankHolidays
{
    /** @var list<string> As Y-m-d, in order */
    private readonly array $dates;

    public function __construct()
    {
        /** @var array{events: list<array{date: string}>} $stored */
        $stored = File::json($this->path(), JSON_THROW_ON_ERROR);

        $this->dates = array_column($stored['events'], 'date');
    }

    /** Whether there is a bank holiday from the Friday before this Sunday to the Monday after it. */
    public function areBeside(CarbonImmutable $sunday): bool
    {
        [$friday, $monday] = [$sunday->subDays(2)->toDateString(), $sunday->addDay()->toDateString()];

        return array_any($this->dates, static fn (string $date): bool => $date >= $friday && $date <= $monday);
    }

    /** @return array{CarbonImmutable, CarbonImmutable}|null The first and last day of the years stored */
    public function coverage(): ?array
    {
        return $this->dates === []
            ? null
            : [CarbonImmutable::parse($this->dates[0], 'UTC')->startOfYear(), CarbonImmutable::parse($this->dates[count($this->dates) - 1], 'UTC')->endOfYear()->startOfDay()];
    }

    /**
     * Replaces the stored dates with those GOV.UK has now. When anything is wrong it throws, and the
     * stored dates stay as they were.
     *
     * @return string The years now stored, in words
     */
    public function refresh(): string
    {
        $source = config()->string('school-calendar.bank_holidays.source');
        $feed = Http::timeout(15)->get($source)->throw()->json();

        /** @var list<array{title: string, date: string, notes?: string|null}> $events */
        $events = Validator::make(is_array($feed) ? $feed : [], [
            'england-and-wales.events' => ['required', 'list'],
            'england-and-wales.events.*.title' => ['required', 'string'],
            'england-and-wales.events.*.date' => ['required', 'date_format:Y-m-d'],
            'england-and-wales.events.*.notes' => ['nullable', 'string'],
        ])->validate()['england-and-wales']['events'];

        $events = array_map(static fn (array $event): array => ['title' => $event['title'], 'date' => $event['date'], 'notes' => $event['notes'] ?? ''], $events);
        usort($events, static fn (array $one, array $other): int => $one['date'] <=> $other['date']);
        $first = $events[0]['date'];
        $last = $events[count($events) - 1]['date'];

        // Each year begins and ends with a bank holiday, so a list cut short is noticed.
        if (substr($first, 5, 2) !== '01' || substr($last, 5, 2) !== '12' || $last < ($this->dates[count($this->dates) - 1] ?? '')) {
            throw new RuntimeException("The list from GOV.UK is not complete: it runs from {$first} to {$last}.");
        }

        $covers = substr($first, 0, 4).' to '.substr($last, 0, 4);
        File::replace($this->path(), json_encode([
            'source' => $source,
            'confirmed' => CarbonImmutable::now('Europe/London')->toDateString(),
            'covers' => $covers,
            'events' => $events,
        ], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n");

        return $covers;
    }

    private function path(): string
    {
        return config()->string('school-calendar.bank_holidays.path');
    }
}
