<?php

declare(strict_types=1);

namespace Tests\Unit\Services;

use App\Enums\AudioProfile;
use App\Exceptions\VideoProcessingException;
use App\Services\Media\Audio\AudioCompressionService;
use App\Services\Media\Audio\AudioTreatmentSettings;
use App\Services\Media\Audio\PartLoudness;
use App\Services\Media\Audio\SectionAudioTreatment;
use App\Services\Media\Video\VideoExtractionService;
use App\Services\Processing\StorageAdapterHelper;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * Real FFmpeg cuts of a recording shaped like canary 14's 1292: a reading recorded
 * about 20 LU quieter than the sermon it is joined to (VIDEO-BOUNDARY-CONSISTENCY §6.3).
 */
class SectionAudioTreatmentTest extends TestCase
{
    /** Quiet "reading" 0–15 s with a knock at 7 s, louder "sermon" 15–40 s, digital silence 40–46 s. */
    private const array READING = ['start_time' => 0.5, 'end_time' => 14.5];

    private const array SERMON = ['start_time' => 16.0, 'end_time' => 39.0];

    private const array SILENCE = ['start_time' => 40.5, 'end_time' => 45.5];

    private VideoExtractionService $service;

    private string $sourceDirectory;

    protected function setUp(): void
    {
        parent::setUp();

        if (! is_executable('/usr/bin/ffmpeg') || ! is_executable('/usr/bin/ffprobe')) {
            $this->markTestSkipped('ffmpeg and ffprobe are required to measure real cuts.');
        }

        Storage::fake('local');

        Config::set('media-processing.ffmpeg.ffmpeg_path', '/usr/bin/ffmpeg');
        Config::set('media-processing.ffmpeg.ffprobe_path', '/usr/bin/ffprobe');
        Config::set('media-processing.storage.temp_disk', 'local');
        Config::set('media-processing.video_extraction.reencode_preset', 'ultrafast');

        $this->sourceDirectory = storage_path('framework/testing/audio-treatment-sources');
        if (! is_dir($this->sourceDirectory)) {
            mkdir($this->sourceDirectory, 0755, true);
        }

        $this->service = new VideoExtractionService(app(AudioCompressionService::class), app(StorageAdapterHelper::class));
    }

    #[Test]
    public function a_quiet_reading_and_a_louder_sermon_are_each_brought_to_the_target(): void
    {
        $source = $this->recording();
        $this->assertGreaterThan(15.0, $this->integrated($source, 16.0, 23.0) - $this->integrated($source, 0.5, 14.0), 'The fixture must reproduce a 1292-sized spread.');

        $media = $this->service->extractMedia($source, [self::READING, self::SERMON], AudioProfile::Speech, withPublicAudio: true);

        $this->assertSame(['codec' => 'aac', 'sample_rate' => 48000, 'bitrate' => 128000, 'aac_pns' => false], $media->audio['video_encoding']);
        $video = Storage::disk('local')->path($media->videoPath);

        $this->assertEqualsWithDelta(-16.0, $this->integrated($video, 0.0, 14.0), 1.0);
        $this->assertEqualsWithDelta(-16.0, $this->integrated($video, 14.0, 23.0), 1.0);
        $this->assertSame(0, $media->untreatedParts());
        $this->assertSame(['dynamic', 'linear'], array_column($media->audio['parts'], 'mode'), 'The reading needs more gain than its peaks allow linearly.');
        $this->assertSame(array_column($media->audio['parts'], 'expected_mode'), array_column($media->audio['parts'], 'mode'));
    }

    /**
     * Amended D1 plays a short silent gap through: the reading runs on to where the sermon starts.
     * Kept as two parts that meet, each is still brought to the target (Codex review, 2026-10-13).
     */
    #[Test]
    public function parts_that_meet_are_each_treated_and_play_straight_through(): void
    {
        $media = $this->service->extractMedia($this->recording(), [['start_time' => 0.5, 'end_time' => 15.0], ['start_time' => 15.0, 'end_time' => 39.0]], AudioProfile::Speech);
        $video = Storage::disk('local')->path($media->videoPath);

        $this->assertEqualsWithDelta(38.5, $this->duration($video), 0.05);
        $this->assertEqualsWithDelta(-16.0, $this->integrated($video, 0.0, 14.0), 1.0);
        $this->assertEqualsWithDelta(-16.0, $this->integrated($video, 15.0, 23.0), 1.0);
    }

