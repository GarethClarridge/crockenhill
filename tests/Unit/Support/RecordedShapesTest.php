<?php

declare(strict_types=1);

namespace Tests\Unit\Support;

use App\Services\ChurchService\OutputEdges\OutputPasses\UnresolvedIntervals;
use App\Support\StringKeyedArray;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class RecordedShapesTest extends TestCase
{
    #[Test]
    public function it_keeps_recorded_intervals_and_reads_whole_seconds_as_floats(): void
    {
        $this->assertSame(
            [['interval' => [12.0, 14.5], 'section_id' => 3]],
            UnresolvedIntervals::recorded([['interval' => [12, 14.5], 'section_id' => 3]]),
        );
        $this->assertSame([], UnresolvedIntervals::recorded([]));
    }

    #[Test]
    #[DataProvider('malformedIntervals')]
    public function it_refuses_malformed_intervals(mixed $recorded): void
    {
        $this->expectException(InvalidArgumentException::class);

        UnresolvedIntervals::recorded($recorded);
    }

    /** @return array<string, array{mixed}> */
    public static function malformedIntervals(): array
    {
        return [
            'not a list' => ['12-14'],
            'no end' => [[['interval' => [12.0], 'section_id' => 3]]],
            'text bound' => [[['interval' => ['12', 14.0], 'section_id' => 3]]],
            'no section' => [[['interval' => [12.0, 14.0]]]],
        ];
    }

    #[Test]
    public function it_types_every_key_as_a_string_and_keeps_the_values(): void
    {
        $this->assertSame(['a' => 1, 7 => null], StringKeyedArray::from(['a' => 1, 7 => null]));
    }
}
