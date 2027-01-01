<?php

declare(strict_types=1);

namespace Tests\Integration\Services\SectionPublication;

use App\Enums\ServiceSectionType;
use App\Models\MediaProcessingLog;
use App\Models\ServiceSection;
use App\Services\ChurchService\SectionPublication\TalkEndingWords;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class TalkEndingWordsTest extends TestCase
{
    use RefreshDatabase;

    private const CUES = [
        ['start' => 100.0, 'end' => 110.0, 'text' => 'First.'],
        ['start' => 110.0, 'end' => 120.0, 'text' => 'Second.'],
        ['start' => 120.0, 'end' => 130.0, 'text' => 'Third.'],
        ['start' => 130.0, 'end' => 140.0, 'text' => 'Fourth.'],
    ];

    #[Test]
    public function words_removed_at_a_join_are_left_out_and_a_line_the_join_cuts_is_marked(): void
    {
        $ending = TalkEndingWords::for($this->talk([[100.0, 110.0], [125.0, 140.0]]), self::CUES);

        $this->assertSame(['recorded' => true, 'lines' => [
            ['text' => 'First.', 'crosses' => false],
            ['text' => 'Third.', 'crosses' => true],
            ['text' => 'Fourth.', 'crosses' => false],
        ]], $ending);
    }

    #[Test]
    public function a_line_spoken_across_two_touching_spans_is_whole(): void
    {
        $ending = TalkEndingWords::for($this->talk([[100.0, 125.0], [125.0, 130.0]]), self::CUES);

        $this->assertSame(['text' => 'Third.', 'crosses' => false], end($ending['lines']));
    }

    #[Test]
    public function a_line_ending_a_rounding_error_past_the_cut_is_whole(): void
    {
        $ending = TalkEndingWords::for($this->talk([[100.0, 129.995]]), self::CUES);

        $this->assertSame(['text' => 'Third.', 'crosses' => false], end($ending['lines']));
    }

    #[Test]
    public function only_the_last_lines_are_shown_and_always_at_least_one(): void
    {
        $long = str_repeat('word ', 80);
        $cues = [...self::CUES, ['start' => 140.0, 'end' => 150.0, 'text' => $long]];

        $this->assertSame([['text' => $long, 'crosses' => false]], TalkEndingWords::for($this->talk([[100.0, 150.0]]), $cues)['lines']);
    }

    #[Test]
    #[DataProvider('unusableSegments')]
    public function an_unusable_cut_record_leaves_the_words_proposed(mixed $segments): void
    {
        $talk = $this->talk([[100.0, 110.0]]);
        $talk->metadata = ['publication_candidate_extraction' => ['processing_id' => $talk->processingLog->processing_id, 'segments' => $segments]];

        $ending = TalkEndingWords::for($talk, self::CUES);

        $this->assertFalse($ending['recorded']);
        $this->assertSame(['text' => 'Third.', 'crosses' => true], end($ending['lines']));
    }

    /** @return array<string, array{mixed}> */
    public static function unusableSegments(): array
    {
        return [
            'none' => [[]],
            'not a list' => ['broken'],
            'no end' => [[['start_time' => 100.0]]],
            'ends before it starts' => [[['start_time' => 110.0, 'end_time' => 100.0]]],
        ];
    }

    #[Test]
    public function without_a_transcript_the_stored_words_are_only_proposed(): void
    {
        $talk = $this->talk([[100.0, 110.0]]);
        $this->assertNull(TalkEndingWords::for($talk, []));

        $talk->metadata = [...$talk->metadata->toArray(), 'short_talk_boundary' => ['tail' => ['text' => 'Let us pray.']]];

        $this->assertSame(['recorded' => false, 'lines' => [['text' => 'Let us pray.', 'crosses' => false]]], TalkEndingWords::for($talk, []));
    }

    /**
     * A talk detected at 100–125 s, with a clip of the given spans.
     *
     * @param  list<array{0: float, 1: float}>  $spans
     */
    private function talk(array $spans): ServiceSection
    {
        $run = MediaProcessingLog::factory()->livestream()->create();

        return ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id,
            'section_type' => ServiceSectionType::ShortTalk->value,
            'start_time' => 100.0,
            'end_time' => 125.0,
            'extracted_audio_path' => 'section-publications/talk.mp3',
            'metadata' => ['publication_candidate_extraction' => [
                'processing_id' => $run->processing_id,
                'segments' => array_map(static fn (array $span): array => ['start_time' => $span[0], 'end_time' => $span[1]], $spans),
            ]],
        ]);
    }
}
