<?php

declare(strict_types=1);

namespace Tests\Unit\Data;

use App\Data\ServiceSourceMap;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class ServiceSourceMapTest extends TestCase
{
    #[Test]
    public function a_span_across_a_join_is_split_exactly_at_it(): void
    {
        $map = $this->twoSides();

        $this->assertSame([[2600.0, 2700.0], [2700.0, 2800.0]], $map->splitSpan(2600.0, 2800.0));
        $this->assertTrue($map->crossesJoin(2600.0, 2800.0));
        $this->assertSame([[100.0, 200.0]], $map->splitSpan(100.0, 200.0));
        $this->assertFalse($map->crossesJoin(2600.0, 2700.0));
        $this->assertSame([], $map->splitSpan(10.0, 10.0));
    }

    #[Test]
    public function a_moment_on_the_join_belongs_to_the_part_that_starts_there(): void
    {
        $map = $this->twoSides();

        $this->assertSame(1, $map->partAt(2699.99));
        $this->assertSame(2, $map->partAt(2700.0));
        $this->assertSame([2700.0, 4500.0], $map->partBoundsAt(3000.0));
    }

    #[Test]
    public function a_search_window_is_clamped_to_its_anchors_part(): void
    {
        $map = $this->twoSides();

        $this->assertSame([2690.0, 2700.0], $map->windowWithinPart(2695.0, 2690.0, 2710.0));
        $this->assertSame([2700.0, 2710.0], $map->windowWithinPart(2705.0, 2690.0, 2710.0));
    }

    #[Test]
    public function the_map_round_trips_and_refuses_a_tampered_copy(): void
    {
        $map = $this->twoSides();
        $array = $map->toArray();

        $this->assertEquals($map, ServiceSourceMap::fromArray($array));
        $this->assertSame([2700.0], $map->joinSeconds());
        $this->assertSame(2, $array['joins'][0]['right_ordinal']);

        $array['parts'][1]['sha256'] = str_repeat('f', 64);
        $this->assertNull(ServiceSourceMap::fromArray($array));
    }

    #[Test]
    public function the_identity_changes_with_part_order(): void
    {
        $reversed = new ServiceSourceMap([
            $this->part(1, 'b', 0, 1800 * 1000),
            $this->part(2, 'a', 1800 * 1000, 4500 * 1000),
        ], 1000, 1, 4500 * 1000, null, null);

        $this->assertNotSame($this->twoSides()->sha256(), $reversed->sha256());
    }

    #[Test]
    public function parts_that_leave_a_gap_are_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new ServiceSourceMap([
            $this->part(1, 'a', 0, 100),
            $this->part(2, 'b', 101, 200),
        ], 1000, 1, 200, null, null);
    }

    private function twoSides(): ServiceSourceMap
    {
        return new ServiceSourceMap([
            $this->part(1, 'a', 0, 2700 * 1000),
            $this->part(2, 'b', 2700 * 1000, 4500 * 1000),
        ], 1000, 1, 4500 * 1000, null, null);
    }

    /**
     * @return array{ordinal: int, source_key: string, sha256: string, bytes: int, decoded_samples: int, source_sample_rate: int|null, axis_start_sample: int, axis_end_sample: int}
     */
    private function part(int $ordinal, string $key, int $start, int $end): array
    {
        return [
            'ordinal' => $ordinal,
            'source_key' => $key,
            'sha256' => hash('sha256', $key),
            'bytes' => 1000,
            'decoded_samples' => $end - $start,
            'source_sample_rate' => 1000,
            'axis_start_sample' => $start,
            'axis_end_sample' => $end,
        ];
    }
}
