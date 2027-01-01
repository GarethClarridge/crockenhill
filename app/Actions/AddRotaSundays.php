<?php

declare(strict_types=1);

namespace App\Actions;

use App\Data\RotaDateRange;
use App\Models\RotaServicePlan;
use App\Models\RotaSunday;
use Illuminate\Support\Facades\DB;

/**
 * Adds every Sunday in a range of dates to the rota, each with an empty morning and evening service.
 * Anything already there is left as it is, so it is safe to repeat.
 */
class AddRotaSundays
{
    public function __construct(
        private readonly FillRotaNotices $fillNotices,
    ) {}

    /** @return int How many Sundays were added */
    public function execute(RotaDateRange $range): int
    {
        $dates = $range->sundays();

        $added = DB::transaction(function () use ($dates): int {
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

        if ($added > 0) {
            $this->fillNotices->execute();
        }

        return $added;
    }
}
