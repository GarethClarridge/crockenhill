<?php

declare(strict_types=1);

namespace Tests\Feature\Services\ChurchService;

use App\Contracts\ServiceTranscriptionInterface;
use App\Models\MediaProcessingLog;
use App\Services\ChurchService\JoinSpeechEvidence;
use App\Services\ChurchService\PrepareOutputEdgeEvidence;
use App\Services\Media\Audio\ServiceArtifactStorage;
use App\Services\Sermon\SermonExtractionPlanResolver;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Storage;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * J5's first half: the stretch around each join is decoded and denoised, banked on the run, and what it says is
 * recorded. The recording is 38 s of tone, 24 s of digital silence and 38 s of tone, joined at 50 s.
 */
class JoinSpeechEvidenceTest extends TestCase
{
    use DatabaseTransactions;

    private string $directory;

    private int $decodes = 0;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        config(['media-processing.storage.service_artifact_disk' => 'local', 'media-processing.service_structure.transcription_service' => 'mock']);
        Config::set('media-processing.ffmpeg.ffmpeg_path', '/usr/bin/ffmpeg');
        $this->directory = sys_get_temp_dir().'/join-evidence-'.uniqid();
        mkdir($this->directory);
        $this->denoiserCopiesItsInput();
        $this->decodes = 0;
        $this->mock(ServiceTranscriptionInterface::class, function (MockInterface $mock): void {
            $mock->shouldReceive('transcribeEdgeWindow')->andReturnUsing(function (): array {
                $this->decodes++;

                // The stretch is 15–85 s: the voice is heard from 16 to 37.8 s and from 62.2 to 84 s.
                return [['word' => ' said', 'start' => 1.0, 'end' => 22.8], ['word' => ' then', 'start' => 47.2, 'end' => 69.0]];
            });
        });
    }

    protected function tearDown(): void
    {
        (new Process(['rm', '-rf', $this->directory]))->run();

        parent::tearDown();
    }

    #[Test]
    public function a_touching_join_records_the_dead_air_either_side_of_it_from_banked_words_and_denoised_levels(): void
    {
        $run = $this->recordedRun();

        $summary = app(JoinSpeechEvidence::class)->record($run, [['start_time' => 0.0, 'end_time' => 50.0], ['start_time' => 50.0, 'end_time' => 100.0]]);

        self::assertSame(['joins' => 1, 'decoded' => 1, 'measured' => 1, 'failures' => []], $summary);
        $recorded = $run->fresh()->processing_metadata['join_check'];
        self::assertSame(JoinSpeechEvidence::RULE, $recorded['rule']);
        $join = $recorded['joins'][0];
        self::assertSame('complete', $join['evidence']);
        self::assertTrue($join['touching']);
        self::assertEqualsWithDelta(12.0, $join['dead_end'], 0.3);
        self::assertEqualsWithDelta(12.2, $join['dead_start'], 0.3);
        self::assertEqualsWithDelta(24.2, $join['dead_both'], 0.5);
        self::assertFalse($join['end_cuts_in']);
    }

    #[Test]
    public function the_decodes_are_banked_under_their_own_kind_so_no_edge_rule_can_read_them(): void
    {
        $run = $this->recordedRun();

        app(JoinSpeechEvidence::class)->record($run, [['start_time' => 0.0, 'end_time' => 50.0], ['start_time' => 50.0, 'end_time' => 100.0]]);

        $kinds = array_column(ServiceArtifactStorage::recordedFor($run->fresh()), 'kind');
        self::assertCount(1, array_filter($kinds, static fn (string $kind): bool => str_starts_with($kind, 'join-check-words-')));
        self::assertCount(1, array_filter($kinds, static fn (string $kind): bool => str_starts_with($kind, 'join-check-levels-')));
        self::assertSame([], array_filter($kinds, static fn (string $kind): bool => str_starts_with($kind, 'edge-words-')));
    }

    #[Test]
    public function a_second_record_decodes_and_denoises_nothing_again(): void
    {
        $run = $this->recordedRun();
        $spans = [['start_time' => 0.0, 'end_time' => 50.0], ['start_time' => 50.0, 'end_time' => 100.0]];

        app(JoinSpeechEvidence::class)->record($run, $spans);
        $again = app(JoinSpeechEvidence::class)->record($run->fresh(), $spans);

        self::assertSame(1, $this->decodes);
        self::assertSame(0, $again['decoded']);
        self::assertSame(1, $again['measured']);
    }

    #[Test]
    public function a_failed_denoise_is_recorded_as_missing_evidence_and_never_as_dead_air(): void
    {
        Config::set('media-processing.speech_treatment.deep_filter.binary', $this->directory.'/not-installed');
        $run = $this->recordedRun();

        $summary = app(JoinSpeechEvidence::class)->record($run, [['start_time' => 0.0, 'end_time' => 50.0], ['start_time' => 50.0, 'end_time' => 100.0]]);

        self::assertSame(0, $summary['measured']);
        self::assertStringStartsWith('denoise: ', $summary['failures'][0]['reason']);
        $join = $run->fresh()->processing_metadata['join_check']['joins'][0];
        self::assertSame('missing', $join['evidence']);
        self::assertArrayNotHasKey('dead_both', $join);
        self::assertStringStartsWith('denoise ', $join['missing'][0]);
    }

    #[Test]
    public function a_cut_join_is_measured_from_the_stretch_round_each_of_its_cuts(): void
    {
        $run = $this->recordedRun();

        $summary = app(JoinSpeechEvidence::class)->record($run, [['start_time' => 0.0, 'end_time' => 45.0], ['start_time' => 55.0, 'end_time' => 100.0]]);

        self::assertSame(2, $summary['decoded']);
        $join = $run->fresh()->processing_metadata['join_check']['joins'][0];
        self::assertFalse($join['touching']);
        self::assertSame('complete', $join['evidence']);
    }

    #[Test]
    public function a_single_span_has_no_joins_to_check(): void
    {
        $run = $this->recordedRun();

        $summary = app(JoinSpeechEvidence::class)->record($run, [['start_time' => 0.0, 'end_time' => 100.0]]);

        self::assertSame(['joins' => 0, 'decoded' => 0, 'measured' => 0, 'failures' => []], $summary);
        self::assertArrayNotHasKey('join_check', $run->fresh()->processing_metadata->toArray());
    }

    #[Test]
    public function the_edge_step_records_the_joins_of_the_plan_it_resolves(): void
    {
        $run = $this->recordedRun();
        $this->mock(SermonExtractionPlanResolver::class, function (MockInterface $mock): void {
            $mock->shouldReceive('resolve')->once()->andReturn(['segments' => [['start_time' => 0.0, 'end_time' => 50.0], ['start_time' => 50.0, 'end_time' => 100.0]]]);
        });

        $summary = (new \ReflectionMethod(PrepareOutputEdgeEvidence::class, 'recordJoinCheck'))->invoke(app(PrepareOutputEdgeEvidence::class), $run);

        self::assertSame(1, $summary['measured']);
        self::assertSame('complete', $run->fresh()->processing_metadata['join_check']['joins'][0]['evidence']);
    }

    #[Test]
    public function a_plan_that_cannot_be_resolved_is_reported_and_never_holds_the_edge_step(): void
    {
        $run = $this->recordedRun();
        $this->mock(SermonExtractionPlanResolver::class, function (MockInterface $mock): void {
            $mock->shouldReceive('resolve')->andThrow(new \RuntimeException('plan broke'));
        });

        $summary = (new \ReflectionMethod(PrepareOutputEdgeEvidence::class, 'recordJoinCheck'))->invoke(app(PrepareOutputEdgeEvidence::class), $run);

        self::assertSame(['error' => 'plan broke'], $summary);
        self::assertArrayNotHasKey('join_check', $run->fresh()->processing_metadata->toArray());
    }

    private function recordedRun(): MediaProcessingLog
    {
        $run = MediaProcessingLog::factory()->livestream()->processing()->create(['duration' => 100]);
        $source = $this->directory.'/recording.wav';
        (new Process(['/usr/bin/ffmpeg', '-v', 'error', '-y',
            '-filter_complex', '[0:a]volume=-30dB[a];[1:a]atrim=0:24[b];[2:a]volume=-30dB[c];[a][b][c]concat=n=3:v=0:a=1',
            '-f', 'lavfi', '-i', 'sine=frequency=300:sample_rate=48000:duration=38',
            '-f', 'lavfi', '-i', 'anullsrc=r=48000:cl=mono',
            '-f', 'lavfi', '-i', 'sine=frequency=300:sample_rate=48000:duration=38',
            '-c:a', 'pcm_s16le', $source]))->mustRun();
        app(ServiceArtifactStorage::class)->archiveAudio($run->processing_id, $source);

        return $run->fresh();
    }

    private function denoiserCopiesItsInput(): void
    {
        $binary = $this->directory.'/deep-filter';
        file_put_contents($binary, "#!/bin/sh\nmkdir -p \"\$3\"; cp \"\$4\" \"\$3/\$(basename \"\$4\")\"\n");
        chmod($binary, 0755);
        Config::set('media-processing.speech_treatment.deep_filter.binary', $binary);
    }
}
