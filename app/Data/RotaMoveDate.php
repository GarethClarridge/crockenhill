<?php

declare(strict_types=1);

namespace App\Data;

use App\Models\RotaServicePlan;
use Carbon\CarbonImmutable;

/** One Sunday in the preview of a move: what it has now and what it would have, or why it is passed over. */
final readonly class RotaMoveDate
{
    /**
     * @param  RotaServicePlan|null  $plan  Null when the Sunday is not on the rota
     * @param  string  $before  In words, as is $after
     * @param  string|null  $speakerBefore  Who gives it now
     * @param  string|null  $reason  Why nothing changes here. Null when something does
     */
    public function __construct(
        public CarbonImmutable $date,
        public ?RotaServicePlan $plan,
        public string $before,
        public string $after,
        public ?string $speakerBefore = null,
        public ?string $speakerAfter = null,
        public ?string $reason = null,
    ) {}

    public function changesSpeaker(): bool
    {
        return $this->speakerBefore !== $this->speakerAfter;
    }
}
