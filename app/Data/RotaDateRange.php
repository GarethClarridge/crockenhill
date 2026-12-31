<?php

declare(strict_types=1);

namespace App\Data;

use App\Services\Rota\KentSchoolTerms;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * A run of days on the rota, both ends included.
 *
 * These are dates in the UK, never moments: each is held as midnight UTC, so the clocks changing
 * can't move one.
 */
final readonly class RotaDateRange
{
    private const string EARLIEST = '2000-01-01';

    private const int YEARS_AHEAD = 5;

    private const int MOST_DAYS = 366;

    /**
     * @param  int|null  $wholeYear  Only when a year was asked for, never when two dates happen to span one
     * @param  SchoolTerm|null  $term  Likewise, only when a term was asked for
     */
    private function __construct(
        public CarbonImmutable $from,
        public CarbonImmutable $to,
        private ?int $wholeYear = null,
        public ?SchoolTerm $term = null,
    ) {}

    /** The usual view: the Sunday before the coming one, until six months after the coming one. */
    public static function upcoming(): self
    {
        $coming = self::comingSunday();

        return new self($coming->subWeek(), $coming->addMonthsNoOverflow(6));
    }

    /** What the rota always has a row for: the usual view and all of next year, with nothing left out between. */
    public static function keptReady(): self
    {
        return new self(self::upcoming()->from, self::endOfYear(1));
    }

    /**
     * The range for the rota page's address: a year, a school term, two dates, or nothing for the usual view, which
     * goes on following the coming Sunday. {@see self::key()} writes it.
     *
     * @throws InvalidArgumentException With the reason, when these dates can't be shown
     */
    public static function fromKey(string $key): self
    {
        return match (true) {
            $key === '' => self::upcoming(),
            ctype_digit($key) => self::year((int) $key),
            preg_match('/\A[a-z]+-\d{4}\z/', $key) === 1 => self::term($key),
            default => self::between(...array_pad(explode('_', $key, 2), 2, '')),
        };
    }

    /**
     * @param  string  $key  Such as “spring-2027”
     *
     * @throws InvalidArgumentException With the reason, when these dates can't be shown
     */
    public static function term(string $key): self
    {
        return self::ofTerm(app(KentSchoolTerms::class)->find($key))
            ?? throw new InvalidArgumentException('That term can’t be shown until more of Kent’s school dates are added.');
    }

    /** @throws InvalidArgumentException With the reason, when these dates can't be shown */
    public static function year(int $year): self
    {
        $range = self::between("{$year}-01-01", "{$year}-12-31");

        return new self($range->from, $range->to, $year);
    }

    /**
     * @param  string  $from  Y-m-d, as is $to
     *
     * @throws InvalidArgumentException With the reason, when these dates can't be shown
     */
    public static function between(string $from, string $to): self
    {
        $first = self::date($from);
        $last = self::date($to);
        $earliest = CarbonImmutable::parse(self::EARLIEST, 'UTC');
        $latest = self::endOfYear(self::YEARS_AHEAD);

        return match (true) {
            $last->lt($first) => throw new InvalidArgumentException('The last date is before the first.'),
            $first->lt($earliest), $last->gt($latest) => throw new InvalidArgumentException("Choose dates from {$earliest->year} to {$latest->year}."),
            $first->diffInDays($last) >= self::MOST_DAYS => throw new InvalidArgumentException('Choose a year or less at a time.'),
            default => new self($first, $last),
        };
    }

    /** A Sunday the rota can show, or null when this is not one. */
    public static function sunday(string $date): ?CarbonImmutable
    {
        try {
            $range = self::between($date, $date);
        } catch (InvalidArgumentException) {
            return null;
        }

        return $range->from->isSunday() ? $range->from : null;
    }

    /** Today, if it is a Sunday in the UK, or the next one. */
    public static function comingSunday(): CarbonImmutable
    {
        $today = self::today();

        return $today->isSunday() ? $today : $today->next(CarbonImmutable::SUNDAY);
    }

    public static function today(): CarbonImmutable
    {
        return CarbonImmutable::parse(CarbonImmutable::now('Europe/London')->toDateString(), 'UTC');
    }

    /** @return list<string> Every Sunday in the range, as Y-m-d */
    public function sundays(): array
    {
        $dates = [];

        for ($date = $this->from->subDay()->next(CarbonImmutable::SUNDAY); $date->lte($this->to); $date = $date->addWeek()) {
            $dates[] = $date->toDateString();
        }

        return $dates;
    }

    /** The part from today on, or null when the range is over. */
    public function fromToday(): ?self
    {
        $today = self::today();

        return $this->to->lt($today) ? null : new self($this->from->max($today), $this->to);
    }

    /** The range that starts the day after this one ends, or the next term. Null when it is too far ahead. */
    public function next(): ?self
    {
        return $this->adjacent(1);
    }

    /** The range that ends the day before this one starts, or the term before. Null when it is too long ago. */
    public function previous(): ?self
    {
        return $this->adjacent(-1);
    }

    public function includes(CarbonImmutable $date): bool
    {
        return $date->betweenIncluded($this->from, $this->to);
    }

    public function wholeYear(): ?int
    {
        return $this->wholeYear;
    }

    public function equals(self $other): bool
    {
        return $this->from->equalTo($other->from) && $this->to->equalTo($other->to);
    }

    /** The shortest form of the range for an address, such as “2027”, “spring-2027” or “2026-12-01_2027-01-31”. */
    public function key(): string
    {
        if ($this->term !== null) {
            return $this->term->key;
        }

        return $this->equals(self::upcoming())
            ? ''
            : (string) ($this->wholeYear() ?? "{$this->from->toDateString()}_{$this->to->toDateString()}");
    }

    /** The dates in words, after the name of the term if they are one. */
    public function title(): string
    {
        return ($this->term === null ? '' : "{$this->term->name}: ").$this->inWords();
    }

    /** Both dates in words, such as “27 December 2026 to 3 July 2027”. */
    public function inWords(): string
    {
        $last = $this->to->format('j F Y');

        return match (true) {
            $this->from->equalTo($this->to) => $last,
            $this->from->year === $this->to->year => "{$this->from->format('j F')} to {$last}",
            default => "{$this->from->format('j F Y')} to {$last}",
        };
    }

    /** The term beside a term, the year beside a year, and otherwise as many days as this one, so that going back undoes going on. */
    private function adjacent(int $direction): ?self
    {
        if ($this->term !== null) {
            return self::ofTerm(app(KentSchoolTerms::class)->beside($this->term, $direction));
        }

        $days = $direction * ((int) $this->from->diffInDays($this->to) + 1);

        try {
            return $this->wholeYear !== null
                ? self::year($this->wholeYear + $direction)
                : self::between($this->from->addDays($days)->toDateString(), $this->to->addDays($days)->toDateString());
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    private static function ofTerm(?SchoolTerm $term): ?self
    {
        return $term?->to === null ? null : new self($term->from, $term->to, term: $term);
    }

    private static function endOfYear(int $yearsAhead): CarbonImmutable
    {
        return CarbonImmutable::parse((self::today()->year + $yearsAhead).'-12-31', 'UTC');
    }

    private static function date(string $date): CarbonImmutable
    {
        if (preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/', $date, $parts) !== 1 || ! checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
            throw new InvalidArgumentException('Enter both dates.');
        }

        return CarbonImmutable::parse($date, 'UTC');
    }
}
