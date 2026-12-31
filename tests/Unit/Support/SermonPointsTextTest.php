<?php

declare(strict_types=1);

namespace Tests\Unit\Support;

use App\Support\SermonPointsText;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class SermonPointsTextTest extends TestCase
{
    /** @param  list<string|array{point: string, sub_points: list<string>}>  $points */
    #[Test]
    #[DataProvider('outlines')]
    public function it_reads_points_as_typed_or_pasted(string $text, array $points): void
    {
        $this->assertSame($points, SermonPointsText::parse($text));
        $this->assertSame($points, SermonPointsText::parse(SermonPointsText::write($points)));
    }

    /** @return iterable<string, array{string, list<string|array{point: string, sub_points: list<string>}>}> */
    public static function outlines(): iterable
    {
        yield 'nothing' => [" \n\n", []];
        yield 'points alone' => ["God is patient\n\nGod is kind", ['God is patient', 'God is kind']];
        yield 'dashes, bullets and indents' => ["God is patient\n- one\r\n • two\n   three\nGod is kind", [
            ['point' => 'God is patient', 'sub_points' => ['one', 'two', 'three']],
            'God is kind',
        ]];
        yield 'pasted with numbers' => ["1. God is patient\n   - one\n2) God is kind\n (3) God is good", [
            ['point' => 'God is patient', 'sub_points' => ['one']],
            'God is kind',
            'God is good',
        ]];
        yield 'a sub-point with nothing above it' => ['- God is patient', ['God is patient']];
        yield 'a number that is part of the words' => ["1 Corinthians 13\n- 2 Peter 3", [['point' => '1 Corinthians 13', 'sub_points' => ['2 Peter 3']]]];
        yield 'a hyphen inside the words' => ['Christ - our hope', ['Christ - our hope']];
    }
}
