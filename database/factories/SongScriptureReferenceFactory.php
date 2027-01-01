<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\SongScriptureSource;
use App\Models\Song;
use App\Models\SongScriptureReference;
use App\Services\Scripture\ScriptureReferenceResolver;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SongScriptureReference>
 */
class SongScriptureReferenceFactory extends Factory
{
    protected $model = SongScriptureReference::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'song_id' => Song::factory(),
            'reference' => 'Psalm 23',
            'start_verse' => 19023001,
            'end_verse' => 19023006,
            'source' => SongScriptureSource::Curated,
            'confidence' => null,
        ];
    }

    public function passage(string $reference): static
    {
        $span = app(ScriptureReferenceResolver::class)->spans($reference)[0];

        return $this->state([
            'reference' => $span->reference,
            'start_verse' => $span->startVerse,
            'end_verse' => $span->endVerse,
        ]);
    }

    public function suggested(float $confidence = 0.9): static
    {
        return $this->state(['source' => SongScriptureSource::Ai, 'confidence' => $confidence]);
    }
}
