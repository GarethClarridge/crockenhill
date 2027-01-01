<?php

declare(strict_types=1);

namespace Tests\Feature\Rota;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Catches a slip when the dates in config/school-calendar.php or resources/bank-holidays.json are changed.
 */
class SchoolCalendarDataTest extends TestCase
{
    #[Test]
    public function every_school_year_has_six_terms_in_order_that_begin_and_end_on_a_weekday(): void
    {
        $previousDay = null;
        $nextYear = null;

        foreach (config('school-calendar.kent.years') as $name => $terms) {
            $this->assertCount(6, $terms, $name);
            $year = (int) substr($terms[0][0], 0, 4);
            $this->assertSame(sprintf('%d/%02d', $year, ($year + 1) % 100), $name);
            $this->assertSame($nextYear ?? $year, $year, 'A school year is missing.');
            $nextYear = $year + 1;

            foreach ($terms as $index => $term) {
                $this->assertSame($index < 2 ? $year : $year + 1, (int) substr($term[0], 0, 4));

                foreach ($term as $day) {
                    $date = CarbonImmutable::createFromFormat('!Y-m-d', $day, 'UTC');
                    $this->assertSame($day, $date?->toDateString());
                    $this->assertTrue($date->isWeekday(), "{$day} is not a weekday.");
                    $this->assertGreaterThan($previousDay ?? '', $day);
                    $previousDay = $day;
                }
            }
        }
    }

    #[Test]
    public function every_year_of_bank_holidays_is_whole(): void
    {
        $stored = File::json(config('school-calendar.bank_holidays.path'));
        $dates = array_column($stored['events'], 'date');
        $years = array_count_values(array_map(static fn (string $date): string => substr($date, 0, 4), $dates));

        $this->assertSame($dates, collect($dates)->unique()->sort()->values()->all());
        $this->assertSame(range(min(array_keys($years)), max(array_keys($years))), array_keys($years));
        $this->assertGreaterThanOrEqual(8, min($years));
        $this->assertSame(array_key_first($years).' to '.array_key_last($years), $stored['covers']);

        foreach ($dates as $date) {
            $this->assertTrue(CarbonImmutable::parse($date)->isWeekday(), "{$date} is not a weekday, so its substitute is missing.");
        }
    }
}
