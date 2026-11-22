<?php

declare(strict_types=1);

namespace Tests\Unit\Services\ChurchService;

use App\Services\ChurchService\CueSafeExtractionPlan;
use App\Services\ChurchService\JoinSpeechMeasure;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * J4 on run 241's banked join (audio-only plan §14.5b): the reading's voice ends at 2999 s, whisper smeared
 * "Tell me if I'm right" back over 3008 to 3027 s, and the denoised stretch shows speech resuming near 3026.3 s.
 * The two edges of the split must sit beside the voice, not beside the smear.
 */
class JoinSplitEdgesRun241Test extends TestCase
{
    #[Test]
    public function the_end_sits_just_after_the_last_heard_word(): void
    {
        $edge = $this->edge('end');

        $this->assertEqualsWithDelta(2999.3, $edge['time'], 0.05, 'the reading ends at its "truth." (2999.0) plus the spoken-end tail');
        $this->assertEqualsWithDelta(2999.0, $edge['word_before']['end'], 0.01);
    }

    #[Test]
    public function the_start_is_not_earlier_than_a_second_before_the_denoised_speech(): void
    {
        $edge = $this->edge('start');

        $this->assertEqualsWithDelta(3025.26, $edge['time'], 0.05, 'speech resumes at 3026.26 s; the smeared words alone would start it near 3016.5 s');
    }

    #[Test]
    public function the_outer_cuts_dropped_28_seconds_become_about_26(): void
    {
        $removed = $this->edge('start')['time'] - $this->edge('end')['time'];

        $this->assertEqualsWithDelta(25.96, $removed, 0.1);
    }

    #[Test]
    public function without_the_denoised_measure_the_start_follows_the_words(): void
    {
        $fixture = $this->fixture();
        $edge = app(CueSafeExtractionPlan::class)->splitEdgeFrom($this->words($fixture), $this->window($fixture), null, $fixture['join']['start'], 'start');

        $this->assertLessThan(3020.0, $edge['time']);
    }

    /** @return array<string, mixed> */
    private function fixture(): array
    {
        return json_decode((string) file_get_contents(dirname(__DIR__, 3).'/Fixtures/JoinChecks/run-241-2026-11-22.json'), true, flags: JSON_THROW_ON_ERROR);
    }

    /** @return list<array{start: float, end: float, word: string}> */
    private function words(array $fixture): array
    {
        return array_map(static fn (array $word): array => ['start' => (float) $word['start'], 'end' => (float) $word['end'], 'word' => $word['word']], $fixture['stretches'][0]['words']);
    }

    /** @return array{start: float, end: float} */
    private function window(array $fixture): array
    {
        return ['start' => $fixture['stretches'][0]['start'], 'end' => $fixture['stretches'][0]['end']];
    }

    /** @return array<string, mixed> */
    private function edge(string $edge): array
    {
        $fixture = $this->fixture();
        $join = JoinSpeechMeasure::measure($fixture['join']['end'], $fixture['join']['start'], $fixture['stretches']);

        return app(CueSafeExtractionPlan::class)->splitEdgeFrom($this->words($fixture), $this->window($fixture), $join, $fixture['join']['start'], $edge)
            ?? $this->fail('no pause around the cut');
    }
}
