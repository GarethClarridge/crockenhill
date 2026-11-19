<?php

declare(strict_types=1);

namespace App\Services\Media\Audio;

use App\Enums\AudioProfile;
use App\Exceptions\DenoiserUnavailableException;
use App\Exceptions\SpeechTreatmentHeld;
use App\Exceptions\VideoProcessingException;
use App\Models\MediaProcessingLog;
use Symfony\Component\Process\Process;

/**
 * Chooses how one speech part is treated (audio-only plan §12.3), weekly and
 * historic alike.
 *
 * 1. Hum: the part's mains harmonics are measured and each one that stands out
 *    is notched; hum still standing out after the notch holds the part.
 * 2. The notched part is brought to the working level and given to the model
 *    (`deep-filter -D`). A model failure holds the part; it is never answered
 *    by a quieter treatment.
 * 3. Check: windows of speech, placed from the service transcript, are
 *    transcribed untreated and treated. If the model's version keeps too few of
 *    the untreated version's content words, today's `afftdn` tier for the part's
 *    pause level is tried, and if that keeps too few too, the part is published
 *    untreated (with its notches).
 *
 * Only the model's outcome is new audio: today's tier and untreated are what the
 * cut's own filter chain already does, so for those the choice is filters.
 */
class SpeechTreatmentChooser
{
    public const string MODEL = 'model';

    public const string TODAY = 'today';

    public const string UNTREATED = 'untreated';

    public function __construct(
        private readonly MainsHumScan $hum,
        private readonly DeepFilterDenoiser $denoiser,
        private readonly SpeechCheckWindowTranscripts $transcripts,
        private readonly SectionAudioTreatment $treatment,
    ) {}

    /**
     * @param  list<array{start: float, end: float, text?: string}>  $cues  the service transcript's cues, on the input's axis
     * @return array{choice: string, model_wav: string|null, notches: list<string>, afftdn: string|null, working_gain_db: float, hum: array<string, mixed>, hum_after_notch: array<string, mixed>|null, windows: list<array{start: float, end: float}>, short_of_windows: bool, scores: array<string, float|null>, thresholds: array<string, float|int>}
     *
     * @throws SpeechTreatmentHeld when hum survives its notch
     * @throws DenoiserUnavailableException when the model cannot treat the part
     */
    public function choose(MediaProcessingLog $log, string $input, float $start, float $duration, array $cues, string $workDirectory): array
    {
        $thresholds = $this->thresholds();
        $settings = AudioTreatmentSettings::for(AudioProfile::Speech);

        $humScan = $this->hum->scan($input, $start, $duration);
        $notches = MainsHumScan::notchFilters($humScan, $thresholds['hum_notch_db']);

        $untreated = $this->render($input, $start, $duration, [], $workDirectory.'/untreated.wav');
        $notched = $notches === [] ? $untreated : $this->render($untreated, 0.0, $duration, $notches, $workDirectory.'/notched.wav');
        $humAfter = null;

        if ($notches !== []) {
            $humAfter = $this->hum->scan($notched, 0.0, $duration);
            $remaining = array_filter($humAfter['harmonics'], static fn (array $harmonic): bool => $harmonic['prominence_db'] >= $thresholds['hum_notch_db']);

            if ($remaining !== []) {
                throw new SpeechTreatmentHeld('Mains hum still stands out after its notch: '.json_encode(array_values($remaining)));
            }
        }

        $loudness = $this->integratedLoudness($notched);
        $gain = $loudness === null ? 0.0 : max(-$settings->maxGainDb, min($settings->maxGainDb, AudioTreatmentSettings::WORKING_LUFS - $loudness));
        $prepared = $this->render($notched, 0.0, $duration, [sprintf('volume=%.2FdB', $gain)], $workDirectory.'/prepared.wav');
        $model = $this->denoiser->denoise($prepared, $workDirectory);

        $windows = $this->windows($cues, $start, $duration, $thresholds);
        $scores = ['model' => $this->kept($log, $untreated, $model, $windows, $thresholds, $workDirectory)];
        $choice = self::MODEL;
        $afftdn = null;

        if ($scores['model'] !== null && $scores['model'] < $thresholds['min_content_words_kept']) {
            $pause = $this->treatment->pauseLevel($notched, 0.0, $duration, $settings);
            $afftdn = $pause === null || $loudness === null ? null : $settings->denoiseForPause($pause - $loudness);
            $choice = self::UNTREATED;

            if ($afftdn !== null) {
                $today = $this->render($prepared, 0.0, $duration, ['afftdn='.$afftdn], $workDirectory.'/today.wav');
                $scores['today'] = $this->kept($log, $untreated, $today, $windows, $thresholds, $workDirectory);
                $choice = $scores['today'] === null || $scores['today'] >= $thresholds['min_content_words_kept'] ? self::TODAY : self::UNTREATED;
            }
        }

        return [
            'choice' => $choice,
            'model_wav' => $choice === self::MODEL ? $model : null,
            'notches' => $notches,
            'afftdn' => $choice === self::TODAY ? $afftdn : null,
            'working_gain_db' => round($gain, 2),
            'hum' => $humScan,
            'hum_after_notch' => $humAfter,
            'windows' => array_map(static fn (array $window): array => ['start' => $window['start'] + $start, 'end' => $window['end'] + $start], $windows),
            'short_of_windows' => count($windows) < $thresholds['min_windows'],
            'scores' => array_map(static fn (?float $score): ?float => $score === null ? null : round($score, 3), $scores),
            'thresholds' => $thresholds,
        ];
    }

