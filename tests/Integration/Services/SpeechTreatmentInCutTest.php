<?php

declare(strict_types=1);

namespace Tests\Integration\Services;

use App\Contracts\ServiceTranscriptionInterface;
use App\Data\ChurchServiceTranscript;
use App\Enums\AudioProfile;
use App\Exceptions\DenoiserUnavailableException;
use App\Models\MediaProcessingLog;
use App\Services\Media\Audio\AudioCompressionService;
use App\Services\Media\Audio\ServiceTranscriptReader;
use App\Services\Media\Audio\SpeechTreatmentChooser;
use App\Services\Media\Video\VideoExtractionService;
use App\Services\Processing\StorageAdapterHelper;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Storage;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * The per-part speech treatment inside a real cut (audio-only plan §12.3, B22): each speech part's
 * choice is made before the encode, and the model's choice feeds the denoised part into it.
 */
class SpeechTreatmentInCutTest extends TestCase
{
    use RefreshDatabase;

    private const array SERMON = ['start_time' => 2.0, 'end_time' => 58.0];

    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Config::set('media-processing.ffmpeg.ffmpeg_path', '/usr/bin/ffmpeg');
        Config::set('media-processing.ffmpeg.ffprobe_path', '/usr/bin/ffprobe');
        Config::set('media-processing.storage.temp_disk', 'local');
        Config::set('media-processing.service_structure.transcription_service', 'mock');
        $this->directory = sys_get_temp_dir().'/speech-in-cut-'.uniqid();
        mkdir($this->directory);