    #[Test]
    public function the_public_mp3_is_one_channel_at_listening_quality_and_matches_the_video(): void
    {
        $media = $this->service->extractMedia($this->recording(), [self::READING, self::SERMON], AudioProfile::Speech, withPublicAudio: true);
        $mp3 = Storage::disk('local')->path((string) $media->audioPath);
        $video = Storage::disk('local')->path($media->videoPath);
        $stream = $this->probe($mp3);

        $this->assertSame('mp3', $stream['codec_name']);
        $this->assertSame(1, $stream['channels']);
        $this->assertSame('48000', $stream['sample_rate']);
        $this->assertEqualsWithDelta($this->duration($video), $this->duration($mp3), 0.1);
        // One channel played on two speakers: measured as such, it is as loud as the video.
        $this->assertEqualsWithDelta(-16.0, $this->integrated($mp3, 0.0, 14.0, dualMono: true), 1.0);
        $this->assertEqualsWithDelta(-16.0, $this->integrated($mp3, 14.0, 23.0, dualMono: true), 1.0);
        $this->assertNotNull($media->audio['parts'][0]['public_audio']);
    }

    #[Test]
    public function treatments_that_change_the_level_are_inside_the_measurement(): void
    {
        // dynaudnorm raises the quiet stretches: normalising with statistics taken before it
        // (what the transcription chain does) overshoots. Measuring after it lands on target.
        Config::set('media-processing.audio_treatment.speech.dynamics', 'dynaudnorm=f=200:g=11:m=10');
        Config::set('media-processing.audio_treatment.speech.denoise', 'nr=10:nf=-50:tn=1');
        Config::set('media-processing.audio_treatment.speech.high_pass_hz', 80);

        $media = $this->service->extractMedia($this->recording(), [self::READING, self::SERMON], AudioProfile::Speech);
        $video = Storage::disk('local')->path($media->videoPath);

        $this->assertEqualsWithDelta(-16.0, $this->integrated($video, 0.0, 14.0), 1.0);
        $this->assertEqualsWithDelta(-16.0, $this->integrated($video, 14.0, 23.0), 1.0);
        $reading = $media->audio['parts'][0];
        $this->assertNotNull($reading['raw']);
        $this->assertEqualsWithDelta(AudioTreatmentSettings::WORKING_LUFS - $reading['raw']['input_i'], $reading['working_gain_db'], 0.01);
        $this->assertGreaterThan(15.0, $reading['working_gain_db']);
    }

    #[Test]
    public function a_silent_part_is_left_as_recorded_and_reported_not_raised(): void
    {
        $media = $this->service->extractMedia($this->recording(), [self::SERMON, self::SILENCE], AudioProfile::Speech);
        $video = Storage::disk('local')->path($media->videoPath);

        $this->assertSame(PartLoudness::Silent, $media->audio['parts'][1]['untreated_reason']);
        $this->assertNull($media->audio['parts'][1]['measured']);
        $this->assertNull($media->audio['parts'][1]['video']);
        $this->assertSame(1, $media->untreatedParts());
        $this->assertEqualsWithDelta(-16.0, $this->integrated($video, 0.0, 23.0), 1.0);
        $this->assertLessThan(-80.0, $this->rms($video, 23.5, 4.0));
    }

    #[Test]
    public function a_part_too_short_to_measure_is_left_as_recorded_and_reported(): void
    {
        $media = $this->service->extractMedia($this->recording(), [['start_time' => 5.0, 'end_time' => 7.0], self::SERMON], AudioProfile::Speech);

        $this->assertSame(PartLoudness::TooShort, $media->audio['parts'][0]['untreated_reason']);
        $this->assertNotNull($media->audio['parts'][1]['measured']);
    }

    #[Test]
    public function a_part_needing_more_gain_than_allowed_is_left_as_recorded(): void
    {
        Config::set('media-processing.audio_treatment.speech.max_gain_db', 20.0);

        $media = $this->service->extractMedia($this->recording(), [self::READING, self::SERMON], AudioProfile::Speech);

        $this->assertSame(PartLoudness::TooQuiet, $media->audio['parts'][0]['untreated_reason']);
        $this->assertNull($media->audio['parts'][1]['untreated_reason']);
    }

