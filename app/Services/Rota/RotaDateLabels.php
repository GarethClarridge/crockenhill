<?php

declare(strict_types=1);

namespace App\Services\Rota;

use App\Data\RotaDateRange;
use App\Models\RotaSunday;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * The few words by a Sunday's date on the rota when people may be away. They are only information:
 * nothing about the services follows from them.
 */
class RotaDateLabels
{
    /** What a note already says when it makes a label needless. */
    private const array SAID_BY = ['Half term' => 'half term', 'School holidays' => 'school holiday', 'Bank holiday weekend' => 'bank holiday'];

    public function __construct(private readonly KentSchoolTerms $terms, private readonly BankHolidays $bankHolidays) {}

    /** Such as “School holidays, bank holiday weekend”, or null for an ordinary Sunday. */
    public function for(RotaSunday $sunday): ?string
    {
        $date = CarbonImmutable::parse($sunday->date->toDateString(), 'UTC');
        $note = str_replace('-', ' ', Str::lower($sunday->notes ?? ''));
        $labels = array_filter(
            [$this->terms->breakOn($date), $this->bankHolidays->areBeside($date) ? 'Bank holiday weekend' : null],
            static fn (?string $label): bool => $label !== null && ! str_contains($note, self::SAID_BY[$label]),
        );

        return $labels === [] ? null : Str::ucfirst(Str::lower(implode(', ', $labels)));
    }

    /** Says which dates have no labels because nothing is known about them, or null when all are known. */
    public function limits(RotaDateRange $range): ?string
    {
        $sundays = $range->sundays();

        if ($sundays === []) {
            return null;
        }

        $schools = $this->terms->coverage();
        $holidays = $this->bankHolidays->coverage();
        $limits = [];

        if ($schools === null || $sundays[0] < $schools[0]->toDateString() || end($sundays) > $schools[1]->toDateString()) {
            $limits[] = $this->limit('School holidays', $schools);
        }

        // A Sunday's bank holiday weekend is only known when its Friday and Monday are.
        if ($holidays === null || $sundays[0] < $holidays[0]->addDays(2)->toDateString() || end($sundays) >= $holidays[1]->toDateString()) {
            $limits[] = $this->limit('Bank holiday weekends', $holidays);
        }

        return $limits === [] ? null : implode(' ', $limits);
    }

    /** @param  array{CarbonImmutable, CarbonImmutable}|null  $coverage */
    private function limit(string $what, ?array $coverage): string
    {
        return $coverage === null
            ? "{$what} are not marked, as no dates have been added."
            : "{$what} are only marked from {$coverage[0]->format('j F Y')} to {$coverage[1]->format('j F Y')}.";
    }
}
