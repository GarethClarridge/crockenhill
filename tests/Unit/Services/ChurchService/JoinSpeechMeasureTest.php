<?php

declare(strict_types=1);

namespace Tests\Unit\Services\ChurchService;

use App\Services\ChurchService\JoinSpeechMeasure;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class JoinSpeechMeasureTest extends TestCase
{
    private const float FRAME = 0.02;

    /**
     * Levels for a stretch: speech at −20 dB where a span says so, room tone at −80 dB elsewhere.
     *
     * @param  list<array{0: float, 1: float}>  $loud  stretches of speech
     * @param  list<array{0: float, 1: float}>  $bursts  stretches of −50 dB noise, 30 dB under speech
     * @return list<array{0: float, 1: float}>
     */
    private function levels(float $from, float $to, array $loud, array $bursts = []): array
    {
        $levels = [];
        for ($time = $from; $time < $to; $time += self::FRAME) {
            $db = -80.0;
            foreach ($bursts as [$a, $b]) {
                $db = $time >= $a && $time < $b ? -50.0 : $db;
            }
            foreach ($loud as [$a, $b]) {
                $db = $time >= $a && $time < $b ? -20.0 : $db;
            }
            $levels[] = [round($time, 3), $db];
        }

        return $levels;
    }

    /** @return array{start: float, end: float, word: string} */
    private function word(float $start, float $end, string $word = 'said'): array
    {
        return ['start' => $start, 'end' => $end, 'word' => $word];
    }

    #[Test]
    public function a_stretch_of_speech_is_a_run_and_a_blip_or_digital_silence_is_not(): void
    {
        $levels = $this->levels(0.0, 20.0, [[2.0, 8.0], [10.0, 10.1]]);

        $runs = JoinSpeechMeasure::speechRuns($levels);

        self::assertCount(1, $runs);
        self::assertEqualsWithDelta(2.0, $runs[0][0], 0.03);
        self::assertEqualsWithDelta(8.0, $runs[0][1], 0.03);
        self::assertSame([], JoinSpeechMeasure::speechRuns(array_map(static fn (array $frame): array => [$frame[0], -999.0], $levels)));
    }

    #[Test]
    public function one_quiet_frame_inside_a_run_is_bridged_and_two_end_it(): void
    {
        $bridged = $this->levels(0.0, 10.0, [[1.0, 4.0], [4.02, 7.0]]);
        $split = $this->levels(0.0, 10.0, [[1.0, 4.0], [4.06, 7.0]]);

        self::assertCount(1, JoinSpeechMeasure::speechRuns($bridged));
        self::assertCount(2, JoinSpeechMeasure::speechRuns($split));
    }

    #[Test]
    public function a_touching_join_is_dead_air_from_the_last_voice_before_it_to_the_first_after_it(): void
    {
        $words = [$this->word(1.0, 9.8), $this->word(20.2, 29.0)];
        $window = ['start' => 0.0, 'end' => 35.0, 'levels' => $this->levels(0.0, 35.0, [[1.0, 10.0], [20.0, 30.0]]), 'words' => $words];

        $measure = JoinSpeechMeasure::measure(15.0, 15.0, [$window]);

        self::assertEqualsWithDelta(5.0, $measure['dead_end'], 0.05);
        self::assertEqualsWithDelta(5.0, $measure['dead_start'], 0.05);
        self::assertEqualsWithDelta(10.0, $measure['dead_both'], 0.1);
        self::assertFalse($measure['end_cuts_in']);
        self::assertFalse($measure['start_cuts_in']);
    }

    #[Test]
    public function a_noise_burst_with_no_word_is_sound_but_not_voice(): void
    {
        $words = [$this->word(1.0, 9.8), $this->word(24.2, 29.0)];
        $window = ['start' => 0.0, 'end' => 35.0,
            'levels' => $this->levels(0.0, 35.0, [[1.0, 10.0], [24.0, 30.0]], [[14.0, 16.0]]), 'words' => $words];

        $measure = JoinSpeechMeasure::measure(15.0, 15.0, [$window]);

        // The burst sits 30 dB under speech, so it is under the 25 dB margin and never a run at all.
        self::assertEqualsWithDelta(14.0, $measure['dead_speech'], 0.1);
        self::assertEqualsWithDelta(14.0, $measure['dead_both'], 0.1);
        self::assertEqualsWithDelta(14.4, $measure['dead_words'], 0.1);
    }

    #[Test]
    public function a_run_a_word_does_not_touch_is_sound_that_is_not_voice(): void
    {
        $words = [$this->word(1.0, 9.8), $this->word(24.2, 29.0)];
        $window = ['start' => 0.0, 'end' => 35.0,
            'levels' => $this->levels(0.0, 35.0, [[1.0, 10.0], [14.0, 16.0], [24.0, 30.0]]), 'words' => $words];

        $measure = JoinSpeechMeasure::measure(15.0, 15.0, [$window]);

        self::assertEqualsWithDelta(0.0, $measure['dead_speech'], 0.1, 'sound runs through the join');
        self::assertEqualsWithDelta(14.0, $measure['dead_both'], 0.1, 'but nobody was speaking');
    }

    #[Test]
    public function a_cut_inside_a_voiced_run_that_carries_on_is_a_cut_in(): void
    {
        $words = [$this->word(1.0, 14.0), $this->word(14.2, 18.0)];
        $window = ['start' => 0.0, 'end' => 35.0, 'levels' => $this->levels(0.0, 35.0, [[1.0, 18.0]]), 'words' => $words];

        $cut = JoinSpeechMeasure::measure(15.0, 40.0, [$window]);
        $touching = JoinSpeechMeasure::measure(15.0, 15.0, [$window]);

        self::assertTrue($cut['end_cuts_in']);
        self::assertTrue($cut['word_over_end']);
        self::assertFalse($touching['end_cuts_in'], 'a touching join keeps the sound whole');
        self::assertFalse($touching['word_over_end']);
    }

    /**
     * Sound that carries on past a cut is a cut word only where a decoded word holds the cut. The four joins the
     * operator heard as fine (967, 1049, 1300 and 041) all had the voice running on across the cut, with the cut
     * at a word's edge. The true defects (2279, 1277, 1239 and 1293) had it well inside a word.
     *
     * @return array<string, array{0: float, 1: float, 2: bool}> cut, the start of the word that follows, whether it cuts in
     */
    public static function endCuts(): array
    {
        return [
            'run 967: the next word starts on the cut' => [2.495, 2.49, false],
            'run 1049: the next word starts 0.01 s before the cut' => [3.52, 3.51, false],
            'run 1300: the next word starts 0.09 s after the cut' => [2.24, 2.33, false],
            'run 1277: the next word began 0.12 s before the cut' => [3.66, 3.54, true],
            'run 2279: the cut is 0.11 s into the word' => [3.0, 2.89, true],
        ];
    }

    #[Test]
    #[DataProvider('endCuts')]
    public function an_end_cut_is_inside_a_word_only_when_the_word_began_well_before_it(float $cut, float $nextWordStart, bool $cutsIn): void
    {
        $words = [$this->word(1.0, min($cut - 0.1, $nextWordStart - 0.03), 'before'), $this->word($nextWordStart, $nextWordStart + 0.5, 'next')];
        $window = ['start' => 0.0, 'end' => 35.0, 'levels' => $this->levels(0.0, 35.0, [[1.0, $nextWordStart + 0.5]]), 'words' => $words];

        $measure = JoinSpeechMeasure::measure($cut, 30.0, [$window]);

        self::assertSame($cutsIn, $measure['end_cuts_in']);
    }

    /** @return array<string, array{0: float, 1: float, 2: bool}> the start, where the word that holds it began, whether it cuts in */
    public static function startCuts(): array
    {
        return [
            'run 041: the word began 0.06 s before the start' => [10.72, 10.66, false],
            'run 1293: "every" began 0.20 s before the start' => [10.36, 10.16, true],
        ];
    }

    #[Test]
    #[DataProvider('startCuts')]
    public function a_start_cut_is_inside_a_word_only_when_the_word_began_well_before_it(float $start, float $wordStart, bool $cutsIn): void
    {
        $words = [$this->word($wordStart - 0.5, $wordStart - 0.02, 'before'), $this->word($wordStart, $wordStart + 0.3, 'held')];
        $window = ['start' => 0.0, 'end' => 35.0, 'levels' => $this->levels(0.0, 35.0, [[$wordStart - 0.5, 20.0]]), 'words' => $words];

        $measure = JoinSpeechMeasure::measure(1.0, $start, [$window]);

        self::assertSame($cutsIn, $measure['start_cuts_in']);
    }

    #[Test]
    public function with_no_voice_in_the_windows_dead_air_stops_at_the_reach(): void
    {
        $window = ['start' => 0.0, 'end' => 100.0, 'levels' => $this->levels(0.0, 100.0, []), 'words' => []];

        $measure = JoinSpeechMeasure::measure(50.0, 50.0, [$window]);

        self::assertSame(60.0, $measure['dead_both']);
    }
}