    #[Test]
    #[TestWith([true])]
    #[TestWith([false])]
    public function music_peak_overshoot_is_re_encoded_once_and_judged_on_the_new_file(bool $passes): void
    {
        $meter = $this->getMockBuilder(SectionAudioTreatment::class)->onlyMethods(['verify'])->getMock();
        $miss = [['integrated' => -16.0, 'true_peak' => 0.1, 'misses' => ['true peak 0.1 dBTP, limit -0.5']]];
        $ok = [['integrated' => -16.8, 'true_peak' => -0.7, 'misses' => []]];
        $meter->expects($this->exactly(2))->method('verify')->willReturn($miss, $passes ? $ok : $miss);
        $this->app->instance(SectionAudioTreatment::class, $meter);
        $media = app(VideoExtractionService::class)->extractMedia($this->recording(), [self::SERMON], AudioProfile::Music);

        $this->assertSame(-0.8, $media->audio['video_encoding']['peak_retry_gain_db']);
        $this->assertSame($passes, $media->loudnessMisses() === []);
        $this->assertEqualsWithDelta(-16.8, $this->integrated(Storage::disk('local')->path($media->videoPath), 0.0, 23.0), 0.4);
    }

    #[Test]
    public function music_keeps_its_two_channels_and_its_fade_survives_normalisation(): void
    {
        $media = $this->service->extractMedia($this->recording(), [['start_time' => 16.0, 'end_time' => 36.0]], AudioProfile::Music, audioFadeOut: 3.0);
        $video = Storage::disk('local')->path($media->videoPath);

        $this->assertEqualsWithDelta(-16.0, $this->integrated($video, 0.0, 16.0), 1.5);
        $this->assertGreaterThan(-60.0, $this->rms($video, 2.0, 10.0, 'pan=mono|c0=0.5*c0-0.5*c1'), 'The channels must stay different.');
        $this->assertLessThan($this->rms($video, 12.0, 4.0) - 15.0, $this->rms($video, 19.6, 0.3), 'The fade must still close the song.');
        $this->assertSame(2, $this->probe($video)['channels']);
    }

    /**
     * E29: a song whose outro runs under talking plays its separated instrument track from the last
     * sung word. Here the "instruments" are a 1 kHz tone, 44.1 kHz stereo FLAC from source second 24;
     * the recording's own tones (220 and 330 Hz) must give way to it 12 s into the song, and only there.
     */
    #[Test]
    public function a_song_gives_way_to_its_separated_instruments_from_the_last_sung_word(): void
    {
        $instruments = "{$this->sourceDirectory}/instruments-1k.flac";
        (new Process(['/usr/bin/ffmpeg', '-v', 'error', '-y', '-f', 'lavfi', '-i', 'sine=frequency=1000:sample_rate=44100:duration=16',
            '-ac', '2', '-c:a', 'flac', $instruments]))->mustRun();

        $media = $this->service->extractMedia($this->recording(), [['start_time' => 16.0, 'end_time' => 36.0]], AudioProfile::Music,
            voiceRemoval: ['from' => 28.0, 'instruments_path' => $instruments, 'instruments_start' => 24.0]);
        $video = Storage::disk('local')->path($media->videoPath);
        $recorded = 'pan=mono|c0=c0,bandpass=f=220:width_type=h:w=40';
        $separated = 'pan=mono|c0=c0,bandpass=f=1000:width_type=h:w=40';

        $this->assertGreaterThan($this->rms($video, 4.0, 7.0, $separated) + 20.0, $this->rms($video, 4.0, 7.0, $recorded), 'Before the last sung word the recording plays.');
        $this->assertGreaterThan($this->rms($video, 13.0, 6.0, $recorded) + 20.0, $this->rms($video, 13.0, 6.0, $separated), 'After it, the instruments do.');
        $this->assertEqualsWithDelta(20.0, $this->duration($video), 0.1);
    }

