<?php

declare(strict_types=1);

namespace Tests\Unit\Services;

use App\Data\ServiceStructure;
use App\Data\ServiceStructureSection;
use App\Services\ChurchService\Structure\InteriorSpeechCoverage;
use App\Services\Media\Audio\AudioTimeline;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\AudioTimelineFixture;
use Tests\TestCase;

/**
 * Run 128's saved composition (D25 A1 fixture): notices at 3252.35–3351.07 with the booklet dispute
 * inside them, the hymn instructions at 3351.07–3392.8 already uncovered, the next section at 3394.87.
 */
class InteriorSpeechCoverageTest extends TestCase
{
    #[Test]
    public function an_answer_that_deletes_no_row_loses_no_speech(): void
    {
        $structure = $this->composition();

        $this->assertSame([], (new InteriorSpeechCoverage)->newlyUncovered($structure, $structure, $this->cues(), $this->timeline()));
    }

    #[Test]
    public function removing_the_notices_newly_uncovers_their_speech(): void
    {
        $before = $this->composition();
        $after = ServiceStructure::fromSections(array_values(array_filter(
            $before->sections,
            static fn (ServiceStructureSection $section): bool => $section->startTime !== 3252.35,
        )), model: 'mock');

        $lost = (new InteriorSpeechCoverage)->newlyUncovered($before, $after, $this->cues(), $this->timeline());

        $this->assertCount(1, $lost);
        $this->assertSame('Please take a booklet from the back.', $lost[0]['text']);
        $this->assertEqualsWithDelta(3260.0, $lost[0]['start'], 0.001);
    }

    #[Test]
    public function the_hymn_instructions_are_uncovered_before_any_answer_and_are_not_newly_lost(): void
    {
        $structure = $this->composition();
        $coverage = new InteriorSpeechCoverage;

        $within = $coverage->uncoveredWithin($structure, 3326.5, 3392.8, $this->cues(), $this->timeline());

        $this->assertCount(1, $within);
        $this->assertSame('Our next hymn is number forty-two.', $within[0]['text']);
        $this->assertSame([], $coverage->newlyUncovered($structure, $structure, $this->cues(), $this->timeline()));
    }

    #[Test]
    public function speech_outside_the_original_interior_is_not_counted(): void
    {
        $before = $this->composition();
        $after = ServiceStructure::fromSections(array_slice($before->sections, 1), model: 'mock');

        $this->assertSame([], (new InteriorSpeechCoverage)->newlyUncovered($before, $after, [['start' => 10.0, 'end' => 40.0, 'text' => 'Welcome.']], $this->timeline()));
    }

    #[Test]
    public function a_cue_with_no_speech_under_it_is_not_speech(): void
    {
        $before = $this->composition();
        $after = ServiceStructure::fromSections(array_values(array_filter($before->sections, static fn (ServiceStructureSection $section): bool => $section->startTime !== 3252.35)), model: 'mock');
        $music = AudioTimeline::fromJson(AudioTimelineFixture::json([[3200, 3400, 0.9, 0.05]], 3500.0));

        $this->assertSame([], (new InteriorSpeechCoverage)->newlyUncovered($before, $after, $this->cues(), $music));
    }

    #[Test]
    public function timeline_speech_with_no_cue_still_counts(): void
    {
        $before = $this->composition();
        $after = ServiceStructure::fromSections(array_values(array_filter($before->sections, static fn (ServiceStructureSection $section): bool => $section->startTime !== 3252.35)), model: 'mock');

        $lost = (new InteriorSpeechCoverage)->newlyUncovered($before, $after, [], $this->timeline());

        $this->assertNotSame([], $lost);
        $this->assertSame('', $lost[0]['text']);
    }

    /** Review finding 9: two touching 0.7 s cues are 1.4 s of speech, whatever the floor says of each alone. */
    #[Test]
    public function adjacent_short_cues_count_as_the_continuous_speech_they_are(): void
    {
        $before = $this->composition();
        $after = ServiceStructure::fromSections(array_values(array_filter($before->sections, static fn (ServiceStructureSection $section): bool => $section->startTime !== 3252.35)), model: 'mock');
        $cues = [
            ['start' => 3300.0, 'end' => 3300.7, 'text' => 'Please'],
            ['start' => 3300.7, 'end' => 3301.4, 'text' => 'sit down.'],
        ];
        $timeline = AudioTimeline::fromJson(AudioTimelineFixture::json([[3295, 3305, 0.05, 0.9]], 3500.0));

        $lost = (new InteriorSpeechCoverage)->newlyUncovered($before, $after, $cues, $timeline);

        $this->assertCount(1, $lost);
        $this->assertSame('Please sit down.', $lost[0]['text']);
        $this->assertLessThanOrEqual(3300.0, $lost[0]['start']);
        $this->assertGreaterThanOrEqual(3301.4, $lost[0]['end']);
    }

    #[Test]
    public function lost_coverage_without_a_timeline_is_reported_as_unverifiable_never_as_silence(): void
    {
        $before = $this->composition();
        $after = ServiceStructure::fromSections(array_values(array_filter($before->sections, static fn (ServiceStructureSection $section): bool => $section->startTime !== 3252.35)), model: 'mock');

        $lost = (new InteriorSpeechCoverage)->newlyUncovered($before, $after, $this->cues(), null);

        $this->assertSame(InteriorSpeechCoverage::EVIDENCE_MISSING, $lost[0]['text']);
        $this->assertSame([], (new InteriorSpeechCoverage)->newlyUncovered($before, $before, $this->cues(), null));
    }

    private function composition(): ServiceStructure
    {
        return ServiceStructure::fromSections([
            $this->section('welcome', 0.0, 120.0),
            $this->section('other', 3252.35, 3351.07),
            $this->section('other', 3394.87, 3500.0),
        ], model: 'mock');
    }

    /** @return list<array{start: float, end: float, text: string}> */
    private function cues(): array
    {
        return [
            ['start' => 3260.0, 'end' => 3340.0, 'text' => 'Please take a booklet from the back.'],
            ['start' => 3355.0, 'end' => 3390.0, 'text' => 'Our next hymn is number forty-two.'],
        ];
    }

    private function timeline(): AudioTimeline
    {
        return AudioTimeline::fromJson(AudioTimelineFixture::json([[3260, 3340, 0.05, 0.9], [3355, 3390, 0.05, 0.9]], 3500.0));
    }

    private function section(string $type, float $start, float $end): ServiceStructureSection
    {
        $section = ServiceStructureSection::fromArray(['type' => $type, 'start_time' => $start, 'end_time' => $end, 'confidence' => 0.95]);
        assert($section instanceof ServiceStructureSection);

        return $section;
    }
}
