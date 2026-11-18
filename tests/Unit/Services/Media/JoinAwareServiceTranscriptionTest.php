<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Media;

use App\Contracts\ServiceTranscriptionInterface;
use App\Data\ChurchServiceTranscript;
use App\Data\ServiceSourcePart;
use App\Services\Media\Audio\JoinAwareServiceTranscription;
use App\Services\Media\AudioOutputChecker;
use App\Services\Media\ServiceSourceAssembler;
use Illuminate\Support\Facades\Config;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class JoinAwareServiceTranscriptionTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();

        Config::set('media-processing.ffmpeg.ffprobe_path', '/usr/bin/ffprobe');
        Config::set('media-processing.ffmpeg.ffmpeg_path', '/usr/bin/ffmpeg');
        $this->directory = sys_get_temp_dir().'/join-aware-'.uniqid();
        mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->directory.'/*') ?: []);
        rmdir($this->directory);

        parent::tearDown();
    }

    #[Test]
    public function each_part_is_transcribed_alone_and_its_cues_are_placed_on_the_shared_axis(): void
    {
        $a = $this->wav('a.wav', 3.0);
        $b = $this->wav('b.wav', 2.0);
        $assembled = app(ServiceSourceAssembler::class)->assemble([
            new ServiceSourcePart(1, 'side-a', $a, (string) hash_file('sha256', $a), (int) filesize($a)),
            new ServiceSourcePart(2, 'side-b', $b, (string) hash_file('sha256', $b), (int) filesize($b)),
        ], $this->directory.'/working.flac');

        $fake = new class implements ServiceTranscriptionInterface
        {
            /** @var list<int> */
            public array $partSamples = [];

            public function transcribeEdgeWindow(string $audioPath, bool $aligned = false): array
            {
                return [];
            }

            public function alignedEdgeWordTiming(): string
            {
                return 'none';
            }

            public function transcribeService(string $audioOrVideoPath, string $processingId, ?string $prompt = null): ChurchServiceTranscript
            {
                $this->partSamples[] = app(AudioOutputChecker::class)->decodedSamples($audioOrVideoPath);

                return ChurchServiceTranscript::fromCues([
                    ['start' => 0.5, 'end' => 1.5, 'text' => 'Part said '.count($this->partSamples)],
                    ['start' => 1.8, 'end' => 9.0, 'text' => 'Running on past the end of the tape'],
                ], 0.0, ChurchServiceTranscript::SOURCE_LOCAL_WHISPER);
            }
        };

        $transcript = (new JoinAwareServiceTranscription($fake))->transcribe($assembled['working_path'], 'run', $assembled['map']);

        $this->assertSame([24000, 16000], $fake->partSamples, 'Each part is cut at its exact samples.');
        $this->assertSame(5.0, $transcript->duration);
        $this->assertSame(ChurchServiceTranscript::SOURCE_LOCAL_WHISPER, $transcript->source);
        $this->assertSame([0.5, 1.8, 3.5, 4.8], array_column($transcript->cues, 'start'));
        $this->assertSame(3.0, $transcript->cues[1]['end'], 'A cue never runs past its part into the next.');

        foreach ($transcript->cues as $cue) {
            $this->assertFalse($assembled['map']->crossesJoin($cue['start'], $cue['end']));
        }
    }

    private function wav(string $name, float $seconds): string
    {
        $path = $this->directory.'/'.$name;
        (new Process(['/usr/bin/ffmpeg', '-v', 'error', '-y', '-f', 'lavfi', '-i', "sine=frequency=440:duration={$seconds}:sample_rate=8000", '-c:a', 'pcm_s16le', $path]))->mustRun();

        return $path;
    }
}
