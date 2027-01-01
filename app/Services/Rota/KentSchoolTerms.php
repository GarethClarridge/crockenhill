<?php

declare(strict_types=1);

namespace App\Services\Rota;

use App\Data\RotaDateRange;
use App\Data\SchoolTerm;
use Carbon\CarbonImmutable;

/**
 * The school terms and holidays in config/school-calendar.php, as published by Kent County Council.
 *
 * The council's six terms make three to plan by: autumn (1 and 2), spring (3 and 4) and summer (5 and 6).
 */
class KentSchoolTerms
{
    private const array SEASONS = [0 => 'Autumn', 2 => 'Spring', 4 => 'Summer'];

    /** @var list<array{CarbonImmutable, CarbonImmutable}> The first and last day of each of the council's terms */
    private readonly array $terms;

    public function __construct()
    {
        /** @var array<string, list<array{string, string}>> $years */
        $years = config('school-calendar.kent.years');

        $this->terms = array_map(
            static fn (array $term): array => [CarbonImmutable::parse($term[0], 'UTC'), CarbonImmutable::parse($term[1], 'UTC')],
            array_merge(...array_values($years)),
        );
    }

    /** @return list<SchoolTerm> */
    public function all(): array
    {
        $terms = [];

        foreach ($this->terms as $index => [$first]) {
            $season = self::SEASONS[$index % 6] ?? null;

            if ($season !== null) {
                $next = $this->terms[$index + 2][0] ?? null;
                $terms[] = new SchoolTerm(
                    key: strtolower($season).'-'.$first->year,
                    name: "{$season} {$first->year}",
                    from: $first->previous(CarbonImmutable::SUNDAY),
                    to: $next?->previous(CarbonImmutable::SUNDAY)->subWeek(),
                );
            }
        }

        return $terms;
    }

    public function find(string $key): ?SchoolTerm
    {
        return array_find($this->all(), static fn (SchoolTerm $term): bool => $term->key === $key);
    }

    /** The term with the coming Sunday in it, so a holiday belongs to the term before it until its last Sunday is over. */
    public function current(): ?SchoolTerm
    {
        $coming = RotaDateRange::comingSunday();

        return array_find($this->all(), static fn (SchoolTerm $term): bool => $term->from->lte($coming) && ($term->to === null || $term->to->gte($coming)));
    }

    /** The term so many places after this one, or before it when negative. */
    public function beside(SchoolTerm $term, int $places): ?SchoolTerm
    {
        $terms = $this->all();
        $index = array_find_key($terms, static fn (SchoolTerm $other): bool => $other->key === $term->key);

        return $index === null ? null : ($terms[$index + $places] ?? null);
    }

    /** “Half term” or “School holidays”, when this day is between two terms. */
    public function breakOn(CarbonImmutable $date): ?string
    {
        if (! $this->covers($date)) {
            return null;
        }

        foreach ($this->terms as $index => [$first, $last]) {
            if ($date->lt($first)) {
                return $index % 2 === 1 ? 'Half term' : 'School holidays';
            }

            if ($date->lte($last)) {
                return null;
            }
        }

        return 'School holidays';
    }

    public function covers(CarbonImmutable $date): bool
    {
        [$from, $to] = $this->coverage() ?? [null, null];

        return $from !== null && $date->betweenIncluded($from, $to);
    }

    /**
     * The days known to be school days or holidays: the terms, and the summer holiday week at either end.
     *
     * @return array{CarbonImmutable, CarbonImmutable}|null
     */
    public function coverage(): ?array
    {
        return $this->terms === []
            ? null
            : [$this->terms[0][0]->subWeek(), $this->terms[count($this->terms) - 1][1]->addWeek()];
    }
}
