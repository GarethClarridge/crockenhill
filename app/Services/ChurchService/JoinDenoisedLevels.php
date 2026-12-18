<?php

declare(strict_types=1);

namespace App\Services\ChurchService;

use App\Exceptions\DenoiserUnavailableException;
use App\Services\Media\Audio\DeepFilterDenoiser;
use App\Services\Media\Audio\SpeechTreatmentChooser;
use Symfony\Component\Process\Process;

/**
 * The sound levels of a stretch around a join once the noise is taken out (audio-only plan §14.5a, J5).
 *
 * The stretch is gained to −23 LUFS as {@see SpeechTreatmentChooser} does (±40 dB), since
 * `deep-filter` returns digital silence on a quiet one; denoised; then high-passed at 80 Hz twice, because most of
 * a noisy gap's energy is rumble under 50 Hz that the denoiser leaves. It is measured in the pipeline's frames
 * (1,024 samples at 48 kHz, 8 kHz `astats`). The denoiser lowers speech by 5 to 13 dB and eats quiet onsets, so
 * these levels say where a voice is and is not. They are never audio to cut and never replace the level log
 * (the ruled-endings replay of 11-21 broke 9% of rulings when they did).
 *
 * The stretch is given {@see self::WARM_UP_FRAMES} frames of lead-in the model settles on, which are not measured.
 * A missing binary, a failed run or an unreadable level throws {@see DenoiserUnavailableException}: a failure is
 * never an answer that a stretch holds no speech.
 */
class JoinDenoisedLevels
{
    public const float FRAME_SECONDS = 1024 / 48000;

    public const int WARM_UP_FRAMES = 235;

    public const float TARGET_LUFS = -23.0;

    public const float GAIN_LIMIT_DB = 40.0;

    /** Seconds past the stretch's end decoded so its last frame is whole. */
    private const float TAIL = 0.5;

    public function __construct(private readonly DeepFilterDenoiser $denoiser) {}

    /**
     * @return array{start: float, gain_db: float, loudness_lufs: ?float, levels: list<array{0: float, 1: float}>}
     *                                                                                                             Levels are (seconds from the recording's start, dB RMS); digital silence is −999.
     *
     * @throws DenoiserUnavailableException
     */
    public function measure(string $source, float $start, float $end): array
    {
        $frame = self::FRAME_SECONDS;
        $first = floor(max(0.0, $start) / $frame) * $frame;
        $lead = min(self::WARM_UP_FRAMES * $frame, $first);
        $directory = rtrim(storage_path('app/temp/join-denoised-levels'), '/').'/'.bin2hex(random_bytes(8));
        if (! @mkdir($directory, 0775, true) && ! is_dir($directory)) {
            throw new DenoiserUnavailableException("Could not create the join check's work directory [{$directory}].");
        }

        try {
            $raw = $directory.'/in.wav';
            $this->ffmpeg(['-ss', sprintf('%.6F', $first - $lead), '-t', sprintf('%.6F', max(0.0, $end - $first) + $lead + self::TAIL),
                '-i', $source, '-vn', '-ar', '48000', '-c:a', 'pcm_f32le', $raw]);
            $loudness = $this->integratedLoudness($raw);
            $gain = $loudness === null ? 0.0 : max(-self::GAIN_LIMIT_DB, min(self::GAIN_LIMIT_DB, self::TARGET_LUFS - $loudness));
            $gained = $directory.'/gained.wav';
            $this->ffmpeg(['-i', $raw, '-af', sprintf('volume=%.2FdB', $gain), '-c:a', 'pcm_f32le', $gained]);
            $denoised = $this->denoiser->denoise($gained, $directory);
            $log = $directory.'/levels.txt';
            $this->ffmpeg(['-i', $denoised, '-af', implode(',', [
                'highpass=f=80:poles=2', 'highpass=f=80:poles=2',
                sprintf('atrim=start=%.6F', $lead), 'asetpts=PTS-STARTPTS', 'asetnsamples=n=1024:p=0', 'aresample=8000',
                'astats=metadata=1:reset=1', 'ametadata=print:key=lavfi.astats.Overall.RMS_level:file='.$log,
            ]), '-f', 'null', '-']);
            $levels = $this->parse($log, $first);
        } finally {
            (new Process(['rm', '-rf', $directory]))->run();
        }

        return ['start' => $first, 'gain_db' => round($gain, 2), 'loudness_lufs' => $loudness, 'levels' => $levels];
    }

    /**
     * @return list<array{0: float, 1: float}>
     *
     * @throws DenoiserUnavailableException
     */
    private function parse(string $log, float $offset): array
    {
        $text = is_file($log) ? file_get_contents($log) : false;
        if (! is_string($text)) {
            throw new DenoiserUnavailableException('The denoised stretch produced no level log.');
        }
        $levels = [];
        $time = null;
        foreach (explode("\n", $text) as $line) {
            if (preg_match('/pts_time:([\d.]+)/', $line, $match) === 1) {
                $time = (float) $match[1];
            } elseif ($time !== null && preg_match('/RMS_level=(\S+)/', $line, $match) === 1) {
                $levels[] = [round($offset + $time, 3), str_contains($match[1], 'inf') ? -999.0 : round((float) $match[1], 1)];
                $time = null;
            }
        }
        if (count($levels) < 2) {
            throw new DenoiserUnavailableException('The denoised stretch gave fewer than two level frames.');
        }

        return $levels;
    }

    private function integratedLoudness(string $path): ?float
    {
        $process = new Process([$this->ffmpegPath(), '-hide_banner', '-nostats', '-i', $path, '-af', 'ebur128', '-f', 'null', '-']);
        $process->setTimeout(1800);
        $process->run();
        $stderr = $process->getErrorOutput();

        if (! $process->isSuccessful() || preg_match('/I:\s+(-?[\d.]+) LUFS/', substr($stderr, (int) strrpos($stderr, 'Summary:')), $match) !== 1) {
            return null;
        }

        return (float) $match[1] <= -70.0 ? null : (float) $match[1];
    }

    /**
     * @param  list<string>  $arguments
     *
     * @throws DenoiserUnavailableException
     */
    private function ffmpeg(array $arguments): void
    {
        $process = new Process([$this->ffmpegPath(), '-v', 'error', '-nostdin', '-y', ...$arguments]);
        $process->setTimeout(1800);
        $process->run();

        if (! $process->isSuccessful()) {
            throw new DenoiserUnavailableException('Could not measure the stretch around a join: '.trim($process->getErrorOutput()));
        }
    }

    private function ffmpegPath(): string
    {
        return (string) config('media-processing.ffmpeg.ffmpeg_path', '/usr/bin/ffmpeg');
    }
}
