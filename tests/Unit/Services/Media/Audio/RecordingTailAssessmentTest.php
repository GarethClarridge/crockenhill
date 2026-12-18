<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Media\Audio;

use App\Services\Media\Audio\RecordingTailAssessment;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * R1 (audio-only plan §4.7): trailing silence proves padding, never loss on its own. A sermon that
 * runs into the silence is judged on its last words.
 */
class RecordingTailAssessmentTest extends TestCase
{
    private const FRAME = 0.128;

    #[Test]
    public function a_sermon_cut_off_mid_sentence_by_the_silence_lost_its_ending(): void
    {
        // Shaped like 498: eight audible minutes, then digital zero to the end of the tape.
        $rms = $this->levels([[0.0, 480.0, -24.0], [480.0, 900.0, null]]);
        $cues = [['start' => 470.0, 'end' => 479.6, 'text' => 'and so when Paul writes to the church at']];

        $result = app(RecordingTailAssessment::class)->assess($rms, 479.6, $cues);

        $this->assertSame('lost_ending', $result['decision']);
        $this->assertTrue($result['partial_recording']);
        $this->assertTrue($result['tail']['padded']);
        $this->assertEqualsWithDelta(480.0, $result['tail']['last_audible_seconds'], self::FRAME);
        $this->assertEqualsWithDelta(480.5, $result['trim_to_seconds'], self::FRAME);
    }

    #[Test]
    public function a_complete_sermon_followed_by_zeros_is_padding_not_loss(): void
    {
        // Shaped like 511: the sermon closes on its Amen, then 17 silent minutes.
        $rms = $this->levels([[0.0, 1500.0, -22.0], [1500.0, 2520.0, null]]);
        $cues = [['start' => 1490.0, 'end' => 1499.5, 'text' => 'in the name of Jesus Christ our Lord. Amen.']];

        $result = app(RecordingTailAssessment::class)->assess($rms, 1499.5, $cues);

        $this->assertSame('complete_padded', $result['decision']);
        $this->assertFalse($result['partial_recording']);
        $this->assertNotNull($result['trim_to_seconds']);
    }

    #[Test]
    public function an_interior_dropout_with_sound_after_it_is_not_a_tail(): void
    {
        // Shaped like 493: minutes of silence in the middle, sound returns before the end.
        $rms = $this->levels([[0.0, 600.0, -25.0], [600.0, 900.0, null], [900.0, 1800.0, -40.0]]);

        $result = app(RecordingTailAssessment::class)->assess($rms, 1700.0, []);

        $this->assertSame('no_padding', $result['decision']);
        $this->assertNull($result['partial_recording']);
        $this->assertNull($result['trim_to_seconds']);
    }

    #[Test]
    public function a_gated_weekly_tail_after_the_closing_hymn_leaves_the_sermon_alone(): void
    {
        // A noise gate reads -84 to -95 dB; the sermon ended long before the stream did.
        $rms = $this->levels([[0.0, 3000.0, -26.0], [3000.0, 3060.0, -88.0]]);
        $cues = [['start' => 2400.0, 'end' => 2410.0, 'text' => 'we will now stand to sing']];

        $result = app(RecordingTailAssessment::class)->assess($rms, 2410.0, $cues);

        $this->assertSame('padding_after_content', $result['decision']);
        $this->assertNull($result['partial_recording']);
    }

    #[Test]
    public function a_sentence_end_with_no_closing_is_ambiguous_and_goes_to_review(): void
    {
        $rms = $this->levels([[0.0, 1200.0, -24.0], [1200.0, 1300.0, null]]);
        $cues = [['start' => 1190.0, 'end' => 1199.8, 'text' => 'That is the second thing we learn.']];

        $result = app(RecordingTailAssessment::class)->assess($rms, 1199.8, $cues);

        $this->assertSame('ambiguous_ending', $result['decision']);
        $this->assertNull($result['partial_recording']);
        $this->assertSame('That is the second thing we learn.', $result['last_words']);
    }

    #[Test]
    public function silence_shorter_than_the_minimum_is_not_padding(): void
    {
        $rms = $this->levels([[0.0, 600.0, -24.0], [600.0, 610.0, null]]);

        $this->assertSame('no_padding', app(RecordingTailAssessment::class)->assess($rms, 599.0, [])['decision']);
    }

    /**
     * Review finding 10: an earlier prayer's Amen, minutes before the sound ends, used to mark an
     * untranscribed ending complete; a stale fragment, partial. Neither says how the tape ends.
     */
    #[Test]
    public function words_far_from_the_last_sound_send_a_padded_ending_to_review(): void
    {
        $rms = $this->levels([[0.0, 1500.0, -22.0], [1500.0, 2520.0, null]]);

        foreach ([
            'an earlier Amen' => [['start' => 1200.0, 'end' => 1205.0, 'text' => 'Let us pray. Lord, hear us. Amen.']],
            'a stale fragment' => [['start' => 1300.0, 'end' => 1304.0, 'text' => 'and so when Paul writes']],
            'nothing transcribed' => [],
        ] as $case => $cues) {
            $result = app(RecordingTailAssessment::class)->assess($rms, 1500.0, $cues, 400.0);

            $this->assertSame('ambiguous_ending', $result['decision'], $case);
            $this->assertNull($result['partial_recording'], $case);
            $this->assertNull($result['last_words'], $case);
        }
    }

    #[Test]
    public function words_from_before_the_final_span_do_not_judge_its_ending(): void
    {
        $rms = $this->levels([[0.0, 1500.0, -22.0], [1500.0, 2520.0, null]]);
        $cues = [['start' => 1488.0, 'end' => 1499.0, 'text' => 'the reading ends here. Amen.']];

        $this->assertSame('ambiguous_ending', app(RecordingTailAssessment::class)->assess($rms, 1500.0, $cues, 1495.0)['decision']);
        $this->assertSame('complete_padded', app(RecordingTailAssessment::class)->assess($rms, 1500.0, $cues, 1400.0)['decision']);
    }

    /**
     * @param  list<array{0: float, 1: float, 2: float|null}>  $spans  start, end, level (null = digital zero)
     * @return list<array{time: float, rms: float}>
     */
    private function levels(array $spans): array
    {
        $frames = [];

        foreach ($spans as [$start, $end, $level]) {
            for ($time = $start; $time < $end - 1e-9; $time += self::FRAME) {
                $frames[] = ['time' => round($time, 3), 'rms' => $level ?? -1000.0];
            }
        }

        return $frames;
    }
}
