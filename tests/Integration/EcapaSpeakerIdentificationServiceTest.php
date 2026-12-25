<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Services\Preacher\EcapaSpeakerIdentificationService;
use App\Services\Preacher\ScriptSpeakerIdentificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class EcapaSpeakerIdentificationServiceTest extends TestCase
{
    use RefreshDatabase;

    private EcapaSpeakerIdentificationService $service;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        config([
            'media-processing.storage.sermon_disk' => 'public',
            'media-processing.speaker_identification.python_path' => 'python3',
            'media-processing.speaker_identification.ecapa_script_path' => base_path('scripts/extract_ecapa_embedding.py'),
            'media-processing.speaker_identification.ecapa_model_dir' => '/opt/speechbrain/spkrec-ecapa-voxceleb',
        ]);

        Storage::disk('public')->put('sermons/audio/talk.mp3', 'fake audio');
        $this->service = new EcapaSpeakerIdentificationService;
    }

    #[Test]
    public function it_runs_the_ecapa_script_against_the_baked_model_and_reads_the_window_count(): void
    {
        Process::fake([
            '*' => Process::result('{"embedding":[0.6,0.8],"duration_used":300.0,"window_count":5,"audible_share":0.912,"audio_duration":1800.0,"policy":"ecapa-5x60-centred-v1"}'),
        ]);

        $result = $this->service->extractEmbedding('sermons/audio/talk.mp3');

        $this->assertTrue($result->success);
        $this->assertSame([0.6, 0.8], $result->embedding);
        $this->assertSame(300.0, $result->durationUsed);
        $this->assertSame(5, $result->windowCount);
        $this->assertSame(0.912, $result->audibleShare);
        $this->assertFalse($result->insufficientAudio);

        Process::assertRan(function (PendingProcess $process): bool {
            return $process->command === [
                'python3',
                base_path('scripts/extract_ecapa_embedding.py'),
                'extract',
                Storage::disk('public')->path('sermons/audio/talk.mp3'),
                '--model-dir',
                '/opt/speechbrain/spkrec-ecapa-voxceleb',
            ] && $process->timeout === 300;
        });
    }

    #[Test]
    public function too_little_audio_is_reported_apart_from_a_failure(): void
    {
        Process::fake([
            '*' => Process::result(
                output: '',
                errorOutput: 'insufficient_audio: no window of talk.mp3 (9.0s) reached 15s',
                exitCode: ScriptSpeakerIdentificationService::EXIT_INSUFFICIENT_AUDIO,
            ),
        ]);

        $result = $this->service->extractEmbedding('sermons/audio/talk.mp3');

        $this->assertFalse($result->success);
        $this->assertTrue($result->insufficientAudio);
        $this->assertNull($result->embedding);
        $this->assertStringContainsString('insufficient_audio', (string) $result->errorMessage);
    }

    #[Test]
    public function a_crashed_script_is_a_failure_not_insufficient_audio(): void
    {
        Process::fake([
            '*' => Process::result(output: '', errorOutput: 'ECAPA model not found', exitCode: 1),
        ]);

        $result = $this->service->extractEmbedding('sermons/audio/talk.mp3');

        $this->assertFalse($result->success);
        $this->assertFalse($result->insufficientAudio);
        $this->assertStringContainsString('Extraction script failed', (string) $result->errorMessage);
    }

    #[Test]
    public function a_missing_script_fails_without_running_anything(): void
    {
        config(['media-processing.speaker_identification.ecapa_script_path' => '/nonexistent/extract.py']);
        Process::fake();

        $result = (new EcapaSpeakerIdentificationService)->extractEmbedding('sermons/audio/talk.mp3');

        $this->assertFalse($result->success);
        $this->assertStringContainsString('script not found', (string) $result->errorMessage);
        Process::assertNothingRan();
    }

    #[Test]
    public function the_script_uses_the_insufficient_audio_exit_code_the_service_expects(): void
    {
        $script = (string) file_get_contents(base_path('scripts/extract_ecapa_embedding.py'));

        $this->assertMatchesRegularExpression(
            '/^EXIT_INSUFFICIENT_AUDIO = '.ScriptSpeakerIdentificationService::EXIT_INSUFFICIENT_AUDIO.'$/m',
            $script,
        );
    }

    /**
     * The script's own measure, run on real samples: only silence lasting a second or more counts.
     */
    #[Test]
    public function the_script_measures_the_share_of_sound_that_is_not_a_second_or_more_of_silence(): void
    {
        if (! Process::run(['python3', '-c', 'import numpy'])->successful()) {
            $this->markTestSkipped('numpy is not installed here.');
        }

        $result = Process::path(base_path('scripts'))->run(['python3', '-c', <<<'PY'
            import numpy as np
            from extract_ecapa_embedding import quiet_samples
            tone = np.full(16000, 0.1, dtype="float32")
            gap = np.zeros(15999, dtype="float32")
            long = np.zeros(32000, dtype="float32")
            print(quiet_samples(np.concatenate([tone, gap, tone, long])))
            PY]);

        $this->assertSame('32000', trim($result->output()), $result->errorOutput());
    }

    #[Test]
    public function it_reads_the_json_after_informational_lines(): void
    {
        Process::fake([
            '*' => Process::result("Loaded the voice encoder model on cpu in 0.02 seconds.\n{\"embedding\":[0.1,0.2],\"duration_used\":60.0}\n"),
        ]);

        $result = $this->service->extractEmbedding('sermons/audio/talk.mp3');

        $this->assertTrue($result->success);
        $this->assertSame([0.1, 0.2], $result->embedding);
        $this->assertSame(60.0, $result->durationUsed);
        $this->assertNull($result->errorMessage);
    }

    #[Test]
    public function output_without_json_is_a_failure(): void
    {
        Process::fake([
            '*' => Process::result("Loaded the voice encoder model on cpu in 0.02 seconds.\n"),
        ]);

        $result = $this->service->extractEmbedding('sermons/audio/talk.mp3');

        $this->assertFalse($result->success);
        $this->assertNull($result->embedding);
        $this->assertSame('Invalid extraction script output', $result->errorMessage);
    }

    #[Test]
    public function missing_audio_is_a_failure(): void
    {
        $result = $this->service->extractEmbedding('sermons/audio/nonexistent.mp3');

        $this->assertFalse($result->success);
        $this->assertStringContainsString('not found', (string) $result->errorMessage);
    }
}
