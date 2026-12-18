<?php

declare(strict_types=1);

namespace Tests\Unit\Support;

use App\Support\BirthdaySong;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class BirthdaySongTest extends TestCase
{
    #[Test]
    #[DataProvider('titles')]
    public function it_names_only_the_birthday_song(?string $title, bool $expected): void
    {
        $this->assertSame($expected, BirthdaySong::named($title));
    }

    /**
     * @return array<string, array{0: string|null, 1: bool}>
     */
    public static function titles(): array
    {
        return [
            'plain' => ['Happy Birthday', true],
            'sung line' => ['Happy birthday to you!', true],
            'quoted' => ['"Happy Birthday"', true],
            'a hymn about a birth' => ['Happy Day', false],
            'a longer title' => ['Happy Birthday King Jesus', false],
            'nothing' => [null, false],
        ];
    }
}
