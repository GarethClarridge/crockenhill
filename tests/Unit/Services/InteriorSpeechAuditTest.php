<?php

declare(strict_types=1);

namespace Tests\Unit\Services;

use App\Services\ChurchService\Structure\InteriorSpeechAudit;
use App\Services\Media\Audio\AudioTimeline;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\AudioTimelineFixture;
use Tests\TestCase;

/** D25 A2: interior gaps of at least a second, bucketed by what sound they hold. */
class InteriorSpeechAuditTest extends TestCase
{
    /** 128's shape: notices to 3351.07, hymn instructions uncovered, next section at 3394.87. */
    private const SPANS = [[0.0, 120.0], [3252.35, 3351.07], [3394.87, 3500.0]];

    #[Test]
    public function a_gap_with_words_over_speech_is_the_words_and_speech_bucket(): void
    {
        $audit = (new InteriorSpeechAudit)->audit(self::SPANS, [['start' => 3355.0, 'end' => 3390.0, 'text' => 'Our next hymn is number forty-two.']], $this->timeline([[3355, 3390, 0.05, 0.9]]));

        $hymn = collect($audit['gaps'])->firstWhere('start', 3351.07);
        $this->assertSame('words_and_speech', $hymn['bucket']);
        $this->assertSame('Our next hymn is number forty-two.', $hymn['text']);
        $this->assertEqualsWithDelta(35.0, $hymn['words_speech_seconds'], 0.5);
        $this->assertSame(1, $audit['buckets']['words_and_speech']);
    }

    #[Test]
    public function speech_with_no_cue_is_its_own_bucket_never_silence(): void
    {
        $audit = (new InteriorSpeechAudit)->audit(self::SPANS, [], $this->timeline([[3355, 3390, 0.05, 0.9]]));

        $this->assertSame('speech_without_words', collect($audit['gaps'])->firstWhere('start', 3351.07)['bucket']);
    }

    #[Test]
    public function music_only_and_silent_gaps_are_told_apart(): void
    {
        $music = (new InteriorSpeechAudit)->audit(self::SPANS, [], $this->timeline([[3350, 3395, 0.9, 0.05]]));
        $silent = (new InteriorSpeechAudit)->audit(self::SPANS, [], $this->timeline([]));

        $this->assertSame('music_only', collect($music['gaps'])->firstWhere('start', 3351.07)['bucket']);
        $this->assertSame('silence', collect($silent['gaps'])->firstWhere('start', 3351.07)['bucket']);
    }

    #[Test]
    public function without_a_timeline_every_gap_is_missing_evidence(): void
    {
        $audit = (new InteriorSpeechAudit)->audit(self::SPANS, [['start' => 3355.0, 'end' => 3390.0, 'text' => 'Hymn.']], null);

        $this->assertSame(['missing_evidence'], array_unique(array_column($audit['gaps'], 'bucket')));
    }

    #[Test]
    public function overlapping_cues_are_not_counted_twice(): void
    {
        $cues = [['start' => 3355.0, 'end' => 3375.0, 'text' => 'a'], ['start' => 3365.0, 'end' => 3385.0, 'text' => 'b']];
        $audit = (new InteriorSpeechAudit)->audit(self::SPANS, $cues, $this->timeline([[3355, 3390, 0.05, 0.9]]));

        $this->assertEqualsWithDelta(30.0, collect($audit['gaps'])->firstWhere('start', 3351.07)['words_speech_seconds'], 0.5);
    }

    /** Review finding 9: a mixed gap's text is what was spoken there, not the words sung beside it. */
    #[Test]
    public function a_gaps_text_leaves_out_cues_whose_overlap_holds_no_speech(): void
    {
        $cues = [
            ['start' => 3355.0, 'end' => 3365.0, 'text' => 'Our next hymn is forty-two.'],
            ['start' => 3370.0, 'end' => 3390.0, 'text' => 'Sung words of the hymn'],
        ];
        $audit = (new InteriorSpeechAudit)->audit(self::SPANS, $cues, $this->timeline([[3355, 3365, 0.05, 0.9], [3370, 3390, 0.9, 0.05]]));

        $this->assertSame('Our next hymn is forty-two.', collect($audit['gaps'])->firstWhere('start', 3351.07)['text']);
    }

    #[Test]
    public function gaps_under_a_second_and_the_outside_of_the_recording_are_not_gaps(): void
    {
        $audit = (new InteriorSpeechAudit)->audit([[10.0, 20.0], [20.5, 30.0]], [], $this->timeline([]));

        $this->assertSame([], $audit['gaps']);
        $this->assertSame(['from' => 10.0, 'to' => 30.0], $audit['interior']);
    }

    /** @param  list<array{0: int, 1: int, 2: float, 3: float}>  $spans */
    private function timeline(array $spans): AudioTimeline
    {
        return AudioTimeline::fromJson(AudioTimelineFixture::json($spans, 3500.0));
    }
}