    /**
     * 973's Matroska source lost 0.116 s of audio samples 0.4 s into a talk. Treatment rebuilt
     * the timestamps from the samples, closing the hole and pulling the rest of the talk 0.12 s
     * ahead of its picture: the timing check refused the cut. The hole is kept as silence.
     */
    #[Test]
    public function a_hole_in_the_source_audio_stays_a_silence_of_its_length(): void
    {
        $media = $this->service->extractMedia($this->recordingWithAudioHole(), [['start_time' => 4.6, 'end_time' => 20.0]], AudioProfile::Speech);

        $this->assertEqualsWithDelta(15.4, $this->duration(Storage::disk('local')->path($media->videoPath)), 0.05);
    }

    #[Test]
    public function an_untreated_cut_leaves_the_sound_as_recorded(): void
    {
        $media = $this->service->extractMedia($this->recording(), [self::READING, self::SERMON], null);
        $video = Storage::disk('local')->path($media->videoPath);

        $this->assertNull($media->audio);
        $this->assertGreaterThan(15.0, $this->integrated($video, 14.0, 23.0) - $this->integrated($video, 0.0, 14.0));
    }

    #[Test]
    public function verification_names_each_target_a_part_missed(): void
    {
        $settings = AudioTreatmentSettings::for(AudioProfile::Speech);
        $untouched = $this->service->extractMedia($this->recording(), [self::READING, self::SERMON], null);
        $claimed = [
            new PartLoudness(14.0, ['input_i' => -47.0, 'input_tp' => -30.0, 'input_lra' => 3.0, 'input_thresh' => -57.0, 'target_offset' => 0.0]),
            new PartLoudness(23.0, ['input_i' => -27.0, 'input_tp' => -10.0, 'input_lra' => 3.0, 'input_thresh' => -37.0, 'target_offset' => 0.0]),
        ];

        $results = app(SectionAudioTreatment::class)->verify(Storage::disk('local')->path($untouched->videoPath), $claimed, $settings);

        $this->assertMatchesRegularExpression('/^integrated -\d+(\.\d)? LUFS, target -16\.0 ±1\.0$/', $results[0]['misses'][0]);
        $this->assertLessThan(-30.0, $results[0]['integrated'], 'The measurement is kept for the reviewer.');
    }

    /**
     * A lossy encode overshoots its input at a transient: canary 15 preflight measured +2.3 dB at 48 kbps
     * (run 1250 part 2: video −1.1, MP3 +0.3 dBTP). A file that is lossy by design is checked against its own
     * ceiling; the video's stays at the treatment ceiling plus its tolerance.
     */
    #[Test]
    #[DataProvider('truePeaks')]
    public function a_lossy_file_is_checked_against_its_own_peak_ceiling(float $peak, bool $lossy, bool $missed): void
    {
        $settings = AudioTreatmentSettings::for(AudioProfile::Speech);
        $path = "{$this->sourceDirectory}/peak-{$peak}.wav";
        $process = new Process(['/usr/bin/ffmpeg', '-hide_banner', '-loglevel', 'error', '-y', '-f', 'lavfi', '-i', 'sine=frequency=440:duration=6',
            // lavfi's sine peaks at 0.125 (−18.06 dBFS); float samples can exceed full scale.
            '-af', sprintf('volume=%FdB', $peak + 18.0618), '-c:a', 'pcm_f32le', $path]);
        $process->mustRun();
        $part = new PartLoudness(6.0, ['input_i' => -20.0, 'input_tp' => -5.0, 'input_lra' => 3.0, 'input_thresh' => -30.0, 'target_offset' => 0.0]);

        $result = app(SectionAudioTreatment::class)->verify($path, [$part], $settings, monoFile: true, peakCeiling: $lossy ? 1.0 : null);

        $peakMisses = array_values(array_filter($result[0]['misses'], static fn (string $miss): bool => str_starts_with($miss, 'true peak')));
        $this->assertSame($missed, $peakMisses !== [], json_encode($result[0]));
    }

    /** @return array<string, array{float, bool, bool}> */
    public static function truePeaks(): array
    {
        return [
            'video at −0.2 dBTP misses the −0.5 limit' => [-0.2, false, true],
            'video at −0.8 dBTP is inside it' => [-0.8, false, false],
            'MP3 at +0.5 dBTP is inside its +1.0 ceiling' => [0.5, true, false],
            'MP3 at +1.6 dBTP misses it' => [1.6, true, true],
        ];
    }

