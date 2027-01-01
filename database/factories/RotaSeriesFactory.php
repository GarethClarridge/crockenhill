<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\RotaMaterial;
use App\Enums\SermonService;
use App\Models\RotaSeries;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<RotaSeries>
 */
class RotaSeriesFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'material' => RotaMaterial::ChildrensTalk,
            'service' => SermonService::Morning,
            'name' => 'Books of the Bible',
        ];
    }

    public function sermons(SermonService $service = SermonService::Morning): static
    {
        return $this->state(['material' => RotaMaterial::Sermon, 'service' => $service]);
    }
}
