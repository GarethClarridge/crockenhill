<?php

declare(strict_types=1);

namespace App\Data;

use App\Models\RotaSeriesItem;
use App\Models\RotaServicePlan;
use Carbon\CarbonImmutable;

/** One Sunday in the preview of a series: the item it gets, or why it gets none. */
final readonly class RotaSeriesDate
{
    /**
     * @param  RotaServicePlan|null  $plan  Null when the Sunday is not on the rota
     * @param  string|null  $reason  Why there is no item
     */
    public function __construct(
        public CarbonImmutable $date,
        public ?RotaServicePlan $plan,
        public ?RotaSeriesItem $item,
        public ?string $reason = null,
        public bool $leftOut = false,
    ) {}
}
