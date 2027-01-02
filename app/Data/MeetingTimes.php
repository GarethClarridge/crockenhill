<?php

declare(strict_types=1);

namespace App\Data;

/** Every day and time a meeting is normally at: one for each group, or none when that is not known. */
final readonly class MeetingTimes
{
    /** @param  list<MeetingTime>  $times */
    public function __construct(public array $times) {}

    /** The day and time when there is only one. */
    public function only(): ?MeetingTime
    {
        return count($this->times) === 1 ? $this->times[0] : null;
    }

    /**
     * What a page title adds after the meeting's name.
     *
     * @return list<string>
     */
    public function titleParts(): array
    {
        $only = $this->only();
        $parts = $only === null
            ? [collect($this->times)->pluck('day')->unique()->join(', ', ' and ')]
            : [$only->day, (string) MeetingTime::format($only->start)];

        return array_values(array_filter($parts, fn (string $part): bool => $part !== ''));
    }

    /** @return list<string> */
    public function lines(): array
    {
        return array_values(array_filter(
            array_map(fn (MeetingTime $time): string => $time->line(), $this->times),
            fn (string $line): bool => $line !== '',
        ));
    }

    /** Adds every day and time to a page's description, for search results and shared links. */
    public function addedTo(string $description): string
    {
        $lines = implode('; ', $this->lines());

        return match (true) {
            $lines === '' => $description,
            trim($description) === '' => "{$lines}.",
            default => rtrim(trim($description), '.')." ({$lines}).",
        };
    }
}