        $this->app->instance(ServiceTranscriptionInterface::class, new class implements ServiceTranscriptionInterface
        {
            public function transcribeEdgeWindow(string $audioPath, bool $aligned = false): array
            {
                $process = new Process(['/usr/bin/ffmpeg', '-hide_banner', '-i', $audioPath, '-af', 'volumedetect', '-f', 'null', '-']);
                $process->run();
                preg_match('/max_volume: (-?[\d.]+|-inf) dB/', $process->getErrorOutput(), $match);

                return isset($match[1]) && $match[1] !== '-inf' && (float) $match[1] > -60.0
                    ? array_map(static fn (string $word): array => ['start' => 0.0, 'end' => 0.5, 'word' => $word], explode(' ', 'grace mercy peace from god our father jesus christ lord'))
                    : [];
            }

            public function alignedEdgeWordTiming(): string
            {
                return 'none';
            }

            public function transcribeService(string $audioOrVideoPath, string $processingId, ?string $prompt = null): ChurchServiceTranscript
            {
                throw new \LogicException('not used');
            }
        });
        $this->mock(ServiceTranscriptReader::class, function (MockInterface $reader): void {
            $reader->shouldReceive('tryRead')->andReturn(ChurchServiceTranscript::fromCues(
                array_map(static fn (int $second): array => ['start' => (float) $second, 'end' => $second + 2.0, 'text' => 'words'], range(0, 58, 2)),
                60.0,
                'test',
            ));
        });
    }

    protected function tearDown(): void
    {
        (new Process(['rm', '-rf', $this->directory]))->run();

        parent::tearDown();
    }

    #[Test]
    public function a_speech_part_the_model_keeps_is_cut_from_the_denoised_part_and_reported(): void
    {
        // Levelling off: on this steady tone it lands the loudness 1.3 dB under target, as it does on no real speech tried.
        Config::set('media-processing.speech_treatment.levelling', null);
        // A stand-in that copies, then one that halves: if the cut reads the model's part, its first pass drops 6 dB.
        $this->standIn('cp "$4" "$3/$(basename "$4")"');
        $copied = $this->extractor()->extractMedia($this->recording(), [self::SERMON], AudioProfile::Speech, withPublicAudio: true, withVideo: false, speechRun: $this->speechRun());
        $this->standIn('/usr/bin/ffmpeg -v error -y -i "$4" -af volume=0.5 -c:a pcm_f32le "$3/$(basename "$4")"');
        $media = $this->extractor()->extractMedia($this->recording(), [self::SERMON], AudioProfile::Speech, withPublicAudio: true, withVideo: false, speechRun: $this->speechRun());

        $part = $media->audio['parts'][0];
        $this->assertSame(SpeechTreatmentChooser::MODEL, $part['speech_choice']['choice']);
        $this->assertArrayNotHasKey('model_wav', $part['speech_choice']);
        $this->assertNull($part['denoise']);
        $this->assertEqualsWithDelta(-6.02, $part['measured']['input_i'] - $copied->audio['parts'][0]['measured']['input_i'], 0.3);
        $this->assertSame([], $media->loudnessReviewMisses());
        $this->assertTrue($media->audioCheck['passed']);
        $this->assertSame([], glob(Storage::disk('local')->path('temp').'/speech-treatment-*') ?: []);
    }

    /** Sermon 1120: a reading inside the sermon's own part ran nearly two minutes at 17 dB below the preaching. */
    #[Test]
    public function a_quiet_stretch_inside_a_speech_part_is_levelled_with_the_rest(): void
    {
        $this->standIn('/usr/bin/ffmpeg -v error -y -i "$4" -af "volume=0.14:enable=\'lt(t,28)\'" -c:a pcm_f32le "$3/$(basename "$4")"');
        $gap = function (): float {
            $media = $this->extractor()->extractMedia($this->recording(), [self::SERMON], AudioProfile::Speech, withPublicAudio: true, withVideo: false, speechRun: $this->speechRun());
            $this->assertSame(SpeechTreatmentChooser::MODEL, $media->audio['parts'][0]['speech_choice']['choice']);
            $this->assertTrue($media->audioCheck['passed']);
            $mp3 = Storage::disk('local')->path((string) $media->audioPath);

            return $this->meanVolume($mp3, 42.0, 10.0) - $this->meanVolume($mp3, 5.0, 10.0);
        };

        $levelled = $gap();
        Config::set('media-processing.speech_treatment.levelling', null);
        $unlevelled = $gap();

        // The stand-in is a steady tone, quieter at its peaks than a voice, so the leveller reaches its limit before it is even.
        $this->assertGreaterThan(15.0, $unlevelled);
        $this->assertLessThan($unlevelled - 9.0, $levelled);
    }

    /** Sermon 1377 (run 1377, heard 2026-12-31): "Can we turn in our Bibles now" came out about 30 dB down, between a silent start and a silent pause. */
    #[Test]
    public function a_sentence_between_silences_is_not_turned_down_by_the_levelling(): void
    {
        $this->standIn('cp "$4" "$3/$(basename "$4")"');
        $recording = $this->directory.'/pauses.wav';
        (new Process(['/usr/bin/ffmpeg', '-v', 'error', '-y', '-i', $this->recording(), '-af', "volume=0:enable='lt(t,4)+between(t,8,24)'", $recording]))->mustRun();

        $media = $this->extractor()->extractMedia($recording, [self::SERMON], AudioProfile::Speech, withPublicAudio: true, withVideo: false, speechRun: $this->speechRun());

        $this->assertSame(SpeechTreatmentChooser::MODEL, $media->audio['parts'][0]['speech_choice']['choice']);
        $mp3 = Storage::disk('local')->path((string) $media->audioPath);
        $this->assertGreaterThan($this->meanVolume($mp3, 40.0, 10.0) - 6.0, $this->meanVolume($mp3, 3.0, 2.0));
    }

    #[Test]
    public function a_model_that_loses_the_words_leaves_today_s_tier_in_the_cut(): void
    {
        $this->standIn('/usr/bin/ffmpeg -v error -y -i "$4" -af volume=0 -c:a pcm_f32le "$3/$(basename "$4")"');

        $media = $this->extractor()->extractMedia($this->recording(), [self::SERMON], AudioProfile::Speech, withPublicAudio: true, withVideo: false, speechRun: $this->speechRun());

        $part = $media->audio['parts'][0];
        $this->assertSame(SpeechTreatmentChooser::TODAY, $part['speech_choice']['choice']);
        $this->assertSame('nr=10:nf=-25', $part['denoise']);
        $this->assertTrue($media->audioCheck['passed']);
    }

    /** Review finding 6: whatever treatment is chosen, the original part's pause margin is measured, so K13's hold survives. */
    #[Test]
    public function a_chosen_part_reports_the_pause_margin_of_its_original_sound(): void
    {
        $this->standIn('cp "$4" "$3/$(basename "$4")"');
        $model = $this->extractor()->extractMedia($this->recording(), [self::SERMON], AudioProfile::Speech, withPublicAudio: true, withVideo: false, speechRun: $this->speechRun());
        $this->standIn('/usr/bin/ffmpeg -v error -y -i "$4" -af volume=0 -c:a pcm_f32le "$3/$(basename "$4")"');
        $today = $this->extractor()->extractMedia($this->recording(), [self::SERMON], AudioProfile::Speech, withPublicAudio: true, withVideo: false, speechRun: $this->speechRun());

        $this->assertSame(SpeechTreatmentChooser::MODEL, $model->audio['parts'][0]['speech_choice']['choice']);
        $this->assertNotNull($model->audio['parts'][0]['pause_relative'], 'the model-chosen part has no pause margin');
        $this->assertSame(SpeechTreatmentChooser::TODAY, $today->audio['parts'][0]['speech_choice']['choice']);
        $this->assertNotNull($today->audio['parts'][0]['pause_relative']);
    }

    #[Test]
    public function a_transcript_that_cannot_be_read_is_recorded_apart_from_a_part_with_little_to_say(): void
    {
        $this->mock(ServiceTranscriptReader::class, function (MockInterface $reader): void {
            $reader->shouldReceive('tryRead')->andReturn(null);
        });

        $media = $this->extractor()->extractMedia($this->recording(), [self::SERMON], AudioProfile::Speech, withPublicAudio: true, withVideo: false, speechRun: $this->speechRun());

        $choice = $media->audio['parts'][0]['speech_choice'];
        $this->assertFalse($choice['transcript_readable']);
        $this->assertFalse($choice['checked']);
        $this->assertNotSame(SpeechTreatmentChooser::MODEL, $choice['choice']);
    }

    #[Test]
    public function a_missing_denoiser_fails_the_cut_rather_than_publishing_a_fallback(): void
    {
        Config::set('media-processing.speech_treatment.deep_filter.binary', $this->directory.'/absent');

        $this->expectException(DenoiserUnavailableException::class);

        $this->extractor()->extractMedia($this->recording(), [self::SERMON], AudioProfile::Speech, withPublicAudio: true, withVideo: false, speechRun: $this->speechRun());
    }

    #[Test]
    public function an_operators_denoise_off_stops_the_chooser_running_the_model(): void
    {
        // The model would run (and here fail loudly) if the chooser were consulted at all.
        Config::set('media-processing.speech_treatment.deep_filter.binary', $this->directory.'/absent');

        $media = $this->extractor()->extractMedia(
            $this->recording(), [self::SERMON], AudioProfile::Speech,
            treatmentOverrides: ['denoise' => 'off'], withPublicAudio: true, withVideo: false, speechRun: $this->speechRun(),
        );

        $part = $media->audio['parts'][0];
        $this->assertArrayNotHasKey('speech_choice', $part);
        $this->assertNull($part['denoise']);
    }

    #[Test]
    public function an_operators_fixed_denoise_replaces_the_choice_too(): void
    {
        Config::set('media-processing.speech_treatment.deep_filter.binary', $this->directory.'/absent');

        $media = $this->extractor()->extractMedia(
            $this->recording(), [self::SERMON], AudioProfile::Speech,
            treatmentOverrides: ['denoise' => 'nr=12:nf=-50'], withPublicAudio: true, withVideo: false, speechRun: $this->speechRun(),
        );

        $part = $media->audio['parts'][0];
        $this->assertArrayNotHasKey('speech_choice', $part);
        $this->assertSame('nr=12:nf=-50', $part['denoise']);
    }

    #[Test]
    public function a_cut_without_a_run_and_a_music_cut_are_treated_as_before(): void
    {
        Config::set('media-processing.speech_treatment.deep_filter.binary', $this->directory.'/absent');

        $speech = $this->extractor()->extractMedia($this->recording(), [self::SERMON], AudioProfile::Speech, withPublicAudio: true, withVideo: false);
        $music = $this->extractor()->extractMedia($this->recording(), [self::SERMON], AudioProfile::Music, withPublicAudio: true, withVideo: false, speechRun: $this->speechRun());

        $this->assertArrayNotHasKey('speech_choice', $speech->audio['parts'][0]);
        $this->assertArrayNotHasKey('speech_choice', $music->audio['parts'][0]);
    }

    private function extractor(): VideoExtractionService
    {
        return new VideoExtractionService(app(AudioCompressionService::class), app(StorageAdapterHelper::class));
    }

    private function speechRun(): MediaProcessingLog
    {
        return MediaProcessingLog::factory()->livestream()->create();
    }

    /** A minute of continuous "speech" over room noise. */
    private function recording(): string
    {
        $path = $this->directory.'/service.wav';

        if (! is_file($path)) {
            (new Process(['/usr/bin/ffmpeg', '-v', 'error', '-y',
                '-f', 'lavfi', '-i', 'anoisesrc=color=white:amplitude=0.02:sample_rate=48000:duration=60:seed=3',
                '-f', 'lavfi', '-i', "aevalsrc='0.2*(0.55+0.45*sin(2*PI*3.3*t))*(sin(2*PI*220*t)+0.5*sin(2*PI*660*t))':s=48000:d=60",
                '-filter_complex', '[0:a][1:a]amix=inputs=2:normalize=0', $path]))->mustRun();
        }

        return $path;
    }

    private function meanVolume(string $path, float $start, float $length): float
    {
        $process = new Process(['/usr/bin/ffmpeg', '-hide_banner', '-ss', (string) $start, '-t', (string) $length, '-i', $path, '-af', 'volumedetect', '-f', 'null', '-']);
        $process->mustRun();
        preg_match('/mean_volume: (-?[\d.]+) dB/', $process->getErrorOutput(), $match);

        return (float) ($match[1] ?? -999.0);
    }

    private function standIn(string $body): void
    {
        $binary = $this->directory.'/deep-filter';
        file_put_contents($binary, "#!/bin/sh\n{$body}\n");
        chmod($binary, 0755);
        Config::set('media-processing.speech_treatment.deep_filter.binary', $binary);
    }
}
