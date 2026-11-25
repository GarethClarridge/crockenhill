<?php

declare(strict_types=1);

namespace App\Services\Media\Audio;

use App\Enums\AudioProfile;
use App\Exceptions\DenoiserUnavailableException;
use App\Exceptions\VideoProcessingException;
use App\Models\MediaProcessingLog;
use Symfony\Component\Process\Process;

/**
 * Chooses how one speech part is treated (audio-only plan §12.3), weekly and
 * historic alike.
 *
 * 1. Hum: the part's mains harmonics are measured and each one that stands out
 *    is notched; what is left after the notch is measured and reported.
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
     * @param  bool  $transcriptReadable  false when the transcript could not be read at all: no cues then means no evidence, not a part with nothing to say
     * @return array{choice: string, model_wav: string|null, notches: list<string>, afftdn: string|null, working_gain_db: float, pause_relative: float|null, hum: array<string, mixed>, hum_after_notch: array<string, mixed>|null, windows: list<array{start: float, end: float}>, short_of_windows: bool, references: int, short_of_references: bool, transcript_readable: bool, checked: bool, denoiser_sha256: string|null, scores: array<string, float|null>, thresholds: array<string, float|int>}
     *
     * @throws DenoiserUnavailableException when the model cannot treat the part
     */
    public function choose(MediaProcessingLog $log, string $input, float $start, float $duration, array $cues, string $workDirectory, bool $transcriptReadable = true): array
    {
        $thresholds = $this->thresholds();
        $settings = AudioTreatmentSettings::for(AudioProfile::Speech);

        $humScan = $this->hum->scan($input, $start, $duration);
        $notches = MainsHumScan::notchFilters($humScan, $thresholds['hum_notch_db']);

        $untreated = $this->render($input, $start, $duration, [], $workDirectory.'/untreated.wav');
        $notched = $notches === [] ? $untreated : $this->render($untreated, 0.0, $duration, $notches, $workDirectory.'/notched.wav');
        $humAfter = null;

        // Hum left after the notch is measured and reported, not held: on the off-speed archive tapes it
        // wanders with the tape's speed past a narrow notch (round 3: 7 of 12 still above the line), and
        // those are the tapes the model was chosen for. The word check is what guards the voice.
        if ($notches !== []) {
            $humAfter = $this->hum->scan($notched, 0.0, $duration);
        }

        $loudness = $this->integratedLoudness($notched);
        $gain = $loudness === null ? 0.0 : max(-$settings->maxGainDb, min($settings->maxGainDb, AudioTreatmentSettings::WORKING_LUFS - $loudness));
        $prepared = $this->render($notched, 0.0, $duration, [sprintf('volume=%.2FdB', $gain)], $workDirectory.'/prepared.wav');

        // The untreated windows first: the model runs only when there are words to check it against.
        $windows = $this->windows($cues, $start, $duration, $thresholds);
        $references = $this->references($log, $untreated, $windows, $thresholds, $workDirectory);
        // One usable window is a sample of one: the model runs only where enough windows can judge it.
        $judged = count($references) >= $thresholds['min_references'];
        $model = $judged ? $this->denoiser->denoise($prepared, $workDirectory) : null;
        $scores = ['model' => $model === null ? null : $this->kept($log, $references, $model, $windows, $thresholds, $workDirectory)];
        $choice = self::MODEL;
        $afftdn = null;

        // The original part's pause margin, whatever is chosen: the low-speech-margin hold (K13) reads it
        // from the report, and a model-chosen part is measured on the denoised sound, where it would be wrong.
        $pause = $this->treatment->pauseLevel($notched, 0.0, $duration, $settings);
        $pauseRelative = $pause === null || $loudness === null ? null : $pause - $loudness;

        // Unchecked (no transcript, or no speech to place a window on) is not a pass: the model is kept
        // only when a transcriber found it kept the words; otherwise the part keeps today's treatment.
        if ($scores['model'] === null || $scores['model'] < $thresholds['min_content_words_kept']) {
            $afftdn = $pauseRelative === null ? null : $settings->denoiseForPause($pauseRelative);
            $choice = self::UNTREATED;

            if ($afftdn !== null) {
                $today = $this->render($prepared, 0.0, $duration, ['afftdn='.$afftdn], $workDirectory.'/today.wav');
                $scores['today'] = $references === [] ? null : $this->kept($log, $references, $today, $windows, $thresholds, $workDirectory);
                $choice = $scores['today'] === null || $scores['today'] >= $thresholds['min_content_words_kept'] ? self::TODAY : self::UNTREATED;
            }
        }

        return [
            'choice' => $choice,
            'model_wav' => $choice === self::MODEL ? $model : null,
            'notches' => $notches,
            'afftdn' => $choice === self::TODAY ? $afftdn : null,
            'working_gain_db' => round($gain, 2),
            'pause_relative' => $pauseRelative === null ? null : round($pauseRelative, 1),
            'hum' => $humScan,
            'hum_after_notch' => $humAfter,
            'windows' => array_map(static fn (array $window): array => ['start' => $window['start'] + $start, 'end' => $window['end'] + $start], $windows),
            'short_of_windows' => count($windows) < $thresholds['min_windows'],
            'references' => count($references),
            'short_of_references' => ! $judged,
            'transcript_readable' => $transcriptReadable,
            'checked' => $scores['model'] !== null,
            'denoiser_sha256' => $model === null ? null : $this->denoiser->binarySha256(),
            'scores' => array_map(static fn (?float $score): ?float => $score === null ? null : round($score, 3), $scores),
            'thresholds' => $thresholds,
        ];
    }

    /**
     * @return array{hum_notch_db: float, min_content_words_kept: float, min_window_content_words: int, window_seconds: float, min_windows: int, max_windows: int, min_references: int}
     */
    public function thresholds(): array
    {
        $config = (array) config('media-processing.speech_treatment.selection', []);

        return [
            'hum_notch_db' => (float) ($config['hum_notch_db'] ?? 15.0),
            'min_content_words_kept' => (float) ($config['min_content_words_kept'] ?? 0.76),
            'min_window_content_words' => (int) ($config['min_window_content_words'] ?? 5),
            'window_seconds' => (float) ($config['window_seconds'] ?? 11.0),
            'min_windows' => (int) ($config['min_windows'] ?? 4),
            'max_windows' => (int) ($config['max_windows'] ?? 6),
            'min_references' => (int) ($config['min_references'] ?? 2),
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
     * The untreated transcript of each window with enough content words to judge by, keyed by window.
     *
     * @param  list<array{start: float, end: float}>  $windows
     * @param  array{min_window_content_words: int}  $thresholds
     * @return array<int, string>
     */
    private function references(MediaProcessingLog $log, string $untreated, array $windows, array $thresholds, string $workDirectory): array
    {
        $references = [];

        foreach ($windows as $index => $window) {
            $text = $this->transcripts->text($log, $this->window($untreated, $window, $workDirectory.'/window-u-'.$index.'.wav'));

            if (count(ContentWordsKept::contentWords($text)) >= max(1, $thresholds['min_window_content_words'])) {
                $references[$index] = $text;
            }
        }

        return $references;
    }

    /**
     * @param  array<int, string>  $references
     * @param  list<array{start: float, end: float}>  $windows
     * @param  array{min_window_content_words: int}  $thresholds
     */
    private function kept(MediaProcessingLog $log, array $references, string $treated, array $windows, array $thresholds, string $workDirectory): ?float
    {
        $scores = [];

        foreach ($references as $index => $reference) {
            $candidate = $this->transcripts->text($log, $this->window($treated, $windows[$index], $workDirectory.'/window-t-'.$index.'.wav'));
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
