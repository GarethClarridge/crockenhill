<?php

declare(strict_types=1);

namespace App\Services\Media\Audio;

use App\Exceptions\DenoiserUnavailableException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

/**
 * Runs the DeepFilterNet CLI (`deep-filter -D`) on one prepared part.
 *
 * The input is a 48 kHz WAV that has already had its hum notched and its
 * working gain applied: fed raw, quiet speech came out silent (run 1066,
 * −51.7 LUFS in, −70 out). The output must hold exactly the input's samples,
 * because it replaces that span of the cut. With delay compensation (`-D`) the
 * CLI aligns the start exactly but returns three 480-sample hops short (measured
 * 11-19 on 20 parts: lag 0, 1,440 samples missing), so the part is given 100 ms
 * of silence to lose and the result is cut back to the input's length. A missing binary, a crash, a
 * timeout or a changed length is never answered by a quieter fallback: it
 * holds the part, so what is published never depends on a worker's health.
 */
class DeepFilterDenoiser
{
    /**
     * @return string the denoised WAV, written inside `$workDirectory`
     *
     * @throws DenoiserUnavailableException naming what failed
     */
    public function denoise(string $preparedWav, string $workDirectory): string
    {
        $binary = (string) config('media-processing.speech_treatment.deep_filter.binary');

        if ($binary === '' || ! is_file($binary) || ! is_executable($binary)) {
            throw new DenoiserUnavailableException("The deep-filter binary is not installed at [{$binary}].");
        }

        $outputDirectory = rtrim($workDirectory, '/').'/deep-filter-'.bin2hex(random_bytes(6));

        if (! @mkdir($outputDirectory, 0775, true) && ! is_dir($outputDirectory)) {
            throw new DenoiserUnavailableException("Could not create the denoiser's output directory [{$outputDirectory}].");
        }

        $in = $this->sampleCount($preparedWav);

        if ($in === null || $in === 0) {
            throw new DenoiserUnavailableException('The prepared part could not be read.');
        }

        $padded = $outputDirectory.'/padded-'.basename($preparedWav);
        $this->ffmpeg(['-i', $preparedWav, '-af', 'apad=pad_len='.self::PAD_SAMPLES, '-c:a', 'pcm_f32le', $padded]);

        if (! @mkdir($outputDirectory.'/model', 0775) && ! is_dir($outputDirectory.'/model')) {
            throw new DenoiserUnavailableException("Could not create the denoiser's output directory [{$outputDirectory}/model].");
        }

        $process = new Process([$binary, '-D', '-o', $outputDirectory.'/model', $padded]);
        $process->setTimeout((float) config('media-processing.speech_treatment.deep_filter.timeout_seconds', 3600));

        try {
            $process->run();
        } catch (ProcessTimedOutException $exception) {
            throw new DenoiserUnavailableException('deep-filter timed out.', previous: $exception);
        }

        $model = $outputDirectory.'/model/'.basename($padded);

        if (! $process->isSuccessful() || ! is_file($model)) {
            throw new DenoiserUnavailableException('deep-filter failed (exit '.$process->getExitCode().'): '.trim($process->getErrorOutput()));
        }

        $out = $this->sampleCount($model);

        if ($out === null || $out < $in) {
            throw new DenoiserUnavailableException("deep-filter returned less than the part ({$in} samples in, {$out} out).");
        }

        $output = $outputDirectory.'/'.basename($preparedWav);
        $this->ffmpeg(['-i', $model, '-af', 'atrim=end_sample='.$in, '-c:a', 'pcm_f32le', $output]);

        if ($this->sampleCount($output) !== $in) {
            throw new DenoiserUnavailableException("The denoised part could not be cut back to its {$in} samples.");
        }

        return $output;
    }

    private const int PAD_SAMPLES = 4800;

    /** @var array<string, string> */
    private static array $binaryDigests = [];

    /**
     * The installed binary's sha256, recorded with each part it treated (it stays out of the processing
     * signature, as A5's encode options do, so the output's report is where it is bound).
     */
    public function binarySha256(): ?string
    {
        $binary = (string) config('media-processing.speech_treatment.deep_filter.binary');

        if (! is_file($binary)) {
            return null;
        }

        $key = $binary.':'.filemtime($binary).':'.filesize($binary);
        $digest = self::$binaryDigests[$key] ?? hash_file('sha256', $binary);

        return is_string($digest) ? self::$binaryDigests[$key] = $digest : null;
    }

    /**
     * @param  list<string>  $arguments
     *
     * @throws DenoiserUnavailableException
     */
    private function ffmpeg(array $arguments): void
    {
        $process = new Process([(string) config('media-processing.ffmpeg.ffmpeg_path', '/usr/bin/ffmpeg'), '-v', 'error', '-nostdin', '-y', ...$arguments]);
        $process->setTimeout(1800);
        $process->run();

        if (! $process->isSuccessful()) {
            throw new DenoiserUnavailableException('Could not prepare the part for the denoiser: '.trim($process->getErrorOutput()));
        }
    }

    /**
     * Samples per channel, counted by decoding (streamed: the decoded part is never held in memory).
     */
    public function sampleCount(string $wav): ?int
    {
        $process = new Process([
            (string) config('media-processing.ffmpeg.ffmpeg_path', '/usr/bin/ffmpeg'),
            '-v', 'error', '-nostdin', '-i', $wav, '-map', '0:a:0', '-ac', '1', '-f', 's16le', '-c:a', 'pcm_s16le', '-',
        ]);
        $process->setTimeout(1800);
        // Counted as it streams past and never accumulated: a 90-minute part is ~494 MiB of PCM.
        $process->disableOutput();
        $bytes = 0;
        $process->run(static function (string $type, string $buffer) use (&$bytes): void {
            if ($type === Process::OUT) {
                $bytes += strlen($buffer);
            }
        });

        return $process->isSuccessful() ? intdiv($bytes, 2) : null;
    }
}
