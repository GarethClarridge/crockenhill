<?php

declare(strict_types=1);

namespace Tests\Unit\Support;

use App\Support\SermonTitleCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class SermonTitleCaseTest extends TestCase
{
    /** @return array<string, array{string, string}> */
    public static function filenameTitles(): array
    {
        return [
            'first' => ['sunday 1st june', 'Sunday 1st June'],
            'second' => ['sunday 2nd june', 'Sunday 2nd June'],
            'third' => ['sunday 3rd june', 'Sunday 3rd June'],
            'twenty first' => ['sunday 21st june', 'Sunday 21st June'],
            'twenty eighth with year' => ['sunday 28th june 2026', 'Sunday 28th June 2026'],
            'psalm one hundred' => ['psalm 100', 'Psalm 100'],
            'psalm twenty three' => ['psalm 23', 'Psalm 23'],
            'numbered book' => ['1st peter', '1st Peter'],
            'words with the same letters' => ['thomas standing third', 'Thomas Standing Third'],
        ];
    }

    #[Test]
    #[DataProvider('filenameTitles')]
    public function it_title_cases_a_filename_keeping_ordinal_suffixes_lowercase(string $input, string $expected): void
    {
        $this->assertSame($expected, SermonTitleCase::fromFilename($input));
    }

    #[Test]
    public function it_repairs_only_the_suffix_and_is_stable_when_run_again(): void
    {
        $repaired = SermonTitleCase::lowercaseOrdinals('the 28Th of JUNE and the 1St');

        $this->assertSame('the 28th of JUNE and the 1st', $repaired);
        $this->assertSame($repaired, SermonTitleCase::lowercaseOrdinals($repaired));
    }

    #[Test]
    public function it_leaves_a_title_in_capitals_as_it_was_typed(): void
    {
        $this->assertSame('SUNDAY 28TH JUNE', SermonTitleCase::lowercaseOrdinals('SUNDAY 28TH JUNE'));
    }
}
