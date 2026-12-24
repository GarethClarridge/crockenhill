<?php

declare(strict_types=1);

namespace Tests\Support;

/**
 * The whole plan of every output on each ruled-endings capture (architecture AM15.0), so that a change to
 * the cut planner which moves any edge, fade, voice removal or recorded reason fails, ruled on or not.
 *
 * After a deliberate change of rule, write the snapshots again and name the moved edges in the commit:
 * `docker compose exec -u sail -e UPDATE_PLAN_SNAPSHOTS=1 laravel.test php artisan test --compact --parallel --filter=RuledEndingsShard`.
 * A refactor never updates them.
 */
class RuledEndingPlanSnapshots
{
    public const DIRECTORY = __DIR__.'/../Fixtures/RuledEndingPlans';

    public static function path(string $capture): string
    {
        return self::DIRECTORY.'/'.$capture.'.json.gz';
    }

    public static function updating(): bool
    {
        return getenv('UPDATE_PLAN_SNAPSHOTS') === '1';
    }

    /** @param  array<string, mixed>  $plans */
    public static function write(string $capture, array $plans): void
    {
        if (! is_dir(self::DIRECTORY)) {
            mkdir(self::DIRECTORY, 0755, true);
        }
        file_put_contents(self::path($capture), gzencode(json_encode(self::normalise($plans), JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION), 9));
    }

    /** @return array<string, mixed>|null */
    public static function read(string $capture): ?array
    {
        $path = self::path($capture);

        return is_file($path) ? json_decode((string) gzdecode((string) file_get_contents($path)), true, flags: JSON_THROW_ON_ERROR) : null;
    }

    /**
     * A plan as it is compared: floats to the millisecond, everything else exact, through JSON so that a
     * stored plan and a fresh one have the same types.
     *
     * @param  array<string, mixed>  $plans
     * @return array<string, mixed>
     */
    public static function normalise(array $plans): array
    {
        array_walk_recursive($plans, static function (mixed &$value): void {
            if (is_float($value)) {
                $value = is_finite($value) ? round($value, 3) + 0.0 : (string) $value;
            }
        });

        return json_decode(json_encode($plans, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION), true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * Where two sets of plans differ, as readable paths, so a failure names the output and the field.
     *
     * @param  array<array-key, mixed>  $expected
     * @param  array<array-key, mixed>  $actual
     * @return list<string>
     */
    public static function differences(array $expected, array $actual, string $at = ''): array
    {
        $differences = [];
        foreach (array_unique([...array_keys($expected), ...array_keys($actual)]) as $key) {
            $path = $at === '' ? (string) $key : $at.'.'.$key;
            if (! array_key_exists($key, $expected) || ! array_key_exists($key, $actual)) {
                $differences[] = $path.(array_key_exists($key, $expected) ? ' is missing; was ' : ' is new: ').json_encode($expected[$key] ?? $actual[$key] ?? null);
            } elseif (is_array($expected[$key]) && is_array($actual[$key])) {
                $differences = [...$differences, ...self::differences($expected[$key], $actual[$key], $path)];
            } elseif ($expected[$key] !== $actual[$key]) {
                $differences[] = $path.': '.json_encode($expected[$key]).' became '.json_encode($actual[$key]);
            }
        }

        return $differences;
    }
}
