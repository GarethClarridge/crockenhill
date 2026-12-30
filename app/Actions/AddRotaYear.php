<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\RotaServicePlan;
use App\Models\RotaSunday;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Adds every Sunday of a year to the rota, each with an empty morning and evening service.
 * Anything already there is left as it is, so it is safe to repeat.
 */
class AddRotaYear
{
    /** @return int How many Sundays were added */
    public function execute(int $year): int
    {
        $dates = self::sundaysIn($year);

        return DB::transaction(function () use ($dates): int {
            $timestamps = ['created_at' => now(), 'updated_at' => now()];
            $added = RotaSunday::query()->insertOrIgnore(
                array_map(static fn (string $date): array => ['date' => $date, ...$timestamps], $dates),
            );

            $plans = [];
            foreach (RotaSunday::query()->whereIn('date', $dates)->get() as $sunday) {
                foreach (RotaServicePlan::SERVICES as $service) {
                    $plans[] = [
                        'rota_sunday_id' => $sunday->id,
                        'service' => $service->value,
                        'communion' => RotaServicePlan::usuallyHasCommunion($sunday->date, $service),
                        'needs_cover' => '[]',
                        ...$timestamps,
                    ];
                }
            }
            RotaServicePlan::query()->insertOrIgnore($plans);

            return $added;
        });
    }

    /** @return list<string> */
    public static function sundaysIn(int $year): array
    {
        $dates = [];
        $date = CarbonImmutable::parse("{$year}-01-01")->subDay()->next(CarbonImmutable::SUNDAY);

        while ($date->year === $year) {
            $dates[] = $date->toDateString();
            $date = $date->addWeek();
        }

        return $dates;
    }
}
