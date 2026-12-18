<?php

declare(strict_types=1);

namespace Tests\Unit\Services;

use App\Contracts\ServiceTranscriptionInterface;
use App\Data\ChurchServiceTranscript;
use App\Exceptions\NonRetryableTranscriptionException;
use App\Exceptions\TranscriptionException;
use App\Services\ChurchService\SongEndSpeechOnset;
use App\Services\Media\Audio\AudioChunkingService;
use App\Services\Media\Audio\OpenAiServiceTranscriptionService;
use App\Services\Media\Audio\WordTimedCues;
use App\Services\Processing\SermonProcessingLogger;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Mockery;
use OpenAI\Laravel\Facades\OpenAI;
use OpenAI\Resources\Audio;
use OpenAI\Responses\Audio\TranscriptionResponse;
use OpenAI\Testing\Enums\OverrideStrategy;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class OpenAiServiceTranscriptionServiceTest extends TestCase
{
    private OpenAiServiceTranscriptionService $service;

    private mixed $chunkingService;

    /** @var list<string> */
    private array $tempFiles = [];

    protected function setUp(): void
    {
        parent::setUp();

        Config::set('media-processing.transcription.openai_api_key', 'test-key');

        $logger = Mockery::mock(SermonProcessingLogger::class);
        $logger->shouldIgnoreMissing();

        $this->chunkingService = Mockery::mock(AudioChunkingService::class);

        /** @var SermonProcessingLogger $loggerDependency */
        $loggerDependency = $logger;
        /** @var AudioChunkingService $chunkingDependency */
        $chunkingDependency = $this->chunkingService;

        $this->service = new OpenAiServiceTranscriptionService($loggerDependency, $chunkingDependency);
    }

    protected function tearDown(): void
    {
        foreach ($this->tempFiles as $tempFile) {
            if (file_exists($tempFile)) {
                unlink($tempFile);
            }
        }

        parent::tearDown();
    }

    #[Test]
    public function edge_transcription_requests_words_without_service_priming_or_archiving(): void
    {
        $audio = $this->makeTempFile('edge window');
        Config::set('media-processing.service_structure.transcription_model', 'whisper-1');
        OpenAI::fake([TranscriptionResponse::fake(['words' => [['start' => 0.2, 'end' => 0.8, 'word' => 'Amen']]])]);

        $this->assertSame([['start' => 0.2, 'end' => 0.8, 'word' => 'Amen']], $this->service->transcribeEdgeWindow($audio));
        OpenAI::assertSent(Audio::class, fn (string $method, array $parameters): bool => $method === 'transcribe'
            && $parameters['model'] === 'whisper-1'
            && $parameters['timestamp_granularities'] === ['word']
            && $parameters['response_format'] === 'verbose_json'
            && $parameters['prompt'] === ''
            && gettype($parameters['file']) === 'resource (closed)');
        $this->assertFileExists($audio);
    }

    #[Test]
    public function edge_transcription_allows_successful_silence_but_not_missing_word_evidence(): void
    {
        $audio = $this->makeTempFile('edge window');
        OpenAI::fake([TranscriptionResponse::fake(['text' => '', 'words' => []], strategy: OverrideStrategy::Replace),
            TranscriptionResponse::fake(['text' => 'Amen', 'words' => []], strategy: OverrideStrategy::Replace)]);
        $this->assertSame([], $this->service->transcribeEdgeWindow($audio));
        $this->expectException(TranscriptionException::class);
        $this->expectExceptionMessage('text without word timestamps');
        $this->service->transcribeEdgeWindow($audio);
    }

    #[Test]
    public function edge_transcription_retains_the_provider_failure_and_closes_its_file(): void
    {
        $audio = $this->makeTempFile('edge window');
        $failure = new \RuntimeException('provider unavailable');
        OpenAI::fake([$failure]);
        try {
            $this->service->transcribeEdgeWindow($audio);
            $this->fail('The failed request must not be treated as a successful empty decode.');
        } catch (TranscriptionException $exception) {
            $this->assertSame($failure, $exception->getPrevious());
        }
        OpenAI::assertSent(Audio::class, fn (string $method, array $parameters): bool => gettype($parameters['file']) === 'resource (closed)');
    }

    #[Test]
    public function mock_edge_transcription_never_calls_a_remote_provider(): void
    {
        Http::preventStrayRequests();
        OpenAI::fake();
        Config::set('media-processing.service_structure.transcription_service', 'mock');
        $this->assertSame([], app(ServiceTranscriptionInterface::class)->transcribeEdgeWindow('/unused.mp3'));
        Http::assertNothingSent();
        OpenAI::assertNothingSent();
    }

    #[Test]
    public function it_transcribes_a_recording_within_the_upload_limit_in_one_pass(): void
    {
        $sourcePath = $this->makeTempFile('source video bytes');
        $compressedPath = $this->makeTempFile('compressed audio');

        $this->chunkingService->shouldReceive('compressAudioForTranscription')
            ->once()
            ->with($sourcePath, 'proc-1')
            ->andReturn($compressedPath);

        OpenAI::fake([
            TranscriptionResponse::fake([
                'duration' => 42.0,
                'segments' => [
                    $this->segment(0, 0.0, 12.5, ' Good morning and welcome. '),
                    $this->segment(1, 12.5, 42.0, 'Our first hymn this morning.'),
                ],
            ]),
        ]);

        $transcript = $this->service->transcribeService($sourcePath, 'proc-1');

        $this->assertSame(ChurchServiceTranscript::SOURCE_WHISPER_API, $transcript->source);
        $this->assertSame(42.0, $transcript->duration);
        $this->assertSame(
            [
                ['start' => 0.0, 'end' => 12.5, 'text' => 'Good morning and welcome.'],
                ['start' => 12.5, 'end' => 42.0, 'text' => 'Our first hymn this morning.'],
            ],
            $transcript->cues
        );
        $this->assertFileDoesNotExist($compressedPath, 'The compressed working copy is cleaned up.');
    }

    #[Test]
    public function it_chunks_oversized_audio_and_reoffsets_cue_times(): void
    {
        // Force the chunking path: everything is "oversized".
        Config::set('media-processing.transcription.max_file_size', 1);

        $sourcePath = $this->makeTempFile('source video bytes');
        $compressedPath = $this->makeTempFile('compressed audio, larger than one byte');
        $chunkOne = $this->makeTempFile('chunk one');
        $chunkTwo = $this->makeTempFile('chunk two');

        $this->chunkingService->shouldReceive('compressAudioForTranscription')
            ->once()
            ->andReturn($compressedPath);
        $this->chunkingService->shouldReceive('getAudioDuration')
            ->once()
            ->with($compressedPath)
            ->andReturn(700.0);
        $this->chunkingService->shouldReceive('createAudioChunks')
            ->once()
            ->with($compressedPath, 'proc-2', 700.0)
            ->andReturn([$chunkOne, $chunkTwo]);
        $this->chunkingService->shouldReceive('getChunkDurationMinutes')->andReturn(6);
        $this->chunkingService->shouldReceive('getChunkOverlapSeconds')->andReturn(15);
        $this->chunkingService->shouldReceive('cleanupChunkFiles')
            ->once()
            ->with([$chunkOne, $chunkTwo], 'proc-2');

        // Chunk 1 covers 0–360 s; chunk 2 restarts 15 s earlier at 330 s, so
        // chunk 1 content repeats until 360 s — a 30 s (two-overlap) duplicated
        // window. Chunk-2 cues ending inside it are dropped; a cue that starts
        // inside it but crosses chunk 1's true end carries new speech, so it
        // is kept whole.
        OpenAI::fake([
            TranscriptionResponse::fake([
                'duration' => 360.0,
                'segments' => [
                    $this->segment(0, 0.0, 180.0, 'First chunk, first cue.'),
                    $this->segment(1, 180.0, 360.0, 'First chunk, second cue.'),
                ],
            ]),
            TranscriptionResponse::fake([
                'duration' => 370.0,
                'segments' => [
                    $this->segment(0, 0.0, 14.0, 'Overlap repeat — dropped.'),
                    $this->segment(1, 15.0, 30.0, 'Ends exactly at the previous chunk end — dropped.'),
                    $this->segment(2, 28.0, 45.0, 'Crosses the chunk joint — kept.'),
                    $this->segment(3, 45.0, 200.0, 'Second chunk, kept cue.'),
                    $this->segment(4, 200.0, 370.0, 'Second chunk, final cue.'),
                ],
            ]),
        ]);

        $transcript = $this->service->transcribeService($sourcePath, 'proc-2');

        $this->assertSame(
            [
                ['start' => 0.0, 'end' => 180.0, 'text' => 'First chunk, first cue.'],
                ['start' => 180.0, 'end' => 360.0, 'text' => 'First chunk, second cue.'],
                // Chunk 2 starts at 1 × (360 − 15) − 15 = 330 s into the
                // recording; chunk 1 already covered everything up to 360 s,
                // but the joint-crossing cue holds the first words after it.
                ['start' => 358.0, 'end' => 375.0, 'text' => 'Crosses the chunk joint — kept.'],
                ['start' => 375.0, 'end' => 530.0, 'text' => 'Second chunk, kept cue.'],
                ['start' => 530.0, 'end' => 700.0, 'text' => 'Second chunk, final cue.'],
            ],
            $transcript->cues
        );
        $this->assertSame(700.0, $transcript->duration);
    }

    #[Test]
    public function it_throws_when_the_response_has_no_segments(): void
    {
        $sourcePath = $this->makeTempFile('source video bytes');
        $compressedPath = $this->makeTempFile('compressed audio');

        $this->chunkingService->shouldReceive('compressAudioForTranscription')
            ->once()
            ->andReturn($compressedPath);

        // The default fake fixture includes a segment and fake() merges, so
        // replace the whole attribute set to model a segmentless response.
        OpenAI::fake([
            TranscriptionResponse::fake([
                'task' => 'transcribe',
                'language' => 'english',
                'duration' => 10.0,
                'segments' => [],
                'text' => 'A transcript without timings.',
            ], strategy: OverrideStrategy::Replace),
        ]);

        $this->expectException(TranscriptionException::class);
        $this->expectExceptionMessage('no timestamped segments');

        $this->service->transcribeService($sourcePath, 'proc-3');
    }

    #[Test]
    public function an_aligned_edge_request_returns_whisper_1_word_timestamps_with_each_words_own_end_as_its_aligned_end(): void
    {
        Config::set('media-processing.service_structure.transcription_model', 'whisper-1');
        OpenAI::fake([TranscriptionResponse::fake(['words' => [
            ['start' => 0.2, 'end' => 0.8, 'word' => 'Amen'],
            ['start' => 1.0, 'end' => 1.4, 'word' => 'Let'],
        ]])]);

        $words = $this->service->transcribeEdgeWindow($this->makeTempFile('bytes'), aligned: true);

        $this->assertSame([
            ['start' => 0.2, 'end' => 0.8, 'word' => 'Amen', 'aligned_end' => 0.8],
            ['start' => 1.0, 'end' => 1.4, 'word' => 'Let', 'aligned_end' => 1.4],
        ], $words);
        OpenAI::assertSent(Audio::class, fn (string $method, array $parameters): bool => $method === 'transcribe'
            && $parameters['timestamp_granularities'] === ['word']);
    }

    #[Test]
    public function edge_words_from_whisper_1_join_into_cues_with_a_space_between_them(): void
    {
        OpenAI::fake([TranscriptionResponse::fake(['words' => [
            ['start' => 0.2, 'end' => 0.8, 'word' => 'Amen'],
            ['start' => 1.0, 'end' => 1.4, 'word' => 'Let'],
            ['start' => 1.4, 'end' => 1.9, 'word' => 'us'],
            ['start' => 1.9, 'end' => 2.4, 'word' => 'pray'],
        ]])]);

        $words = WordTimedCues::aligned($this->service->transcribeEdgeWindow($this->makeTempFile('bytes'), aligned: true));

        $this->assertSame('Amen Let us pray', WordTimedCues::cues($words)[0]['text']);
    }

    #[Test]
    public function the_provider_declares_a_word_timing_distinct_from_the_local_servers(): void
    {
        $this->assertSame('whisper-1-word-end', $this->service->alignedEdgeWordTiming());
        $this->assertNotSame(SongEndSpeechOnset::WORD_TIMING, $this->service->alignedEdgeWordTiming());
    }

    #[Test]
    public function it_rejects_a_missing_api_key_as_non_retryable(): void
    {
        Config::set('media-processing.transcription.openai_api_key', null);

        $this->expectException(NonRetryableTranscriptionException::class);

        $this->service->transcribeService($this->makeTempFile('bytes'), 'proc-4');
    }

    #[Test]
    public function it_throws_when_the_recording_is_missing(): void
    {
        $this->expectException(TranscriptionException::class);
        $this->expectExceptionMessage('Recording not found');

        $this->service->transcribeService('/nonexistent/recording.mp4', 'proc-5');
    }

    private function makeTempFile(string $contents): string
    {
        $path = tempnam(sys_get_temp_dir(), 'service-transcription-test-');
        file_put_contents($path, $contents);
        $this->tempFiles[] = $path;

        return $path;
    }

    /**
     * @return array<string, mixed>
     */
    private function segment(int $id, float $start, float $end, string $text): array
    {
        return [
            'id' => $id,
            'seek' => 0,
            'start' => $start,
            'end' => $end,
            'text' => $text,
            'tokens' => [],
            'temperature' => 0.0,
            'avg_logprob' => -0.2,
            'compression_ratio' => 1.0,
            'no_speech_prob' => 0.01,
            'transient' => false,
        ];
    }
}
