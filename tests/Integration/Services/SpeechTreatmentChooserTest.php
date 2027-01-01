<?php

declare(strict_types=1);

namespace Tests\Integration\Services;

use App\Contracts\ServiceTranscriptionInterface;
use App\Data\ChurchServiceTranscript;
use App\Models\MediaProcessingLog;
use App\Services\Media\Audio\DeepFilterDenoiser;
use App\Services\Media\Audio\MainsHumScan;
use App\Services\Media\Audio\SpeechTreatmentChooser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Storage;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * The transcriber stand-in "hears" a sentence in any window with sound and nothing in a silent one,
 * so a treatment that silences speech loses every word, as 1066's model version did.
 */
class SpeechTreatmentChooserTest extends TestCase
{
    use RefreshDatabase;

    private string $directory;

    private int $decodes = 0;

    /** Seconds: a window shorter than this is heard as a pause, whatever its sound. */
    public float $wordlessBelow = 0.0;

    protected function setUp(): void
    {
        parent::setUp();

        Config::set('media-processing.ffmpeg.ffmpeg_path', '/usr/bin/ffmpeg');
        Config::set('media-processing.service_structure.transcription_service', 'mock');
        Storage::fake(config('media-processing.storage.service_artifact_disk', 'local'));
        Storage::fake('local');
        $this->directory = sys_get_temp_dir().'/speech-choice-'.uniqid();
        mkdir($this->directory);

        $test = $this;
        $this->app->instance(ServiceTranscriptionInterface::class, new class($test) implements ServiceTranscriptionInterface
        {
            public function __construct(private readonly SpeechTreatmentChooserTest $test) {}

            public function transcribeEdgeWindow(string $audioPath, bool $aligned = false): array
            {
                $this->test->countDecode();
                $process = new Process(['/usr/bin/ffmpeg', '-hide_banner', '-i', $audioPath, '-af', 'volumedetect', '-f', 'null', '-']);
                $process->run();
                preg_match('/max_volume: (-?[\d.]+|-inf) dB/', $process->getErrorOutput(), $match);
                preg_match('/Duration: 00:00:([\d.]+)/', $process->getErrorOutput(), $length);
                $loud = isset($match[1]) && $match[1] !== '-inf' && (float) $match[1] > -60.0 && (float) ($length[1] ?? 0) >= $this->test->wordlessBelow;

                return $loud ? array_map(
                    static fn (string $word, int $index): array => ['start' => (float) $index, 'end' => $index + 0.5, 'word' => $word],
                    $words = explode(' ', 'the lord is my shepherd I shall not want he makes me lie down in green pastures'),
                    array_keys($words),
                ) : [];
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
    }

    protected function tearDown(): void
    {
        (new Process(['rm', '-rf', $this->directory]))->run();

        parent::tearDown();
    }

    public function countDecode(): void
    {
        $this->decodes++;
    }

    #[Test]
    public function the_model_is_kept_when_it_keeps_the_words(): void
    {
        $this->standIn('cp "$4" "$3/$(basename "$4")"');

        $choice = $this->choose($this->speech(), 60.0);

        $this->assertSame(SpeechTreatmentChooser::MODEL, $choice['choice']);
        $this->assertFileExists((string) $choice['model_wav']);
        $this->assertSame(1.0, $choice['scores']['model']);
        $this->assertSame(hash_file('sha256', $this->directory.'/deep-filter'), $choice['denoiser_sha256']);
        $this->assertSame([], $choice['notches']);
        $this->assertCount(5, $choice['windows']);
        $this->assertFalse($choice['short_of_windows']);
    }

    #[Test]
    public function a_model_that_silences_the_voice_falls_back_to_today_s_tier(): void
    {
        $this->standIn('/usr/bin/ffmpeg -v error -y -i "$4" -af volume=0 -c:a pcm_f32le "$3/$(basename "$4")"');

        $choice = $this->choose($this->speech(), 60.0);

        $this->assertSame(0.0, $choice['scores']['model']);
        $this->assertSame(SpeechTreatmentChooser::TODAY, $choice['choice']);
        $this->assertSame('nr=10:nf=-25', $choice['afftdn']);
        $this->assertNull($choice['model_wav']);
    }

    /** Signs and sacraments (run 1168) passed on its six windows with 3½ minutes of speech wiped out. */
    #[Test]
    public function a_stretch_whose_words_the_model_silences_gets_its_own_sound_back(): void
    {
        $this->standIn($this->silencing('between(t,21,31)'));

        $choice = $this->choose($this->speech(), 60.0);

        $this->assertSame(SpeechTreatmentChooser::MODEL, $choice['choice']);
        $this->assertCount(1, $choice['silenced']);
        $this->assertTrue($choice['silenced'][0]['put_back']);
        $this->assertSame(0.0, $choice['silenced'][0]['kept']);
        $this->assertEqualsWithDelta(21.0, $choice['silenced'][0]['start'], 0.6);
        $this->assertEqualsWithDelta(31.0, $choice['silenced'][0]['end'], 0.6);
        $this->assertGreaterThan(-30.0, $this->meanVolume((string) $choice['model_wav'], 22.0, 8.0));
        $this->assertSame(
            app(DeepFilterDenoiser::class)->sampleCount($this->speech()),
            app(DeepFilterDenoiser::class)->sampleCount((string) $choice['model_wav']),
        );
    }

    #[Test]
    public function a_pause_the_model_silences_stays_silent(): void
    {
        $this->wordlessBelow = 10.9;
        $this->standIn($this->silencing('between(t,21,29)'));

        $choice = $this->choose($this->speech(), 60.0);

        $this->assertSame(SpeechTreatmentChooser::MODEL, $choice['choice']);
        $this->assertCount(1, $choice['silenced']);
        $this->assertFalse($choice['silenced'][0]['put_back']);
        $this->assertNull($choice['silenced'][0]['kept']);
        $this->assertLessThan(-80.0, $this->meanVolume((string) $choice['model_wav'], 22.0, 6.0));
    }

    #[Test]
    public function every_silenced_stretch_is_put_back_and_the_sound_between_them_stays_the_model_s(): void
    {
        $this->standIn($this->silencing('between(t,10,18)+between(t,40,48)', 'volume=0.5,'));

        $choice = $this->choose($this->speech(), 60.0);

        $this->assertSame([true, true], array_column($choice['silenced'], 'put_back'));
        // The model halves the level; the sound put back has today's gentle filter, which takes less than that.
        $between = $this->meanVolume((string) $choice['model_wav'], 25.0, 8.0);
        $this->assertGreaterThan($between + 2.0, $this->meanVolume((string) $choice['model_wav'], 11.0, 6.0));
        $this->assertGreaterThan($between + 2.0, $this->meanVolume((string) $choice['model_wav'], 41.0, 6.0));
    }

    #[Test]
    public function with_no_tier_for_its_pauses_a_silenced_part_is_published_untreated(): void
    {
        $this->standIn('/usr/bin/ffmpeg -v error -y -i "$4" -af volume=0 -c:a pcm_f32le "$3/$(basename "$4")"');

        // Speech in bursts with digital silence between: gated audio, which no afftdn tier treats.
        $gated = $this->directory.'/gated.wav';
        (new Process(['/usr/bin/ffmpeg', '-v', 'error', '-y', '-f', 'lavfi', '-i', 'anoisesrc=color=pink:amplitude=0.3:sample_rate=48000:duration=60:seed=5',
            '-af', "volume='if(lt(mod(t,2),1.4),1,0)':eval=frame", $gated]))->mustRun();

        $choice = $this->choose($gated, 60.0);

        $this->assertSame(SpeechTreatmentChooser::UNTREATED, $choice['choice']);
        $this->assertNull($choice['afftdn']);
    }

    #[Test]
    public function a_part_with_nothing_to_check_keeps_today_s_tier_and_never_runs_the_model(): void
    {
        Config::set('media-processing.speech_treatment.deep_filter.binary', $this->directory.'/absent');
        $work = $this->directory.'/unchecked';
        mkdir($work);

        $choice = app(SpeechTreatmentChooser::class)->choose(MediaProcessingLog::factory()->livestream()->create(), $this->speech(), 0.0, 60.0, [], $work);

        $this->assertSame(SpeechTreatmentChooser::TODAY, $choice['choice']);
        $this->assertFalse($choice['checked']);
        $this->assertSame(['model' => null, 'today' => null], $choice['scores']);
        $this->assertSame(0, $this->decodes);
    }

    /** Review finding 12a: §12.3 found one-window subsets admitting three inaudible versions. */
    #[Test]
    public function one_usable_window_is_not_enough_to_run_the_model(): void
    {
        Config::set('media-processing.speech_treatment.deep_filter.binary', $this->directory.'/absent');
        $work = $this->directory.'/one-window';
        mkdir($work);

        $choice = app(SpeechTreatmentChooser::class)->choose(
            MediaProcessingLog::factory()->livestream()->create(), $this->speech(), 0.0, 60.0,
            [['start' => 0.0, 'end' => 2.0, 'text' => 'words']], $work,
        );

        $this->assertNotSame(SpeechTreatmentChooser::MODEL, $choice['choice']);
        $this->assertFalse($choice['checked']);
        $this->assertSame(1, $choice['references']);
        $this->assertTrue($choice['short_of_references']);
        $this->assertSame(2, $choice['thresholds']['min_references']);
    }

    #[Test]
    public function the_report_says_whether_the_transcript_could_be_read_and_how_many_windows_were_judged(): void
    {
        $this->standIn('cp "$4" "$3/$(basename "$4")"');
        $work = $this->directory.'/unreadable';
        mkdir($work);
        $cues = array_map(static fn (int $second): array => ['start' => (float) $second, 'end' => $second + 2.0, 'text' => 'words'], range(0, 58, 2));
        $log = MediaProcessingLog::factory()->livestream()->create();

        $read = app(SpeechTreatmentChooser::class)->choose($log, $this->speech(), 0.0, 60.0, $cues, $work);
        $this->assertTrue($read['transcript_readable']);
        $this->assertSame(5, $read['references']);
        $this->assertFalse($read['short_of_references']);

        mkdir($work.'/2');
        $unread = app(SpeechTreatmentChooser::class)->choose($log, $this->speech(), 0.0, 60.0, [], $work.'/2', transcriptReadable: false);
        $this->assertFalse($unread['transcript_readable']);
        $this->assertFalse($unread['checked']);
    }

    #[Test]
    public function hum_left_after_its_notch_is_reported_and_does_not_hold_the_part(): void
    {
        $this->standIn('cp "$4" "$3/$(basename "$4")"');
        $this->mock(MainsHumScan::class, function (MockInterface $scan): void {
            $scan->shouldReceive('scan')->andReturn(['harmonics' => [
                ['nominal_hz' => 50.0, 'found_hz' => 50.8, 'prominence_db' => 34.0],
            ], 'segments' => 1, 'seconds' => 60.0]);
        });

        $choice = $this->choose($this->speech(), 60.0);

        $this->assertSame(['bandreject=f=50.80:width_type=q:w=30'], $choice['notches']);
        $this->assertSame(34.0, $choice['hum_after_notch']['harmonics'][0]['prominence_db']);
        $this->assertSame(SpeechTreatmentChooser::MODEL, $choice['choice']);
    }

    #[Test]
    public function a_re_cut_reads_its_banked_window_transcripts_instead_of_decoding_again(): void
    {
        $this->standIn('cp "$4" "$3/$(basename "$4")"');
        $log = MediaProcessingLog::factory()->livestream()->create();
        $speech = $this->speech();

        $this->choose($speech, 60.0, $log);
        $first = $this->decodes;
        $this->choose($speech, 60.0, $log);

        $this->assertSame(10, $first);
        $this->assertSame($first, $this->decodes);
    }

    #[Test]
    public function the_content_word_line_is_0_76_by_configuration_and_by_default(): void
    {
        $chooser = app(SpeechTreatmentChooser::class);

        $this->assertSame(0.76, $chooser->thresholds()['min_content_words_kept']);

        Config::set('media-processing.speech_treatment.selection', []);

        $this->assertSame(0.76, $chooser->thresholds()['min_content_words_kept']);
    }

    #[Test]
    public function windows_start_on_cues_lie_inside_the_part_and_spread_across_it(): void
    {
        $chooser = app(SpeechTreatmentChooser::class);
        $thresholds = ['window_seconds' => 11.0, 'max_windows' => 6, 'min_windows' => 4];
        $cues = array_map(static fn (int $second): array => ['start' => 100.0 + $second, 'end' => 101.0 + $second, 'text' => 'words'], range(0, 299, 3));

        $windows = $chooser->windows($cues, 100.0, 300.0, $thresholds);
        $this->assertCount(6, $windows);
        $this->assertSame(0.0, $windows[0]['start']);
        $this->assertLessThanOrEqual(300.0, end($windows)['end']);

        $short = $chooser->windows(array_slice($cues, 0, 8), 100.0, 300.0, $thresholds);
        $this->assertCount(2, $short);
        $this->assertSame([], $chooser->windows([], 100.0, 300.0, $thresholds));
    }

    /**
     * @return array<string, mixed>
     */
    private function choose(string $input, float $duration, ?MediaProcessingLog $log = null): array
    {
        $work = $this->directory.'/work-'.uniqid();
        mkdir($work);
        $cues = array_map(static fn (int $second): array => ['start' => (float) $second, 'end' => $second + 2.0, 'text' => 'words'], range(0, 58, 2));

        return app(SpeechTreatmentChooser::class)->choose($log ?? MediaProcessingLog::factory()->livestream()->create(), $input, 0.0, $duration, $cues, $work);
    }

    /** Continuous "speech" (a tone over room noise): its pauses sit close to its loudness. */
    private function speech(): string
    {
        $path = $this->directory.'/speech.wav';

        if (! is_file($path)) {
            (new Process(['/usr/bin/ffmpeg', '-v', 'error', '-y',
                '-f', 'lavfi', '-i', 'anoisesrc=color=white:amplitude=0.05:sample_rate=48000:duration=60:seed=3',
                '-f', 'lavfi', '-i', 'sine=frequency=220:sample_rate=48000:duration=60',
                '-filter_complex', '[1:a]volume=0.3[s];[0:a][s]amix=inputs=2:normalize=0', $path]))->mustRun();
        }

        return $path;
    }

    private function silencing(string $when, string $first = ''): string
    {
        return <<<SH
            /usr/bin/ffmpeg -v error -y -i "\$4" -af "{$first}volume=0:enable='{$when}'" -c:a pcm_f32le "\$3/\$(basename "\$4")"
            SH;
    }

    private function meanVolume(string $path, float $start, float $length): float
    {
        $process = new Process(['/usr/bin/ffmpeg', '-hide_banner', '-ss', (string) $start, '-t', (string) $length, '-i', $path, '-af', 'volumedetect', '-f', 'null', '-']);
        $process->mustRun();
        preg_match('/mean_volume: (-?[\d.]+|-inf) dB/', $process->getErrorOutput(), $match);

        return ($match[1] ?? '-inf') === '-inf' ? -999.0 : (float) $match[1];
    }

    private function standIn(string $body): void
    {
        $binary = $this->directory.'/deep-filter';
        file_put_contents($binary, "#!/bin/sh\n{$body}\n");
        chmod($binary, 0755);
        Config::set('media-processing.speech_treatment.deep_filter.binary', $binary);
    }
}
