<?php

declare(strict_types=1);

namespace Tests\Unit\Support;

use App\Support\TypedDaysAndTimes;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class TypedDaysAndTimesTest extends TestCase
{
    #[Test]
    #[DataProvider('texts')]
    public function it_names_the_days_and_times_in_a_text(string $text, ?string $found): void
    {
        $this->assertSame(
            $found === null ? null : "This page says {$found}. A day or time typed here does not change when the calendar does.",
            TypedDaysAndTimes::reminder('A description', $text),
        );
    }

    /** @return array<string, array{string, string|null}> */
    public static function texts(): array
    {
        return [
            'day and time' => ['We meet on Sunday mornings at 10:30am, every Sunday.', '“Sunday” and “10:30am”'],
            'plural day' => ['Open on thursdays in term time', '“thursdays”'],
            'hour alone' => ['Come along at 6 pm', '“6 pm”'],
            'full stop in the time' => ['From 7.30pm', '“7.30pm”'],
            '24-hour time' => ['Doors open at 18:30', '“18:30”'],
            'o’clock' => ['We start at 7 o’clock', '“7 o’clock”'],
            'Bible verse' => ['God so loved the world (John 3:16)', null],
            'link to a page' => ['[Our services](/community/sunday-mornings) and https://example.org/friday', null],
            'neither' => ['Tea, coffee and 10 cakes during term time', null],
        ];
    }
}
