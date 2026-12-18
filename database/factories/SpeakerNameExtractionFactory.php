<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\SpeakerNameExtraction;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SpeakerNameExtraction>
 */
class SpeakerNameExtractionFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'source_type' => SpeakerNameExtraction::SOURCE_TRANSCRIPT,
            'source_id' => fake()->unique()->numberBetween(1, 1_000_000),
            'input_hash' => hash('sha256', fake()->uuid()),
            'extractor_version' => 'test',
            'document_date' => '2024-05-12',
            'document_service' => 'morning',
            'status' => 'completed',
            'mention_count' => 0,
            'provenance' => [],
            'superseded_at' => null,
        ];
    }
}
