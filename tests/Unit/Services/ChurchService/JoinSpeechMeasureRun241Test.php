<?php

declare(strict_types=1);

namespace Tests\Unit\Services\ChurchService;

use App\Services\ChurchService\JoinSpeechMeasure;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Run 241's join, banked by the join check on the audio canary clone on 2026-11-22 (audio-only plan §14.5b, J5).
 * The two parts touch at 3012.92 s and the output keeps about 27 s with no voice, the defect heard on the canary.
 * This is the evidence J4's split reads: whisper smeared one phrase over the whole gap, so the words alone
 * see no dead air, and only the denoised, high-passed stretch shows it.
 */
class JoinSpeechMeasureRun241Test extends TestCase
{
    /** @return array{join: array<string, mixed>, stretches: list<array<string, mixed>>} */
    private function fixture(): array
    {
        return json_decode((string) file_get_contents(dirname(__DIR__, 3).'/Fixtures/JoinChecks/run-241-2026-11-22.json'), true, flags: JSON_THROW_ON_ERROR);
    }

    #[Test]
    public function the_denoised_stretch_shows_the_dead_air_the_words_smear_over(): void
    {
        $fixture = $this->fixture();

        $measure = JoinSpeechMeasure::measure($fixture['join']['end'], $fixture['join']['start'], $fixture['stretches']);

        self::assertSame(0.0, $measure['dead_words'], 'the decode covers the gap');
        self::assertEqualsWithDelta(28.14, $measure['dead_speech'], 0.05);
        self::assertEqualsWithDelta(28.14, $measure['dead_both'], 0.05);
        self::assertEqualsWithDelta(14.8, $measure['dead_end'], 0.05);
        self::assertEqualsWithDelta(13.34, $measure['dead_start'], 0.05);
        self::assertFalse($measure['end_cuts_in']);
        self::assertFalse($measure['start_cuts_in']);
    }

    #[Test]
    public function the_recorded_measure_is_what_the_code_gives_now(): void
    {
        $fixture = $this->fixture();

        $measure = JoinSpeechMeasure::measure($fixture['join']['end'], $fixture['join']['start'], $fixture['stretches']);

        foreach (['dead_words', 'dead_speech', 'dead_both', 'dead_end', 'dead_start', 'end_cuts_in', 'start_cuts_in', 'word_over_end'] as $key) {
            is_bool($measure[$key])
                ? self::assertSame($fixture['join'][$key], $measure[$key], $key)
                : self::assertEqualsWithDelta($fixture['join'][$key], $measure[$key], 0.001, $key);
        }
    }
}
