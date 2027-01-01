<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Sermon;

use App\Services\Sermon\ReadingsReferredTo;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** Operator, 25 December: another reading is cut with the sermon only where the sermon refers to it. */
class ReadingsReferredToTest extends TestCase
{
    private const string PHILIPPIANS = 'And the peace of God, which transcends all understanding, will guard your hearts and your minds in Christ Jesus.';

    /** @param list<int> $expected */
    #[Test]
    #[DataProvider('sermonsOnEphesians')]
    public function another_reading_is_used_only_where_the_sermon_refers_to_it(string $said, array $expected): void
    {
        $this->assertSame($expected, $this->among($said, ['Philippians 4:4-7', 'Ephesians 2:1-22'], 'Ephesians 2:11-13'));
    }

    /** @return array<string, array{0: string, 1: list<int>}> */
    public static function sermonsOnEphesians(): array
    {
        return [
            '32789: never goes back to it' => ['Paul tells these Gentiles to remember that they were once far away.', [1]],
            'a few words in common are chance' => ['We have peace in Christ Jesus, and the peace of God is ours.', [1]],
            'names its chapter' => ['We heard it read earlier, in Philippians chapter 4, that we are not to be anxious.', [0, 1]],
            'quotes its words' => ['Remember that the peace of God, which transcends all understanding, is for you.', [0, 1]],
        ];
    }

    /** @param list<string|null> $references */
    #[Test]
    #[DataProvider('nothingToChooseBy')]
    public function every_reading_is_kept_where_nothing_says_which_is_the_sermons(array $references, ?string $preached): void
    {
        $this->assertSame(array_keys($references), $this->among('Paul tells them to remember.', $references, $preached));
    }

    /** @return array<string, array{0: list<string|null>, 1: string|null}> */
    public static function nothingToChooseBy(): array
    {
        return [
            'the passage is not known' => [['Philippians 4:4-7', 'Ephesians 2:1-22'], null],
            'neither reading holds the passage' => [['Philippians 4:4-7', 'Ephesians 2:1-22'], 'Joshua 1:1-9'],
            'a reading whose passage is not known' => [[null, 'Ephesians 2:1-22'], 'Ephesians 2:11-13'],
            'one reading' => [['Philippians 4:4-7'], 'Ephesians 2:11-13'],
        ];
    }

    #[Test]
    public function every_reading_is_kept_without_a_transcript(): void
    {
        $this->assertSame([0, 1], app(ReadingsReferredTo::class)->among([
            ['reference' => 'Philippians 4:4-7', 'start' => 0.0, 'end' => 100.0], ['reference' => 'Ephesians 2:1-22', 'start' => 100.0, 'end' => 200.0],
        ], 'Ephesians 2:11-13', ['start' => 300.0, 'end' => 900.0], []));
    }

    /**
     * @param  list<string|null>  $references
     * @return list<int>
     */
    private function among(string $said, array $references, ?string $preached): array
    {
        $readings = array_map(static fn (int $index, ?string $reference): array => ['reference' => $reference, 'start' => $index * 100.0, 'end' => $index * 100.0 + 90.0], array_keys($references), $references);

        return app(ReadingsReferredTo::class)->among($readings, $preached, ['start' => 300.0, 'end' => 900.0], [
            ['start' => 10.0, 'end' => 20.0, 'text' => self::PHILIPPIANS],
            ['start' => 110.0, 'end' => 120.0, 'text' => 'But now in Christ Jesus you who once were far away have been brought near.'],
            ['start' => 310.0, 'end' => 320.0, 'text' => $said],
        ]);
    }
}
