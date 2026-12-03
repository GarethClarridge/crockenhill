<?php

declare(strict_types=1);

namespace Tests\Integration\Actions;

use App\Actions\FlagSermonTextPredatesEvidence;
use App\Actions\FlagSuspectTranscriptRepetition;
use App\Data\ChurchServiceTranscript;
use App\Enums\ServiceSectionType;
use App\Models\MediaProcessingLog;
use App\Models\ServiceSection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Transcript holds follow the transcript: whichever pass installs new cues, the spoken
 * sections are screened against them again. Found 2026-11-26: 17 sections still asked about
 * a loop their run's transcript no longer held.
 */
class InstallServiceTranscriptHoldsTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function installing_a_transcript_without_the_loop_withdraws_the_repetition_hold(): void
    {
        $run = MediaProcessingLog::factory()->livestream()->create();
        $section = $this->sermonSection($run, [FlagSuspectTranscriptRepetition::FLAG]);

        $outcome = $run->installServiceTranscript('service-transcripts/clean.json', $this->transcript([
            'Do please open your Bibles at Colossians chapter two this morning.',
            'We are going to look together at the first five verses of the chapter.',
        ]));

        $section->refresh();
        $this->assertNotContains(FlagSuspectTranscriptRepetition::FLAG, $section->metadata['review_flags']);
        $this->assertSame(1, $outcome['repetition']['withdrawn']);
    }

    #[Test]
    public function installing_a_looping_transcript_raises_the_hold(): void
    {
        $run = MediaProcessingLog::factory()->livestream()->create();
        $section = $this->sermonSection($run, []);

        $run->installServiceTranscript('service-transcripts/looped.json', $this->transcript(
            array_fill(0, 12, 'and he was a man of the time'),
        ));

        $section->refresh();
        $this->assertContains(FlagSuspectTranscriptRepetition::FLAG, $section->metadata['review_flags']);
        $this->assertTrue($section->needs_manual_review);
    }

    /** The saved sermon text was sliced from the transcript being replaced, loop and all. */
    #[Test]
    public function replacing_the_transcript_a_sermon_text_came_from_holds_the_text(): void
    {
        $run = MediaProcessingLog::factory()->livestream()->create();
        $run->installServiceTranscript('service-transcripts/first.json', $this->transcript(['The first decoding of the sermon.']));
        $run->recordSermonDerivedFrom((string) data_get($run->processing_metadata?->toArray(), 'service_transcript_content.hash'));
        $section = $this->sermonSection($run, []);

        $outcome = $run->installServiceTranscript('service-transcripts/second.json', $this->transcript(['A better decoding of the sermon.']));

        $this->assertContains(FlagSermonTextPredatesEvidence::FLAG, $section->refresh()->metadata['review_flags']);
        $this->assertSame(1, $outcome['derivation']['raised']);
    }

    /**
     * @param  list<string>  $flags
     */
    private function sermonSection(MediaProcessingLog $run, array $flags): ServiceSection
    {
        return ServiceSection::factory()->create([
            'media_processing_log_id' => $run->id,
            'section_type' => ServiceSectionType::Sermon,
            'start_time' => 0.0,
            'end_time' => 600.0,
            'needs_manual_review' => $flags !== [],
            'metadata' => ['review_flags' => $flags],
        ]);
    }

    /**
     * @param  list<string>  $lines
     */
    private function transcript(array $lines): ChurchServiceTranscript
    {
        return ChurchServiceTranscript::fromArray([
            'cues' => array_map(
                static fn (string $line, int $index): array => ['start' => $index * 5.0, 'end' => $index * 5.0 + 5.0, 'text' => $line],
                $lines,
                array_keys($lines),
            ),
            'duration' => 600.0,
        ]);
    }
}
