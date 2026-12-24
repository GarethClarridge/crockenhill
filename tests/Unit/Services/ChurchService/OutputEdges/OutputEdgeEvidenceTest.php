<?php

declare(strict_types=1);

namespace Tests\Unit\Services\ChurchService\OutputEdges;

use App\Data\ChurchServiceTranscript;
use App\Enums\ServiceSectionType;
use App\Exceptions\OutputEdgeTimingsMissing;
use App\Models\MediaProcessingLog;
use App\Models\ServiceSection;
use App\Models\Song;
use App\Services\ChurchService\OutputEdges\OutputEdgeEvidence;
use App\Services\ChurchService\OutputEdgeWordTimings;
use Illuminate\Support\Facades\DB;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class OutputEdgeEvidenceTest extends TestCase
{
    private const RECORDED = [['start' => 1.0, 'end' => 2.0, 'text' => 'The run said this.']];

    private const TRIED = [['start' => 1.0, 'end' => 2.0, 'text' => 'The candidate says this.']];

    #[Test]
    public function a_candidate_transcript_never_answers_for_the_runs_own(): void
    {
        $this->mock(OutputEdgeWordTimings::class, fn (MockInterface $mock) => $mock->shouldReceive('cues')->andReturn(self::RECORDED));
        $candidate = ChurchServiceTranscript::fromArray(['cues' => self::TRIED, 'duration' => 10.0, 'full_text' => '', 'provider' => 'mock', 'model' => 'mock']);
        $evidence = new OutputEdgeEvidence($this->processingRun(), $candidate);

        $this->assertSame('The candidate says this.', $evidence->cues()[0]['text']);
        $this->assertSame(self::RECORDED, $evidence->recordedCues());
        $this->assertSame(self::RECORDED, $evidence->onRecordedTranscript()->cues());
    }

    #[Test]
    public function a_reading_is_made_once_and_a_missing_decode_is_missing_each_time(): void
    {
        $this->mock(OutputEdgeWordTimings::class, function (MockInterface $mock): void {
            $mock->shouldReceive('cues')->once()->andReturn(self::RECORDED);
            $mock->shouldReceive('read')->once()->andThrow(new OutputEdgeTimingsMissing('edge_word_timings_missing: none', ['start' => 1.0, 'end' => 2.0]));
        });
        $evidence = new OutputEdgeEvidence($this->processingRun());

        $this->assertSame($evidence->cues(), $evidence->cues());

        foreach ([1, 2] as $asked) {
            try {
                $evidence->decode(['start' => 1.0, 'end' => 2.0]);
                $this->fail('An undecoded window must be refused.');
            } catch (OutputEdgeTimingsMissing $missing) {
                $this->assertSame('edge_word_timings_missing: none', $missing->getMessage());
                $this->assertSame(['start' => 1.0, 'end' => 2.0], $missing->window);
            }
        }
    }

    #[Test]
    public function evidence_given_in_memory_needs_no_database(): void
    {
        DB::shouldReceive('connection')->never();
        $song = (new Song)->forceFill(['id' => 7, 'title' => 'Amazing grace', 'lyrics_plain' => 'How sweet the sound']);
        $section = (new ServiceSection)->forceFill(['id' => 1, 'section_type' => ServiceSectionType::Song->value, 'start_time' => 10.0, 'end_time' => 20.0,
            'metadata' => ['transcript_song_match' => ['song_id' => 7]]]);
        $section->setRelation('churchServiceItem', null);
        $prayer = (new ServiceSection)->forceFill(['id' => 2, 'section_type' => ServiceSectionType::Prayer->value, 'start_time' => 20.0, 'end_time' => 30.0]);
        $evidence = new OutputEdgeEvidence($this->processingRun(), sections: [$section, $prayer], songs: [$song]);

        $this->assertSame([1, 2], $evidence->sections()->pluck('id')->all());
        $this->assertSame([1], $evidence->songSections()->pluck('id')->all());
        $this->assertSame('How sweet the sound', $evidence->lyricsOf($section));
        $this->assertSame([7], $evidence->serviceSongs()->pluck('id')->all());
        $this->assertNull($evidence->levels());
        $this->assertNull($evidence->timeline());
    }

    /** The evidence object is where a rule's inputs are read; a rule that reads for itself cannot be tested or reused from it. */
    #[Test]
    #[DataProvider('rules')]
    public function a_rule_reads_nothing_for_itself(string $file): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 5).'/app/Services/ChurchService/'.$file.'.php');

        foreach (['serviceSections(', 'Storage::', '::query()', 'recordedFor(', 'app(OutputEdgeWordTimings::class)', 'app(SongEndStems::class)'] as $read) {
            $this->assertStringNotContainsString($read, $source, $file.' reads '.$read);
        }
    }

    #[Test]
    public function what_is_worked_out_from_a_run_is_worked_out_once_unless_it_raised(): void
    {
        $evidence = new OutputEdgeEvidence($this->processingRun(), sections: []);
        $asked = 0;
        $read = static function () use (&$asked): ?string {
            return ++$asked === 1 ? throw new \RuntimeException('not banked yet') : null;
        };

        try {
            $evidence->once('song ending', $read);
            $this->fail('The first read raises.');
        } catch (\RuntimeException) {
            $this->assertNull($evidence->once('song ending', $read));
        }
        $this->assertNull($evidence->once('song ending', $read));
        $this->assertSame(2, $asked);
    }

    /** @return array<string, array{string}> */
    public static function rules(): array
    {
        $files = ['CueSafeExtractionPlan', 'SongEndSpeechOnset', 'SongTailSpeechOnset', 'SongTailLastLyric', 'SongEndSpokenWords', 'SongStartGap', 'DependentSongOpening',
            ...array_values(array_diff(array_map(static fn (string $path): string => 'OutputEdges/'.substr(explode('/OutputEdges/', $path)[1], 0, -4),
                [...glob(dirname(__DIR__, 5).'/app/Services/ChurchService/OutputEdges/*.php') ?: [], ...glob(dirname(__DIR__, 5).'/app/Services/ChurchService/OutputEdges/*/*.php') ?: []]), ['OutputEdges/OutputEdgeEvidence']))];

        return array_combine($files, array_map(static fn (string $file): array => [$file], $files));
    }

    private function processingRun(): MediaProcessingLog
    {
        return (new MediaProcessingLog)->forceFill(['processing_id' => 'evidence-run', 'duration' => 100.0]);
    }
}
