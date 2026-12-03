<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\SpeakerNameExtraction;
use App\Models\SpeakerNameMention;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SpeakerNameMention>
 */
class SpeakerNameMentionFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'speaker_name_extraction_id' => SpeakerNameExtraction::factory(),
            'target_date' => '2024-05-12',
            'target_service' => 'morning',
            'service_reference' => 'this_service',
            'role' => 'preaching',
            'spoken_name' => fake()->name(),
            'organisation' => null,
            'quote' => fake()->sentence(),
            'cue_start' => null,
            'resolution' => 'unresolved',
            'preacher_id' => null,
            'candidate_preacher_ids' => null,
        ];
    }
}
