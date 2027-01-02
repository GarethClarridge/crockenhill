<?php

declare(strict_types=1);

namespace Tests\Feature\Jobs;

use App\Contracts\ServiceTranscriptionInterface;
use App\Data\ChurchServiceTranscript;
use App\Jobs\ClassifyServiceAudio;
use App\Jobs\TranscribeFullService;
use App\Models\MediaProcessingLog;
use App\Services\Media\Audio\MockServiceTranscriptionService;
use App\Services\Media\Audio\ServiceArtifactStorage;
use App\Services\Media\Audio\ServiceTranscriptRecovery;
use App\Services\Media\Audio\ServiceTranscriptRepetitionScreen;
use App\Services\Processing\ProcessingArtifactReuse;
use App\Services\Processing\StorageAdapterHelper;
use App\Support\TranscriptPromptEchoDetector;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\CompressesServiceAudioWithoutFfmpeg;
use Tests\TestCase;

class TranscribeFullServiceTest extends TestCase
{
    use CompressesServiceAudioWithoutFfmpeg;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        $this->compressServiceAudioWithoutFfmpeg();

        Config::set('media-processing.storage.temp_disk', 'local');
        Config::set('media-processing.storage.transcript_disk', 'local');
        Config::set('media-processing.service_structure.transcription_service', 'mock');
    }

    protected function tearDown(): void
    {
        MockServiceTranscriptionService::useTranscript(null);

        parent::tearDown();
    }

    #[Test]
    public function it_stores_the_transcript_json_and_records_the_metadata_path(): void
    {
        $log = MediaProcessingLog::factory()->livestream()->pending()->create();
        Storage::disk('local')->put((string) $log->source_file_path, 'fake video bytes');

        MockServiceTranscriptionService::useTranscript(ChurchServiceTranscript::fromCues([
            ['start' => 0.0, 'end' => 30.0, 'text' => 'Good morning and welcome.'],
            ['start' => 30.0, 'end' => 90.0, 'text' => 'Our first hymn this morning.'],
        ], 5400.0, ChurchServiceTranscript::SOURCE_MOCK));

        $this->runJob($log);

        $expectedPath = 'service-transcripts/unknown-date/other-'.$log->processing_id.'.normalized.json';

        $log->refresh();
        $this->assertSame($expectedPath, $log->serviceTranscriptPath());
        Storage::disk('local')->assertExists($expectedPath);

        $stored = ChurchServiceTranscript::fromArray(
            json_decode((string) Storage::disk('local')->get($expectedPath), true)
        );
        $this->assertSame(5400.0, $stored->duration);
        $this->assertCount(2, $stored->cues);
        $this->assertSame('Good morning and welcome.', $stored->cues[0]['text']);
    }

    /** The mock archives the service audio as the real services do, so classification can run. */
    #[Test]
    public function it_archives_the_service_audio_for_classification_in_mock_mode(): void
    {
        $log = MediaProcessingLog::factory()->livestream()->pending()->create();
        Storage::disk('local')->put((string) $log->source_file_path, 'fake video bytes');

        $this->runJob($log);

        $audio = ClassifyServiceAudio::recordedAudio($log->fresh() ?? $log);

        $this->assertNotNull($audio);
        Storage::disk($audio['disk'])->assertExists($audio['path']);
        $this->assertSame('compressed fake video bytes', Storage::disk($audio['disk'])->get($audio['path']));
    }

    #[Test]
    public function it_strips_prompt_echo_cues_before_persisting_the_transcript(): void
    {
        $log = MediaProcessingLog::factory()->livestream()->pending()->create();
        Storage::disk('local')->put((string) $log->source_file_path, 'fake video bytes');

        MockServiceTranscriptionService::useTranscript(ChurchServiceTranscript::fromCues([
            ['start' => 0.0, 'end' => 3.5, 'text' => 'This is a Christian sermon preached at Crockenhill Baptist Church, in the British conservative evangelical tradition.'],
            ['start' => 3.5, 'end' => 30.0, 'text' => 'Please sit down and let us pray together.'],
        ], 30.0, ChurchServiceTranscript::SOURCE_MOCK));

        $this->runJob($log);

        $stored = ChurchServiceTranscript::fromArray(
            json_decode((string) Storage::disk('local')->get((string) $log->refresh()->serviceTranscriptPath()), true)
        );

        $this->assertCount(1, $stored->cues);
        $this->assertSame('Please sit down and let us pray together.', $stored->cues[0]['text']);
        $this->assertSame(30.0, $stored->duration);
    }

    #[Test]
    public function it_overwrites_the_stored_transcript_on_rerun(): void
    {
        $log = MediaProcessingLog::factory()->livestream()->pending()->create();
        Storage::disk('local')->put((string) $log->source_file_path, 'fake video bytes');

        MockServiceTranscriptionService::useTranscript(ChurchServiceTranscript::fromCues([
            ['start' => 0.0, 'end' => 10.0, 'text' => 'First run transcript.'],
        ], 100.0, ChurchServiceTranscript::SOURCE_MOCK));

        $this->runJob($log);

        MockServiceTranscriptionService::useTranscript(ChurchServiceTranscript::fromCues([
            ['start' => 0.0, 'end' => 20.0, 'text' => 'Second run transcript.'],
        ], 200.0, ChurchServiceTranscript::SOURCE_MOCK));

        $this->runJob($log->refresh());

        $log->refresh();
        $transcriptPath = (string) $log->serviceTranscriptPath();

        $stored = ChurchServiceTranscript::fromArray(
            json_decode((string) Storage::disk('local')->get($transcriptPath), true)
        );
        $this->assertSame('Second run transcript.', $stored->cues[0]['text']);
        $this->assertSame(200.0, $stored->duration);
    }

    /**
     * 117 of the 252 runs decoded before the 09-17 fix already hold a file at the path a new
     * `normalized` transcript would take. `putJson()` replaces in place, so a re-transcription
     * would destroy the old text, which is also the way back. The new text takes a path of its own.
     */
    #[Test]
    public function it_never_overwrites_a_transcript_file_that_already_holds_the_path(): void
    {
        $log = MediaProcessingLog::factory()->livestream()->pending()->create();
        Storage::disk('local')->put((string) $log->source_file_path, 'fake video bytes');
        $basePath = 'service-transcripts/unknown-date/other-'.$log->processing_id.'.normalized.json';
        Storage::disk('local')->put($basePath, 'the old transcript, untracked');

        MockServiceTranscriptionService::useTranscript(ChurchServiceTranscript::fromCues([
            ['start' => 0.0, 'end' => 20.0, 'text' => 'The new decode.'],
        ], 200.0, ChurchServiceTranscript::SOURCE_MOCK));

        $this->runJob($log);

        $installed = (string) $log->refresh()->serviceTranscriptPath();

        $this->assertSame('the old transcript, untracked', Storage::disk('local')->get($basePath));
        $this->assertNotSame($basePath, $installed);
        $this->assertStringStartsWith('service-transcripts/unknown-date/other-'.$log->processing_id.'.normalized-', $installed);
        $stored = ChurchServiceTranscript::fromArray(json_decode((string) Storage::disk('local')->get($installed), true));
        $this->assertSame('The new decode.', $stored->cues[0]['text']);
    }

    /**
     * Recovering the 2026-09-05 outage re-dispatches transcription for runs
     * whose transcript survived intact on the volume. Transcription is the most
     * expensive step in the pipeline and the recording has not changed, so a
     * resume adopts what is there instead of paying for it again.
     */
    #[Test]
    public function it_reuses_the_stored_transcript_when_resuming_a_failed_run(): void
    {
        $log = MediaProcessingLog::factory()->livestream()->pending()->create();
        Storage::disk('local')->put((string) $log->source_file_path, 'fake video bytes');

        $transcriptPath = 'temp/service_transcript_'.$log->processing_id.'.json';
        Storage::disk('local')->put($transcriptPath, (string) json_encode(ChurchServiceTranscript::fromCues([
            ['start' => 0.0, 'end' => 30.0, 'text' => 'Survived the outage.'],
        ], 100.0, ChurchServiceTranscript::SOURCE_MOCK)->toArray()));
        $log->putServiceTranscriptPath($transcriptPath);

        MockServiceTranscriptionService::useTranscript(ChurchServiceTranscript::fromCues([
            ['start' => 0.0, 'end' => 10.0, 'text' => 'A fresh transcription that must not run.'],
        ], 50.0, ChurchServiceTranscript::SOURCE_MOCK));

        $this->runJob($log->refresh(), resuming: true);

        $stored = ChurchServiceTranscript::fromArray(
            json_decode((string) Storage::disk('local')->get($transcriptPath), true)
        );
        $this->assertSame('Survived the outage.', $stored->cues[0]['text']);
        $this->assertSame(100.0, $stored->duration);
    }

    /**
     * The outage that makes reuse worth having also truncates files. A
     * transcript with no cues cannot be told apart from an interrupted write,
     * so a resume must re-transcribe rather than carry an empty one forward.
     */
    #[Test]
    public function it_retranscribes_when_resuming_with_a_transcript_holding_no_cues(): void
    {
        $log = MediaProcessingLog::factory()->livestream()->pending()->create();
        Storage::disk('local')->put((string) $log->source_file_path, 'fake video bytes');

        $transcriptPath = 'temp/service_transcript_'.$log->processing_id.'.json';
        Storage::disk('local')->put($transcriptPath, (string) json_encode([
            'cues' => [],
            'duration' => 0.0,
            'source' => ChurchServiceTranscript::SOURCE_MOCK,
        ]));
        $log->putServiceTranscriptPath($transcriptPath);

        MockServiceTranscriptionService::useTranscript(ChurchServiceTranscript::fromCues([
            ['start' => 0.0, 'end' => 10.0, 'text' => 'The transcription that must run.'],
        ], 50.0, ChurchServiceTranscript::SOURCE_MOCK));

        $this->runJob($log->refresh(), resuming: true);

        $log->refresh();
        $stored = ChurchServiceTranscript::fromArray(
            json_decode((string) Storage::disk('local')->get((string) $log->serviceTranscriptPath()), true)
        );
        $this->assertSame('The transcription that must run.', $stored->cues[0]['text']);
    }

    #[Test]
    public function it_reuses_the_stored_transcript_when_the_source_media_is_gone(): void
    {
        // A reclassification run: the temp source video was cleaned up when
        // the original run completed, but its transcript artifact survives.
        $log = MediaProcessingLog::factory()->livestream()->pending()->create();
        $transcriptPath = 'temp/service_transcript_'.$log->processing_id.'.json';
        Storage::disk('local')->put($transcriptPath, (string) json_encode(ChurchServiceTranscript::fromCues([
            ['start' => 0.0, 'end' => 30.0, 'text' => 'Original run transcript.'],
        ], 100.0, ChurchServiceTranscript::SOURCE_MOCK)->toArray()));
        $log->putServiceTranscriptPath($transcriptPath);

        MockServiceTranscriptionService::useTranscript(ChurchServiceTranscript::fromCues([
            ['start' => 0.0, 'end' => 10.0, 'text' => 'A fresh transcription that must not run.'],
        ], 50.0, ChurchServiceTranscript::SOURCE_MOCK));

        $this->runJob($log->refresh());

        $stored = ChurchServiceTranscript::fromArray(
            json_decode((string) Storage::disk('local')->get($transcriptPath), true)
        );
        $this->assertSame('Original run transcript.', $stored->cues[0]['text']);
        $this->assertSame(100.0, $stored->duration);
    }

    #[Test]
    public function it_still_fails_when_neither_source_media_nor_a_stored_transcript_exists(): void
    {
        $log = MediaProcessingLog::factory()->livestream()->pending()->create();

        $this->expectException(\RuntimeException::class);

        $this->runJob($log);
    }

    #[Test]
    public function it_skips_runs_outside_the_segmentation_pipeline(): void
    {
        $log = MediaProcessingLog::factory()->audio()->pending()->create();

        $this->runJob($log);

        $this->assertNull($log->refresh()->serviceTranscriptPath());
    }

    #[Test]
    public function it_transcribes_auto_trim_video_runs(): void
    {
        $log = MediaProcessingLog::factory()->video()->pending()->create([
            'processing_metadata' => [
                'video_processing_mode' => MediaProcessingLog::VIDEO_PROCESSING_MODE_AUTO_TRIM,
            ],
        ]);
        Storage::disk('local')->put((string) $log->source_file_path, 'fake video bytes');

        $this->runJob($log);

        $this->assertNotNull($log->refresh()->serviceTranscriptPath());
    }

    #[Test]
    public function it_keeps_the_transcript_out_of_temporary_file_cleanup(): void
    {
        $log = MediaProcessingLog::factory()->livestream()->pending()->create();
        Storage::disk('local')->put((string) $log->source_file_path, 'fake video bytes');

        $this->runJob($log);

        $log->refresh();
        // The stored transcript must survive run cleanup: structure:evaluate
        // --processing-id reads it after the run completes.
        $this->assertNotNull($log->serviceTranscriptPath());
        $this->assertNotContains((string) $log->serviceTranscriptPath(), $log->temporaryFilePaths());
    }

    #[Test]
    public function it_recovers_a_pathological_window_before_persisting_the_transcript(): void
    {
        $log = MediaProcessingLog::factory()->livestream()->pending()->create();
        Storage::disk('local')->put((string) $log->source_file_path, 'fake video bytes');
        $initial = ChurchServiceTranscript::fromCues($this->repeatedThankYouCues(), 1500.0, ChurchServiceTranscript::SOURCE_LOCAL_WHISPER);
        $recovered = ChurchServiceTranscript::fromCues([
            ['start' => 0.0, 'end' => 1200.0, 'text' => 'Recovered carol service content.'],
        ], 1500.0, ChurchServiceTranscript::SOURCE_LOCAL_WHISPER);
        MockServiceTranscriptionService::useTranscript($initial);

        $recovery = $this->mock(ServiceTranscriptRecovery::class);
        $recovery->shouldReceive('recover')
            ->once()
            ->withArgs(fn (ChurchServiceTranscript $transcript, string $path, string $processingId): bool => $transcript->cues === $initial->cues
                && $path !== ''
                && $processingId === $log->processing_id)
            ->andReturn($recovered);

        $this->runJob($log, $recovery);

        $stored = ChurchServiceTranscript::fromArray(
            json_decode((string) Storage::disk('local')->get((string) $log->refresh()->serviceTranscriptPath()), true),
        );

        $this->assertSame('Recovered carol service content.', $stored->cues[0]['text']);
        $this->assertSame([], $stored->unobservableWindows);
    }

    #[Test]
    public function it_persists_unobservable_windows_when_targeted_retranscription_still_fails(): void
    {
        $log = MediaProcessingLog::factory()->livestream()->pending()->create();
        Storage::disk('local')->put((string) $log->source_file_path, 'fake video bytes');
        MockServiceTranscriptionService::useTranscript(
            ChurchServiceTranscript::fromCues($this->repeatedThankYouCues(), 1500.0, ChurchServiceTranscript::SOURCE_LOCAL_WHISPER),
        );
        $unobservable = ChurchServiceTranscript::fromCues(
            [],
            1500.0,
            ChurchServiceTranscript::SOURCE_LOCAL_WHISPER,
            [['start' => 0.0, 'end' => 1200.0, 'reason' => 'retranscription_failed']],
        );

        $recovery = $this->mock(ServiceTranscriptRecovery::class);
        $recovery->shouldReceive('recover')->once()->andReturn($unobservable);

        $this->runJob($log, $recovery);

        $stored = ChurchServiceTranscript::fromArray(
            json_decode((string) Storage::disk('local')->get((string) $log->refresh()->serviceTranscriptPath()), true),
        );

        $this->assertSame([], $stored->cues);
        $this->assertSame($unobservable->unobservableWindows, $stored->unobservableWindows);
        $this->assertSame($unobservable->unobservableWindows, $log->refresh()->serviceTranscriptUnobservableWindows());
    }

    /** @return list<array{start: float, end: float, text: string}> */
    private function repeatedThankYouCues(): array
    {
        $cues = [];

        for ($index = 0; $index < 40; $index++) {
            $cues[] = ['start' => $index * 30.0, 'end' => ($index + 1) * 30.0, 'text' => 'Thank you.'];
        }

        return $cues;
    }

    /**
     * The real losing sequence: the job holds one instance of the log for the
     * whole step, and the transcription service records its `raw` payload and
     * archived audio against the same row through a fresh query part-way
     * through. Writing the job's snapshot back afterwards discarded both.
     */
    #[Test]
    public function it_preserves_artifacts_recorded_while_the_step_was_running(): void
    {
        $log = MediaProcessingLog::factory()->livestream()->pending()->create();
        Storage::disk('local')->put((string) $log->source_file_path, 'fake video bytes');

        MockServiceTranscriptionService::useTranscript(ChurchServiceTranscript::fromCues([
            ['start' => 0.0, 'end' => 30.0, 'text' => 'Good morning and welcome.'],
        ], 5400.0, ChurchServiceTranscript::SOURCE_MOCK));

        // The artifact must be written *during* the step: the job refreshes the
        // log before it starts, so anything recorded earlier is already in hand.
        $this->app->bind(ServiceTranscriptionInterface::class, fn (): ServiceTranscriptionInterface => new class implements ServiceTranscriptionInterface
        {
            public function transcribeEdgeWindow(string $audioPath, bool $aligned = false): array
            {
                return [];
            }

            public function alignedEdgeWordTiming(): string
            {
                return 'dtw';
            }

            public function transcribeService(string $audioOrVideoPath, string $processingId, ?string $prompt = null): ChurchServiceTranscript
            {
                app(ServiceArtifactStorage::class)->putJson($processingId, 'raw', ['segments' => []]);

                return ChurchServiceTranscript::fromCues(
                    [['start' => 0.0, 'end' => 30.0, 'text' => 'Good morning and welcome.']],
                    5400.0,
                    ChurchServiceTranscript::SOURCE_MOCK,
                );
            }
        });

        $this->runJob($log);

        $metadata = MediaProcessingLog::findOrFail($log->id)->processing_metadata?->toArray() ?? [];
        $kinds = array_column($metadata[ServiceArtifactStorage::METADATA_KEY] ?? [], 'kind');

        $this->assertContains('raw', $kinds);
        $this->assertNotNull($metadata['service_transcript_path'] ?? null);
    }

    #[Test]
    public function it_records_the_repetition_screen_alongside_the_stored_transcript(): void
    {
        // Recorded here rather than at the sermon step so structure detection
        // and analysis both run with it already on the row: by the time a sermon
        // section exists, the detector has already read the looping text as
        // though it were speech.
        $cues = [];

        for ($index = 0; $index < 12; $index++) {
            $cues[] = [
                'start' => 100.0 + $index * 4.0,
                'end' => 104.0 + $index * 4.0,
                'text' => 'God did what was necessary in order to make sure they won.',
            ];
        }

        $log = MediaProcessingLog::factory()->livestream()->pending()->create();
        Storage::disk('local')->put((string) $log->source_file_path, 'fake video bytes');

        MockServiceTranscriptionService::useTranscript(
            ChurchServiceTranscript::fromCues($cues, 5400.0, ChurchServiceTranscript::SOURCE_MOCK),
        );

        $this->runJob($log);

        $blocks = $log->refresh()->recordedTranscriptSuspectBlocks();

        $this->assertNotNull($blocks);
        $this->assertCount(1, $blocks);
        $this->assertSame('repeated_phrase_loop', $blocks[0]['reason']);
        $this->assertSame(12, $blocks[0]['repeats']);
    }

    /**
     * The 11-02 round re-transcribed 33 runs whose recovery pass had stamped the
     * transcript it installed in September. The job replaced that transcript
     * and left the September stamp behind, so every re-sliced sermon read as
     * owed against a transcript the run no longer held — and a re-transcription
     * that was *not* followed by a re-slice would have read as current.
     */
    #[Test]
    public function it_stamps_the_content_of_the_transcript_it_replaces_a_recovered_one_with(): void
    {
        $log = MediaProcessingLog::factory()->livestream()->pending()->create();
        Storage::disk('local')->put((string) $log->source_file_path, 'fake video bytes');
        $log->recordServiceTranscriptContent('hash-of-the-september-recovery');

        $fresh = ChurchServiceTranscript::fromCues([
            ['start' => 0.0, 'end' => 30.0, 'text' => 'The round re-transcription.'],
        ], 100.0, ChurchServiceTranscript::SOURCE_MOCK);
        MockServiceTranscriptionService::useTranscript($fresh);

        $this->runJob($log->refresh());

        $log->refresh();
        $held = ChurchServiceTranscript::fromArray(
            json_decode((string) Storage::disk('local')->get((string) $log->serviceTranscriptPath()), true)
        );

        $this->assertSame(
            MediaProcessingLog::hashServiceTranscriptContent($held),
            $log->processing_metadata?->toArray()['service_transcript_content']['hash'] ?? null,
        );

        $log->recordSermonDerivedFrom(MediaProcessingLog::hashServiceTranscriptContent($held));
        $this->assertFalse($log->refresh()->sermonDerivationIsOwed());
    }

    /** The reuse branch rewrites the file through the prompt-echo filter, so it installs content too. */
    #[Test]
    public function it_stamps_the_content_of_a_reused_transcript(): void
    {
        $log = MediaProcessingLog::factory()->livestream()->pending()->create();
        Storage::disk('local')->put((string) $log->source_file_path, 'fake video bytes');

        $transcriptPath = 'temp/service_transcript_'.$log->processing_id.'.json';
        $reused = ChurchServiceTranscript::fromCues([
            ['start' => 0.0, 'end' => 30.0, 'text' => 'Survived the outage.'],
        ], 100.0, ChurchServiceTranscript::SOURCE_MOCK);
        Storage::disk('local')->put($transcriptPath, (string) json_encode($reused->toArray()));
        $log->putServiceTranscriptPath($transcriptPath);
        $log->recordServiceTranscriptContent('hash-of-an-older-transcript');

        $this->runJob($log->refresh(), resuming: true);

        $this->assertSame(
            MediaProcessingLog::hashServiceTranscriptContent($reused),
            $log->refresh()->processing_metadata?->toArray()['service_transcript_content']['hash'] ?? null,
        );
    }

    private function runJob(
        MediaProcessingLog $log,
        ?ServiceTranscriptRecovery $recovery = null,
        bool $resuming = false,
    ): void {
        $this->handleJob(
            new TranscribeFullService($log, $resuming),
            app(StorageAdapterHelper::class),
            app(ServiceTranscriptionInterface::class),
            app(TranscriptPromptEchoDetector::class),
            $recovery ?? app(ServiceTranscriptRecovery::class),
            app(ProcessingArtifactReuse::class),
            app(ServiceTranscriptRepetitionScreen::class),
        );
    }
}