    /**
     * loudnorm's first pass can read a part differently from the standard meter the verifier uses
     * (canary 15 preflight, song 825: −17.91 against −19.8 LUFS), and its linear mode refuses a gain that
     * puts the peak a hair over the ceiling, then overshoots dynamically. Music is then given the gain the
     * standard meter asks for, when the peak stays inside ceiling + tolerance and the range fits.
     *
     * @param  array{input_i: float, input_tp: float, input_lra: float}  $loudnorm
     */
    #[Test]
    #[DataProvider('plainGainCases')]
    public function music_is_given_a_plain_gain_where_loudnorm_cannot_land(array $loudnorm, float $standardLufs, ?float $expected): void
    {
        $measured = [...$loudnorm, 'input_thresh' => -30.0, 'target_offset' => 0.0];
        $gain = SectionAudioTreatment::plainGain($measured, $standardLufs, AudioTreatmentSettings::for(AudioProfile::Music), 1.0);

        $expected === null ? $this->assertNull($gain) : $this->assertEqualsWithDelta($expected, $gain, 0.01);
    }

    /** @return array<string, array{array<string, float>, float, float|null}> */
    public static function plainGainCases(): array
    {
        return [
            'song 825: meters disagree by 1.9 dB, the standard one needs +3.8 and its peak lands at −1.41' => [['input_i' => -17.91, 'input_tp' => -5.21, 'input_lra' => 15.8], -19.8, 3.8],
            'meters agree and linear is eligible: loudnorm does it' => [['input_i' => -20.0, 'input_tp' => -8.0, 'input_lra' => 6.0], -20.02, null],
            'meters agree, peak a hair over the ceiling: plain gain lands what dynamic would overshoot' => [['input_i' => -20.0, 'input_tp' => -5.2, 'input_lra' => 6.0], -20.0, 4.0],
            'the peak would pass the tolerance: loudnorm limits it' => [['input_i' => -26.0, 'input_tp' => -8.8, 'input_lra' => 19.6], -25.94, null],
            'the range is wider than the profile allows: loudnorm' => [['input_i' => -20.0, 'input_tp' => -9.0, 'input_lra' => 21.0], -21.0, null],
        ];
    }

    #[Test]
    public function verification_refuses_a_file_it_cannot_read(): void
    {
        $settings = AudioTreatmentSettings::for(AudioProfile::Speech);
        $part = new PartLoudness(5.0, ['input_i' => -20.0, 'input_tp' => -5.0, 'input_lra' => 3.0, 'input_thresh' => -30.0, 'target_offset' => 0.0]);
        Storage::disk('local')->put('temp/not-media.mp4', 'not media');

        $this->expectException(VideoProcessingException::class);

        app(SectionAudioTreatment::class)->verify(Storage::disk('local')->path('temp/not-media.mp4'), [$part], $settings);
    }

    #[Test]
    public function a_cut_that_misses_its_target_keeps_its_files_and_reports_the_miss(): void
    {
        // A tolerance nothing can meet: every treated part misses.
        Config::set('media-processing.audio_treatment.loudness_tolerance_lu', -1.0);

        $media = $this->service->extractMedia($this->recording(), [self::READING, self::SERMON], AudioProfile::Speech, withPublicAudio: true);

        Storage::disk('local')->assertExists($media->videoPath);
        Storage::disk('local')->assertExists((string) $media->audioPath);
        $this->assertCount(4, $media->loudnessMisses(), 'Two parts, each in the video and the MP3.');
        $this->assertStringStartsWith('part 1 video integrated', $media->loudnessMisses()[0]);
        $this->assertEqualsWithDelta(-16.0, $media->audio['parts'][1]['video']['integrated'], 1.0);
    }

    #[Test]
    public function a_run_override_changes_the_settings_and_is_reported(): void
    {
        $media = $this->service->extractMedia($this->recording(), [self::SERMON], AudioProfile::Speech, treatmentOverrides: ['hum_hz' => 50, 'target_lufs' => -18.0]);
        $video = Storage::disk('local')->path($media->videoPath);

        $this->assertSame(50.0, $media->audio['settings']['hum_hz']);
        $this->assertEqualsWithDelta(-18.0, $this->integrated($video, 0.0, 23.0), 1.0);
    }