    /**
     * @return array{hum_notch_db: float, min_content_words_kept: float, min_window_content_words: int, window_seconds: float, min_windows: int, max_windows: int}
     */
    public function thresholds(): array
    {
        $config = (array) config('media-processing.audio_treatment.speech_selection', []);

        return [
            'hum_notch_db' => (float) ($config['hum_notch_db'] ?? 15.0),
            'min_content_words_kept' => (float) ($config['min_content_words_kept'] ?? 0.77),
            'min_window_content_words' => (int) ($config['min_window_content_words'] ?? 5),
            'window_seconds' => (float) ($config['window_seconds'] ?? 11.0),
            'min_windows' => (int) ($config['min_windows'] ?? 4),
            'max_windows' => (int) ($config['max_windows'] ?? 6),
        ];
    }

    /**
     * Up to the maximum number of windows, each starting where a cue starts inside the part and lying
     * wholly inside it, spread evenly across the part. Times are relative to the part.
     *
     * @param  list<array{start: float, end: float, text?: string}>  $cues
     * @param  array{window_seconds: float, max_windows: int}  $thresholds
     * @return list<array{start: float, end: float}>
     */
    public function windows(array $cues, float $partStart, float $duration, array $thresholds): array
    {
        $length = $thresholds['window_seconds'];
        $starts = [];

        foreach ($cues as $cue) {
            $relative = (float) $cue['start'] - $partStart;

            if ($relative >= 0.0 && $relative + $length <= $duration && trim((string) ($cue['text'] ?? 'x')) !== '') {
                $starts[] = $relative;
            }
        }

        sort($starts);
        $chosen = [];

        foreach ($starts as $candidate) {
            if ($chosen === [] || $candidate >= end($chosen) + $length) {
                $chosen[] = $candidate;
            }
        }

        $count = min($thresholds['max_windows'], count($chosen));

        if ($count === 0) {
            return [];
        }

        $picked = [];

        for ($index = 0; $index < $count; $index++) {
            $start = $chosen[$count === 1 ? 0 : (int) round($index * (count($chosen) - 1) / ($count - 1))];
            $picked[] = ['start' => $start, 'end' => $start + $length];
        }

        return $picked;
    }

    /**
     * @param  list<array{start: float, end: float}>  $windows
     * @param  array{min_window_content_words: int}  $thresholds
     */
    private function kept(MediaProcessingLog $log, string $untreated, string $treated, array $windows, array $thresholds, string $workDirectory): ?float
    {
        $scores = [];

        foreach ($windows as $index => $window) {
            $reference = $this->transcripts->text($log, $this->window($untreated, $window, $workDirectory.'/window-u-'.$index.'.wav'));
            $candidate = $this->transcripts->text($log, $this->window($treated, $window, $workDirectory.'/window-t-'.$index.'.wav'));
            $scores[] = ContentWordsKept::forWindow($reference, $candidate, $thresholds['min_window_content_words']);
        }

        return ContentWordsKept::mean($scores);
    }

    /**
     * One window as the listener hears it: brought to the delivered loudness, 16 kHz mono for the transcriber.
     *
     * @param  array{start: float, end: float}  $window
     */
    private function window(string $source, array $window, string $output): string
    {
        $this->run([
            '-ss', sprintf('%.3F', $window['start']), '-t', sprintf('%.3F', $window['end'] - $window['start']), '-i', $source,
            '-af', 'loudnorm=I=-16:TP=-1.5:LRA=11', '-ac', '1', '-ar', '16000', '-c:a', 'pcm_s16le', $output,
        ]);

        return $output;
    }

    /**
     * @param  list<string>  $filters
     */
    private function render(string $source, float $start, float $duration, array $filters, string $output): string
    {
        $this->run([
            '-ss', sprintf('%.6F', $start), '-t', sprintf('%.6F', $duration), '-i', $source, '-map', '0:a:0',
            '-af', implode(',', ['aformat=channel_layouts=mono', ...$filters, 'aresample=48000']),
            '-ar', '48000', '-c:a', 'pcm_f32le', $output,
        ]);

        return $output;
    }

    private function integratedLoudness(string $path): ?float
    {
        $process = new Process([(string) config('media-processing.ffmpeg.ffmpeg_path', '/usr/bin/ffmpeg'), '-hide_banner', '-nostats', '-i', $path, '-af', 'ebur128', '-f', 'null', '-']);
        $process->setTimeout(1800);
        $process->run();
        $stderr = $process->getErrorOutput();

        if (! $process->isSuccessful() || ! preg_match('/I:\s+(-?[\d.]+) LUFS/', substr($stderr, (int) strrpos($stderr, 'Summary:')), $match)) {
            return null;
        }

        $lufs = (float) $match[1];

        return $lufs <= -70.0 ? null : $lufs;
    }

    /**
     * @param  list<string>  $arguments
     */
    private function run(array $arguments): void
    {
        $process = new Process([(string) config('media-processing.ffmpeg.ffmpeg_path', '/usr/bin/ffmpeg'), '-v', 'error', '-nostdin', '-y', ...$arguments]);
        $process->setTimeout(1800);
        $process->run();

        if (! $process->isSuccessful()) {
            throw new VideoProcessingException('Speech treatment render failed: '.trim($process->getErrorOutput()));
        }
    }
}
