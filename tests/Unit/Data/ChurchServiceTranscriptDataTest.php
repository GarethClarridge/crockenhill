<?php

declare(strict_types=1);

namespace Tests\Unit\Data;

use App\Data\ChurchServiceTranscript;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ChurchServiceTranscriptDataTest extends TestCase
{
    #[Test]
    public function it_round_trips_and_prompts_with_unobservable_windows(): void
    {
        $transcript = ChurchServiceTranscript::fromCues(
            [['start' => 1200.0, 'end' => 1230.0, 'text' => 'The reading begins.']],
            1500.0,
            ChurchServiceTranscript::SOURCE_LOCAL_WHISPER,
            [['start' => 0.0, 'end' => 1200.0, 'reason' => 'retranscription_failed']],
        );

        $restored = ChurchServiceTranscript::fromArray($transcript->toArray());

        $this->assertSame($transcript->unobservableWindows, $restored->unobservableWindows);
        $this->assertStringContainsString('[0-1200] TRANSCRIPT UNOBSERVABLE', $restored->toPromptText());
    }

    #[Test]
    public function from_cues_normalises_orders_and_drops_invalid_cues(): void
    {
        $transcript = ChurchServiceTranscript::fromCues([
            ['start' => 60.0, 'end' => 90.0, 'text' => 'Second cue.'],
            ['start' => 0.0, 'end' => 30.0, 'text' => '  First cue.  '],
            ['start' => 100.0, 'end' => 95.0, 'text' => 'End before start gets clamped.'],
            ['start' => 5.0, 'end' => 10.0, 'text' => '   '],
            ['start' => 'not-a-number', 'end' => 10.0, 'text' => 'Dropped.'],
            'not-an-array',
            ['start' => -5.0, 'end' => 3.0, 'text' => 'Negative start clamps to zero.'],
        ], 120.0, ChurchServiceTranscript::SOURCE_MOCK);

        $this->assertSame(
            ['First cue.', 'Negative start clamps to zero.', 'Second cue.', 'End before start gets clamped.'],
            array_column($transcript->cues, 'text')
        );
        $this->assertSame(0.0, $transcript->cues[0]['start']);
        $this->assertSame(100.0, $transcript->cues[3]['end'], 'End time is clamped up to the start time.');
        $this->assertSame(120.0, $transcript->duration);
    }

    /**
     * P8-Q17. This asserted the opposite until 2026-09-10: a cue overrunning the
     * measured duration used to lengthen the recording. That is how 16 sections
     * came to end up to 29.7 seconds past media that stops sooner.
     */
    #[Test]
    public function a_measured_duration_is_not_extended_by_an_overrunning_cue(): void
    {
        $transcript = ChurchServiceTranscript::fromCues([
            ['start' => 0.0, 'end' => 200.0, 'text' => 'Cue running past the reported duration.'],
        ], 150.0, ChurchServiceTranscript::SOURCE_MOCK);

        $this->assertSame(150.0, $transcript->duration);
        $this->assertSame(150.0, $transcript->cues[0]['end'], 'The overrunning cue is truncated, not dropped.');
    }

    #[Test]
    public function cues_and_windows_beyond_the_measured_duration_are_dropped(): void
    {
        $transcript = ChurchServiceTranscript::fromCues(
            [
                ['start' => 100.0, 'end' => 140.0, 'text' => 'Inside the recording.'],
                ['start' => 150.0, 'end' => 180.0, 'text' => 'Thank you.'],
            ],
            150.0,
            ChurchServiceTranscript::SOURCE_LOCAL_WHISPER,
            [
                ['start' => 0.0, 'end' => 100.0, 'reason' => 'retranscription_failed'],
                ['start' => 160.0, 'end' => 190.0, 'reason' => 'retranscription_failed'],
            ],
        );

        $this->assertSame(['Inside the recording.'], array_column($transcript->cues, 'text'));
        $this->assertCount(1, $transcript->unobservableWindows);
        $this->assertSame(100.0, $transcript->unobservableWindows[0]['end']);
    }

    #[Test]
    public function cue_extent_still_supplies_the_duration_when_nothing_measured_the_media(): void
    {
        $transcript = ChurchServiceTranscript::fromCues([
            ['start' => 0.0, 'end' => 200.0, 'text' => 'The only evidence of how long this is.'],
        ], 0.0, ChurchServiceTranscript::SOURCE_MOCK);

        $this->assertSame(200.0, $transcript->duration);
    }

    #[Test]
    public function round_trips_through_array_serialisation(): void
    {
        $original = ChurchServiceTranscript::fromCues([
            ['start' => 0.0, 'end' => 12.5, 'text' => 'Good morning and welcome.'],
            ['start' => 12.5, 'end' => 30.0, 'text' => 'Our first hymn this morning.'],
        ], 3600.0, ChurchServiceTranscript::SOURCE_WHISPER_API);

        $decoded = json_decode((string) json_encode($original), true);
        $restored = ChurchServiceTranscript::fromArray($decoded);

        $this->assertSame($original->toArray(), $restored->toArray());
        $this->assertSame(ChurchServiceTranscript::SOURCE_WHISPER_API, $restored->source);
    }

    #[Test]
    public function from_array_tolerates_malformed_payloads(): void
    {
        $transcript = ChurchServiceTranscript::fromArray(['unexpected' => 'shape']);

        $this->assertTrue($transcript->isEmpty());
        $this->assertSame(0.0, $transcript->duration);
        $this->assertSame(ChurchServiceTranscript::SOURCE_MOCK, $transcript->source);
    }

    #[Test]
    public function prompt_text_renders_compact_minute_second_ranges(): void
    {
        $transcript = ChurchServiceTranscript::fromCues([
            ['start' => 0.0, 'end' => 5.0, 'text' => 'Welcome everyone.'],
            ['start' => 65.4, 'end' => 70.0, 'text' => 'Our first hymn.'],
            ['start' => 5525.0, 'end' => 5530.0, 'text' => 'A closing word.'],
        ], 5600.0, ChurchServiceTranscript::SOURCE_MOCK);

        $this->assertSame(
            // Seconds, the unit the model must return: shown as `m:ss`, 25:17 came
            // back as 26:17 (1203 §2535, 1183 §2391, 1305 §3894), a real cue
            // exactly one minute late that validation could not catch.
            "[0-5] Welcome everyone.\n[65-70] Our first hymn.\n[5525-5530] A closing word.",
            $transcript->toPromptText()
        );
    }

    #[Test]
    public function slice_text_returns_cues_overlapping_the_window(): void
    {
        $transcript = ChurchServiceTranscript::fromCues([
            ['start' => 0.0, 'end' => 10.0, 'text' => 'Before the window.'],
            ['start' => 10.0, 'end' => 20.0, 'text' => 'Overlaps the start.'],
            ['start' => 20.0, 'end' => 30.0, 'text' => 'Fully inside.'],
            ['start' => 30.0, 'end' => 40.0, 'text' => 'Overlaps the end.'],
            ['start' => 40.0, 'end' => 50.0, 'text' => 'After the window.'],
        ], 50.0, ChurchServiceTranscript::SOURCE_MOCK);

        $this->assertSame(
            'Overlaps the start. Fully inside. Overlaps the end.',
            $transcript->sliceText(15.0, 35.0)
        );
        $this->assertSame('', $transcript->sliceText(60.0, 70.0));
    }

    #[Test]
    public function slice_text_excludes_cues_touching_only_the_boundaries(): void
    {
        $transcript = ChurchServiceTranscript::fromCues([
            ['start' => 0.0, 'end' => 10.0, 'text' => 'Ends exactly at the window start.'],
            ['start' => 10.0, 'end' => 20.0, 'text' => 'Inside.'],
            ['start' => 20.0, 'end' => 30.0, 'text' => 'Starts exactly at the window end.'],
        ], 30.0, ChurchServiceTranscript::SOURCE_MOCK);

        $this->assertSame('Inside.', $transcript->sliceText(10.0, 20.0));
    }

    #[Test]
    public function slice_text_for_spans_skips_the_material_between_spans(): void
    {
        $transcript = ChurchServiceTranscript::fromCues([
            ['start' => 0.0, 'end' => 10.0, 'text' => 'Before the reading.'],
            ['start' => 10.0, 'end' => 20.0, 'text' => 'The preached reading.'],
            ['start' => 25.0, 'end' => 35.0, 'text' => 'An intervening hymn.'],
            ['start' => 40.0, 'end' => 50.0, 'text' => 'The sermon.'],
            ['start' => 55.0, 'end' => 60.0, 'text' => 'The closing prayer.'],
        ], 60.0, ChurchServiceTranscript::SOURCE_MOCK);

        $this->assertSame(
            'The preached reading. The sermon.',
            $transcript->sliceTextForSpans([
                ['start' => 10.0, 'end' => 20.0],
                ['start' => 40.0, 'end' => 50.0],
            ])
        );
    }

    #[Test]
    public function slice_text_for_spans_returns_each_cue_once_in_recording_order(): void
    {
        $transcript = ChurchServiceTranscript::fromCues([
            ['start' => 0.0, 'end' => 30.0, 'text' => 'A cue spanning both windows.'],
            ['start' => 30.0, 'end' => 40.0, 'text' => 'Only in the second window.'],
        ], 40.0, ChurchServiceTranscript::SOURCE_MOCK);

        $this->assertSame(
            'A cue spanning both windows. Only in the second window.',
            $transcript->sliceTextForSpans([
                ['start' => 25.0, 'end' => 28.0],
                ['start' => 5.0, 'end' => 35.0],
            ])
        );
    }

    #[Test]
    public function slice_text_for_spans_matches_slice_text_for_a_single_span(): void
    {
        $transcript = ChurchServiceTranscript::fromCues([
            ['start' => 0.0, 'end' => 10.0, 'text' => 'Before.'],
            ['start' => 10.0, 'end' => 20.0, 'text' => 'Inside.'],
            ['start' => 20.0, 'end' => 30.0, 'text' => 'After.'],
        ], 30.0, ChurchServiceTranscript::SOURCE_MOCK);

        $this->assertSame(
            $transcript->sliceText(12.0, 18.0),
            $transcript->sliceTextForSpans([['start' => 12.0, 'end' => 18.0]])
        );
    }

    #[Test]
    public function slice_text_for_spans_returns_nothing_without_usable_spans(): void
    {
        $transcript = ChurchServiceTranscript::fromCues([
            ['start' => 0.0, 'end' => 10.0, 'text' => 'Some speech.'],
        ], 10.0, ChurchServiceTranscript::SOURCE_MOCK);

        $this->assertSame('', $transcript->sliceTextForSpans([]));
        $this->assertSame('', $transcript->sliceTextForSpans([['start' => 50.0, 'end' => 60.0]]));
    }

    #[Test]
    public function speech_duration_sums_cue_coverage(): void
    {
        $transcript = ChurchServiceTranscript::fromCues([
            ['start' => 0.0, 'end' => 10.0, 'text' => 'Ten seconds.'],
            ['start' => 30.0, 'end' => 45.5, 'text' => 'Fifteen and a half.'],
        ], 60.0, ChurchServiceTranscript::SOURCE_MOCK);

        $this->assertSame(25.5, $transcript->speechDuration());
    }

    /**
     * §14.5c L2: a loop the repair could not decode again is not the words spoken there. Its cues
     * leave the text and its span reads as unobservable, so a draw cannot take "Oh, for grace to
     * trust him" ×18 for the start of the prayer (1323).
     */
    #[Test]
    public function a_suspect_block_reads_as_unobservable_rather_than_as_words(): void
    {
        $transcript = ChurchServiceTranscript::fromCues([
            ['start' => 0.0, 'end' => 9.0, 'text' => 'Before the loop.'],
            ...array_map(static fn (int $i): array => ['start' => 20.0 + $i, 'end' => 21.0 + $i, 'text' => 'Oh, for grace to trust him.'], range(0, 9)),
            ['start' => 29.5, 'end' => 34.0, 'text' => 'Lord, we thank you for your grace.'],
        ], 60.0, ChurchServiceTranscript::SOURCE_LOCAL_WHISPER);

        $masked = $transcript->withSuspectBlocksUnobservable([['start' => 20.0, 'end' => 30.0, 'reason' => 'repeated_phrase_loop']]);

        $this->assertSame(['Before the loop.', 'Lord, we thank you for your grace.'], array_column($masked->cues, 'text'));
        $this->assertSame([['start' => 20.0, 'end' => 30.0, 'reason' => 'repetition_suspect']], $masked->unobservableWindows);
        $this->assertStringContainsString('[20-30] TRANSCRIPT UNOBSERVABLE', $masked->toPromptText());
        $this->assertSame($transcript, $transcript->withSuspectBlocksUnobservable([]));
    }
}