    #[Test]
    public function each_part_is_denoised_as_strongly_as_its_pauses_need(): void
    {
        $source = $this->gatedThenHissy();
        $media = $this->service->extractMedia($source, [['start_time' => 0.0, 'end_time' => 12.0], ['start_time' => 12.0, 'end_time' => 24.0]], AudioProfile::Speech);
        [$gated, $hissy] = $media->audio['parts'];

        $this->assertLessThan(-60.0, $gated['pause_relative']);
        $this->assertNull($gated['denoise'], 'Silence between words has nothing to remove.');
        $this->assertNull($gated['working_gain_db']);
        $this->assertGreaterThan(-30.0, $hissy['pause_relative']);
        $this->assertSame('nr=10:nf=-25', $hissy['denoise']);
        $this->assertNotNull($hissy['working_gain_db']);
        $video = Storage::disk('local')->path($media->videoPath);
        $this->assertEqualsWithDelta(-16.0, $this->integrated($video, 12.0, 12.0), 1.0);
        // The gap at 12.6–12.9 s is hiss alone; relative to the part's loudness it must come out quieter than it went in.
        $hissIn = $this->rms($source, 12.6, 0.3) - $this->integrated($source, 12.0, 12.0);
        $hissOut = $this->rms($video, 12.6, 0.3) - $this->integrated($video, 12.0, 12.0);
        $this->assertLessThan($hissIn - 3.0, $hissOut);
    }

    #[Test]
    public function a_recording_can_turn_denoising_off_or_fix_it(): void
    {
        $source = $this->gatedThenHissy();
        $span = [['start_time' => 12.0, 'end_time' => 24.0]];

        $off = $this->service->extractMedia($source, $span, AudioProfile::Speech, treatmentOverrides: ['denoise' => 'off']);
        $fixed = $this->service->extractMedia($source, $span, AudioProfile::Speech, treatmentOverrides: ['denoise' => 'nr=6:nf=-40']);

        $this->assertNull($off->audio['parts'][0]['denoise']);
        $this->assertNull($off->audio['parts'][0]['pause_relative']);
        $this->assertSame('nr=6:nf=-40', $fixed->audio['parts'][0]['denoise']);
    }

    /** 0–12 s: syllables with digitally silent gaps (a gated source); 12–24 s: the same with hiss in the gaps. */
    private function gatedThenHissy(): string
    {
        $path = "{$this->sourceDirectory}/gated-then-hissy.mkv";

        if (is_file($path)) {
            return $path;
        }

        $partial = $path.'.part-'.getmypid().'.mkv';
        $speech = 'if(lt(mod(t\\,1)\\,0.5)\\,0.2*sin(2*PI*220*t)*(0.6+0.4*sin(2*PI*5*t))\\,0)';
        $hiss = 'if(gte(t\\,12)\\,0.02*(random(0)-0.5)\\,0)';

        (new Process([
            '/usr/bin/ffmpeg', '-v', 'error', '-y',
            '-f', 'lavfi', '-i', 'color=black:size=160x120:rate=25:duration=24',
            '-f', 'lavfi', '-i', "aevalsrc={$speech}+{$hiss}|{$speech}+{$hiss}:s=48000:d=24",
            '-c:v', 'libx264', '-preset', 'ultrafast', '-pix_fmt', 'yuv420p', '-g', '25',
            '-c:a', 'pcm_s16le',
            $partial,
        ]))->setTimeout(180)->mustRun();

        rename($partial, $path);

        return $path;
    }

