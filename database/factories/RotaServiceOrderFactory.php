<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Data\PlannedServiceItem;
use App\Enums\ServiceSectionType;
use App\Models\RotaServiceOrder;
use App\Models\RotaServicePlan;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<RotaServiceOrder>
 */
class RotaServiceOrderFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'rota_service_plan_id' => RotaServicePlan::factory(),
            'items' => [PlannedServiceItem::typed(ServiceSectionType::Welcome)],
            'version' => 1,
        ];
    }
}
