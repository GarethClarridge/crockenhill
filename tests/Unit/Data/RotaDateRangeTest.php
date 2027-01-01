<?php

declare(strict_types=1);

namespace Tests\Unit\Data;

use App\Data\RotaDateRange;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Which Sundays the rota shows (#1598).
 */
class RotaDateRangeTest extends TestCase
{
    #[Test]
    #[DataProvider('moments')]
    public function the_usual_view_runs_from_last_sunday_to_six_months_after_the_coming_one(string $now, string $first, string $coming, string $last): void
    {
        $this->travelTo($now);

        $range = RotaDateRange::upcoming();

        $this->assertSame([$first, $last], [$range->from->toDateString(), $range->to->toDateString()]);
        $this->assertSame([$first, $coming], array_slice($range->sundays(), 0, 2));
        $this->assertSame($coming, RotaDateRange::comingSunday()->toDateString());
    }

    /** @return array<string, array{string, string, string, string}> The moment is in GMT. */
    public static function moments(): array
    {
        return [
            'across New Year' => ['2026-12-31 12:00:00', '2026-12-27', '2027-01-03', '2027-07-03'],
            'a Sunday is its own coming Sunday' => ['2027-01-03 23:30:00', '2026-12-27', '2027-01-03', '2027-07-03'],
            'just before a Sunday starts in summer' => ['2027-06-05 22:59:00', '2027-05-30', '2027-06-06', '2027-12-06'],
            'the Sunday has started in the UK but not in GMT' => ['2027-06-05 23:30:00', '2027-05-30', '2027-06-06', '2027-12-06'],
            'that Sunday is over in the UK but not in GMT' => ['2027-06-06 23:30:00', '2027-06-06', '2027-06-13', '2027-12-13'],
            'the day the clocks go forward' => ['2027-03-28 12:00:00', '2027-03-21', '2027-03-28', '2027-09-28'],
            'the day the clocks go back' => ['2027-10-31 12:00:00', '2027-10-24', '2027-10-31', '2028-04-30'],
            'a month with no such day' => ['2031-08-31 12:00:00', '2031-08-24', '2031-08-31', '2032-02-29'],
        ];
    }

    #[Test]
    public function a_year_has_every_sunday_in_it_once(): void
    {
        $this->travelTo('2027-02-10 12:00:00');

        foreach ([2026 => 52, 2027 => 52, 2028 => 53, 2029 => 52] as $year => $count) {
            $this->assertCount($count, RotaDateRange::year($year)->sundays(), (string) $year);
        }

        // 2028 is a leap year that starts on a Saturday, so it ends on its 53rd Sunday.
        $sundays = RotaDateRange::year(2028)->sundays();
        $this->assertSame(['2028-01-02', '2028-02-27', '2028-03-05', '2028-12-31'], [$sundays[0], $sundays[8], $sundays[9], $sundays[52]]);
    }

    #[Test]
    #[DataProvider('ranges')]
    public function ranges_side_by_side_leave_out_no_sunday_and_repeat_none(string $from, string $to, string $nextFrom, string $nextTo): void
    {
        $this->travelTo('2027-02-10 12:00:00');
        $range = RotaDateRange::between($from, $to);
        $next = $range->next();

        $this->assertSame([$nextFrom, $nextTo], [$next?->from->toDateString(), $next?->to->toDateString()]);
        $this->assertTrue($next?->previous()?->equals($range));

        $sundays = [];
        for ($shown = $range, $times = 0; $times < 6 && $shown !== null; $times++, $last = $shown->to, $shown = $shown->next()) {
            array_push($sundays, ...$shown->sundays());
        }
        $expected = [];
        for ($date = $range->from->subDay()->next('Sunday'); $date->lte($last); $date = $date->addWeek()) {
            $expected[] = $date->toDateString();
        }
        $this->assertSame($expected, $sundays);
    }

    /** @return array<string, array{string, string, string, string}> */
    public static function ranges(): array
    {
        return [
            'the usual view' => ['2026-12-27', '2027-07-03', '2027-07-04', '2028-01-08'],
            'as many days as a year' => ['2027-01-01', '2027-12-31', '2028-01-01', '2028-12-30'],
            'whole months' => ['2026-12-01', '2027-02-28', '2027-03-01', '2027-05-29'],
            'February in a leap year' => ['2028-02-01', '2028-02-29', '2028-03-01', '2028-03-29'],
            'from one Sunday to another' => ['2027-01-03', '2027-01-31', '2027-02-01', '2027-03-01'],
            'days with no Sunday' => ['2027-01-04', '2027-01-06', '2027-01-07', '2027-01-09'],
        ];
    }

    #[Test]
    #[DataProvider('rangesBesideWholeMonths')]
    public function going_on_and_back_returns_to_the_same_dates(string $key): void
    {
        $this->travelTo('2027-02-10 12:00:00');

        foreach (['next' => 'previous', 'previous' => 'next'] as $there => $back) {
            // The page keeps only the key between one press and the next.
            $moved = RotaDateRange::fromKey((string) RotaDateRange::fromKey($key)->{$there}()?->key());
            $this->assertSame($key, $moved->{$back}()?->key(), "{$there}, then {$back}");
        }
    }

    /** @return array<string, array{string}> */
    public static function rangesBesideWholeMonths(): array
    {
        return [
            'the next dates are the whole of February' => ['2027-01-04_2027-01-31'],
            'the next dates are a whole year' => ['2026-01-01_2026-12-31'],
            'the previous dates are a whole year' => ['2028-01-01_2028-12-30'],
            'a year' => ['2027'],
            'the usual view' => [''],
        ];
    }

    #[Test]
    #[DataProvider('datesThatCannotBeShown')]
    public function dates_that_make_no_sense_are_refused(string $from, string $to, string $reason): void
    {
        $this->travelTo('2027-02-10 12:00:00');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($reason);
        RotaDateRange::between($from, $to);
    }

    /** @return array<string, array{string, string, string}> */
    public static function datesThatCannotBeShown(): array
    {
        return [
            'the wrong way round' => ['2027-02-02', '2027-02-01', 'The last date is before the first.'],
            'one left blank' => ['2027-02-02', '', 'Enter both dates.'],
            'no such day' => ['2027-02-02', '2027-02-30', 'Enter both dates.'],
            'not a date' => ['next week', '2027-02-02', 'Enter both dates.'],
            'more than a year' => ['2027-01-01', '2028-01-02', 'Choose a year or less at a time.'],
            'too long ago' => ['1999-12-31', '2000-01-02', 'Choose dates from 2000 to 2032.'],
            'too far ahead' => ['2032-12-31', '2033-01-01', 'Choose dates from 2000 to 2032.'],
        ];
    }

    #[Test]
    public function there_is_nothing_past_the_first_and_last_dates_allowed(): void
    {
        $this->travelTo('2027-02-10 12:00:00');

        $this->assertNull(RotaDateRange::year(2000)->previous());
        $this->assertNull(RotaDateRange::year(2032)->next());
    }

    #[Test]
    public function a_range_is_told_apart_in_words(): void
    {
        $this->travelTo('2027-02-10 12:00:00');

        $this->assertSame('27 December 2026 to 3 July 2027', RotaDateRange::between('2026-12-27', '2027-07-03')->inWords());
        $this->assertSame('1 January to 31 December 2027', RotaDateRange::year(2027)->inWords());
        $this->assertSame('3 January 2027', RotaDateRange::between('2027-01-03', '2027-01-03')->inWords());
        $this->assertSame(2027, RotaDateRange::year(2027)->wholeYear());
        $this->assertNull(RotaDateRange::between('2027-01-01', '2027-12-31')->wholeYear());
    }

    #[Test]
    public function an_address_gives_back_the_same_range(): void
    {
        $this->travelTo('2027-02-10 12:00:00');
        $keys = ['' => RotaDateRange::upcoming(), '2028' => RotaDateRange::year(2028), '2026-12-01_2027-01-31' => RotaDateRange::between('2026-12-01', '2027-01-31')];

        foreach ($keys as $key => $range) {
            $this->assertSame((string) $key, $range->key());
            $this->assertTrue(RotaDateRange::fromKey((string) $key)->equals($range));
        }
    }
}