    /**
     * A shared 46 s recording: different speech-like sounds left and right so a
     * music cut can show it kept both channels.
     */
    /** Speech-like sound with 0.12 s of samples missing at 5 s, their timestamps kept, as Matroska stores them. */
    private function recordingWithAudioHole(): string
    {
        $path = "{$this->sourceDirectory}/audio-hole.mkv";

        if (is_file($path)) {
            return $path;
        }

        $partial = $path.'.part-'.getmypid().'.mkv';

        (new Process([
            '/usr/bin/ffmpeg', '-v', 'error', '-y',
            '-f', 'lavfi', '-i', 'color=black:size=160x120:rate=25:duration=25',
            '-f', 'lavfi', '-i', 'aevalsrc=0.05*(0.55+0.45*sin(2*PI*3.3*t))*sin(2*PI*220*t):s=48000:d=25',
            '-af', "aselect='not(between(t\\,5\\,5.12))'",
            '-c:v', 'libx264', '-preset', 'ultrafast', '-pix_fmt', 'yuv420p', '-g', '25',
            '-c:a', 'aac', '-b:a', '128k',
            $partial,
        ]))->setTimeout(180)->mustRun();

        rename($partial, $path);

        return $path;
    }

    private function recording(): string
    {
        $path = "{$this->sourceDirectory}/reading-knock-and-sermon.mp4";

        if (is_file($path)) {
            return $path;
        }

        $partial = $path.'.part-'.getmypid().'.mp4';
        $level = 'if(lt(t\\,15)\\,0.004\\,if(lt(t\\,40)\\,0.05\\,0))';
        $syllables = '(0.55+0.45*sin(2*PI*3.3*t))';
        // A knock during the reading: its peak, not its speech, limits how far it can be raised linearly.
        $knock = '+if(between(t\\,7\\,7.003)\\,0.3\\,0)';

        (new Process([
            '/usr/bin/ffmpeg', '-v', 'error', '-y',
            '-f', 'lavfi', '-i', 'color=black:size=160x120:rate=25:duration=46',
            '-f', 'lavfi', '-i', "aevalsrc={$level}*{$syllables}*(sin(2*PI*220*t)+0.5*sin(2*PI*660*t)){$knock}|{$level}*{$syllables}*(sin(2*PI*330*t)+0.4*sin(2*PI*1500*t)){$knock}:s=48000:d=46",
            '-c:v', 'libx264', '-preset', 'ultrafast', '-pix_fmt', 'yuv420p', '-g', '25',
            '-c:a', 'aac', '-b:a', '192k',
            $partial,
        ]))->setTimeout(180)->mustRun();

        rename($partial, $path);

        return $path;
    }

    private function integrated(string $path, float $start, float $duration, bool $dualMono = false): float
    {
        $process = new Process(['/usr/bin/ffmpeg', '-hide_banner', '-nostats', '-ss', (string) $start, '-t', (string) $duration, '-i', $path,
            '-map', '0:a:0', '-af', 'ebur128'.($dualMono ? '=dualmono=true' : ''), '-f', 'null', '-']);
        $process->mustRun();
        $stderr = $process->getErrorOutput();
        $this->assertSame(1, preg_match('/I:\s+(-?[\d.]+) LUFS/', substr($stderr, (int) strrpos($stderr, 'Summary:')), $match));

        return (float) $match[1];
    }

    private function rms(string $path, float $start, float $duration, string $mix = 'anull'): float
    {
        $process = new Process(['/usr/bin/ffmpeg', '-hide_banner', '-nostats', '-ss', (string) $start, '-t', (string) $duration, '-i', $path,
            '-map', '0:a:0', '-af', "{$mix},astats=measure_perchannel=none", '-f', 'null', '-']);
        $process->mustRun();
        preg_match_all('/RMS level dB:\s+(-?[\d.]+|-inf)/', $process->getErrorOutput(), $matches);
        $last = end($matches[1]);

        return $last === '-inf' || $last === false ? -200.0 : (float) $last;
    }

    /** @return array{codec_name: string, channels: int, sample_rate: string} */
    private function probe(string $path): array
    {
        $process = new Process(['/usr/bin/ffprobe', '-v', 'error', '-select_streams', 'a:0', '-show_entries', 'stream=codec_name,channels,sample_rate', '-of', 'json', $path]);
        $process->mustRun();

        return json_decode($process->getOutput(), true)['streams'][0];
    }

    private function duration(string $path): float
    {
        $process = new Process(['/usr/bin/ffprobe', '-v', 'error', '-show_entries', 'format=duration', '-of', 'csv=p=0', $path]);
        $process->mustRun();

        return (float) trim($process->getOutput());
    }
}
