<?php

declare(strict_types=1);

namespace Tests\Integration\Jobs;

use App\Contracts\ServiceTranscriptionInterface;
use App\Data\ChurchServiceTranscript;
use App\Data\ServiceSourcePart;
use App\Jobs\ClassifyServiceAudio;
use App\Models\MediaProcessingLog;
use App\Services\Media\Audio\AudioClassifier;
use App\Services\Media\Audio\JoinAwareServiceTranscription;
use App\Services\Media\Audio\RmsAnalysisService;
use App\Services\Media\Audio\ServiceArtifactStorage;
use App\Services\Media\ServiceSourceAssembler;
use App\Services\Processing\ProcessingArtifactReuse;
use App\Services\Processing\StorageAdapterHelper;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Process as ProcessFacade;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Process\Process;
use Tests\Support\AudioTimelineFixture;
use Tests\TestCase;

/**
 * A service recorded in parts must leave the run one playable recording on the joined axis, or
 * classification has nothing to read (implementation review finding 1, 2026-11-19).
 */
class MultipartServiceAudioArchiveTest extends TestCase
{
    use RefreshDatabase;

    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('temp');
        Storage::fake('durable');
        Storage::fake('sermons');
        Config::set('media-processing.storage.temp_disk', 'temp');
        Config::set('media-processing.storage.transcript_disk', 'durable');
        Config::set('media-processing.storage.sermon_disk', 'sermons');
        Config::set('media-processing.ffmpeg.ffprobe_path', '/usr/bin/ffprobe');
        Config::set('media-processing.ffmpeg.ffmpeg_path', '/usr/bin/ffmpeg');
        $this->directory = sys_get_temp_dir().'/multipart-archive-'.uniqid();
        mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->directory.'/*') ?: []);
        rmdir($this->directory);

        parent::tearDown();
    }

    #[Test]
    public function the_parent_run_archives_the_joined_recording_and_classification_reads_it(): void
    {
        $a = $this->wav('a.wav', 3.0);
        $b = $this->wav('b.wav', 2.0);
        $assembled = app(ServiceSourceAssembler::class)->assemble([
            new ServiceSourcePart(1, 'side-a', $a, (string) hash_file('sha256', $a), (int) filesize($a)),
            new ServiceSourcePart(2, 'side-b', $b, (string) hash_file('sha256', $b), (int) filesize($b)),
        ], $this->directory.'/working.flac');

        $log = MediaProcessingLog::factory()->livestream()->processing()->create([
            'processing_id' => 'paired-run',
            'extracted_date' => '2008-03-02',
        ]);

        (new JoinAwareServiceTranscription(new class implements ServiceTranscriptionInterface
        {
            public function transcribeEdgeWindow(string $audioPath, bool $aligned = false): array
            {
                return [];
            }

            public function alignedEdgeWordTiming(): string
            {
                return 'none';
            }

            /**
             * Writes as a real transcriber does: its raw response and its audio, under the ID it is given.
             */
            public function transcribeService(string $audioOrVideoPath, string $processingId, ?string $prompt = null): ChurchServiceTranscript
            {
                $storage = app(ServiceArtifactStorage::class);
                $storage->putJson($processingId, 'raw', ['text' => 'part'], ['model' => 'whisper-test']);
                $storage->archiveAudio($processingId, $audioOrVideoPath);

                return ChurchServiceTranscript::fromCues([['start' => 0.5, 'end' => 1.5, 'text' => 'Spoken']], 0.0, ChurchServiceTranscript::SOURCE_LOCAL_WHISPER);
            }
        }))->transcribe($assembled['working_path'], 'paired-run', $assembled['map']);

        $log->refresh();
        $kinds = array_column(ServiceArtifactStorage::recordedFor($log), 'kind');
        sort($kinds);
        $this->assertSame(['audio', 'part-1-audio', 'part-1-raw', 'part-2-audio', 'part-2-raw'], $kinds);
        $this->assertSame([], Storage::disk('durable')->allFiles('service-transcripts/unknown-date'), 'No part artifact is lost under the unresolved date.');
        $this->assertSame([], Storage::disk('sermons')->allFiles('service-audio/unknown-date'));

        $entries = collect($log->processing_metadata?->toArray()[ServiceArtifactStorage::METADATA_KEY] ?? []);
        $this->assertEquals(3.0, $entries->firstWhere('kind', 'part-2-raw')['axis_offset_seconds'] ?? null, 'Each part records where it sits on the joined axis.');

        $audio = ClassifyServiceAudio::recordedAudio($log);
        $this->assertNotNull($audio);
        $this->assertStringNotContainsString('.part-', $audio['path'], 'The run\'s audio is the joined recording, not a part.');
        $archived = Storage::disk($audio['disk'])->path($audio['path']);
        $this->assertEqualsWithDelta(5.0, $this->duration($archived), 0.3, 'The archived audio spans both parts (MP3 framing pads a little).');

        $rmsPath = 'service-transcripts/2008-03-02/morning-paired-run.rms.json';
        Storage::disk('durable')->put($rmsPath, $this->rmsLog(5.0));
        $log->forceFill(['rms_log_path' => $rmsPath])->save();
        ProcessFacade::fake(['*' => ProcessFacade::result(output: AudioTimelineFixture::json([[0, 5, 0.1, 0.9]], 5.0, (string) hash_file('sha256', $archived)))]);

        (new ClassifyServiceAudio($log))->handle(
            app(AudioClassifier::class),
            app(ProcessingArtifactReuse::class),
            app(RmsAnalysisService::class),
            app(ServiceArtifactStorage::class),
            app(StorageAdapterHelper::class),
        );

        $this->assertIsString($log->fresh()?->audio_timeline_path);
    }

    private function wav(string $name, float $seconds): string
    {
        $path = $this->directory.'/'.$name;
        (new Process(['/usr/bin/ffmpeg', '-v', 'error', '-y', '-f', 'lavfi', '-i', "sine=frequency=440:duration={$seconds}:sample_rate=8000", '-c:a', 'pcm_s16le', $path]))->mustRun();

        return $path;
    }

    private function duration(string $path): float
    {
        $process = new Process(['/usr/bin/ffprobe', '-v', 'error', '-show_entries', 'format=duration', '-of', 'csv=p=0', $path]);
        $process->mustRun();

        return (float) trim($process->getOutput());
    }

    private function rmsLog(float $end): string
    {
        $lines = [];

        for ($tenth = 0; $tenth <= $end * 10; $tenth++) {
            $lines[] = sprintf('frame:%d pts:%d pts_time:%.1f', $tenth, $tenth * 800, $tenth / 10);
            $lines[] = 'lavfi.astats.Overall.RMS_level=-25.0';
        }

        return implode("\n", $lines)."\n";
    }
}
