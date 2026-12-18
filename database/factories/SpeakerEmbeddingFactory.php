<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Sermon;
use App\Models\SpeakerEmbedding;
use App\Services\Preacher\EcapaSpeakerIdentificationService;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SpeakerEmbedding>
 */
class SpeakerEmbeddingFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'sermon_id' => Sermon::factory(),
            'provider' => EcapaSpeakerIdentificationService::PROVIDER,
            'model_version' => EcapaSpeakerIdentificationService::MODEL_VERSION,
            'audio_sha256' => hash('sha256', fake()->uuid()),
            'status' => SpeakerEmbedding::STATUS_EMBEDDED,
            'embedding' => [0.6, 0.8],
            'window_count' => 5,
            'duration_used' => 300.0,
            'audible_share' => 1.0,
            'error' => null,
        ];
    }
}
