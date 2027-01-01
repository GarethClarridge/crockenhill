<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Sermon points as somebody types or pastes them, one on each line with a dash before each sub-point,
 * to and from the form `sermons.points` keeps them in.
 */
final class SermonPointsText
{
    private const string SUB_POINT = '/^(?:\s*[-–—*•]\s*|\s{2,}|\t+)(?=\S)/u';

    /** A number the writer gave a point. “1 Corinthians” has none. */
    private const string NUMBER = '/^\(?\d{1,2}[.)]\s+/u';

    /** @return list<string|array{point: string, sub_points: list<string>}> */
    public static function parse(string $text): array
    {
        /** @var list<array{point: string, sub_points: list<string>}> $points */
        $points = [];

        foreach (preg_split('/\R/u', $text) ?: [] as $line) {
            if (trim($line) === '') {
                continue;
            }

            $isNumbered = preg_match(self::NUMBER, ltrim($line)) === 1;
            $isSubPoint = $points !== [] && ! $isNumbered && preg_match(self::SUB_POINT, rtrim($line)) === 1;
            $words = trim((string) preg_replace($isNumbered ? self::NUMBER : '/^[-–—*•]\s*/u', '', ltrim($line)));

            if ($words === '') {
                continue;
            }

            if ($isSubPoint) {
                $point = array_pop($points);
                $points[] = ['point' => $point['point'], 'sub_points' => [...$point['sub_points'], $words]];
            } else {
                $points[] = ['point' => $words, 'sub_points' => []];
            }
        }

        return array_map(static fn (array $point): string|array => $point['sub_points'] === [] ? $point['point'] : $point, $points);
    }

    /** @param  list<string|array{point: string, sub_points: list<string>}>  $points */
    public static function write(array $points): string
    {
        $lines = [];

        foreach ($points as $point) {
            $lines[] = is_array($point) ? $point['point'] : $point;

            foreach (is_array($point) ? $point['sub_points'] : [] as $subPoint) {
                $lines[] = "- {$subPoint}";
            }
        }

        return implode("\n", $lines);
    }
}
