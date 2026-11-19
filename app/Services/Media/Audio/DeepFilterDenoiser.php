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
 * because it replaces that span of the cut. A missing binary, a crash, a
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

        $process = new Process([$binary, '-D', '-o', $outputDirectory, $preparedWav]);
        $process->setTimeout((float) config('media-processing.speech_treatment.deep_filter.timeout_seconds', 3600));

        try {
            $process->run();
        } catch (ProcessTimedOutException $exception) {
            throw new DenoiserUnavailableException('deep-filter timed out.', previous: $exception);
        }

        $output = $outputDirectory.'/'.basename($preparedWav);

        if (! $process->isSuccessful() || ! is_file($output)) {
            throw new DenoiserUnavailableException('deep-filter failed (exit '.$process->getExitCode().'): '.trim($process->getErrorOutput()));
        }

        $in = $this->sampleCount($preparedWav);
        $out = $this->sampleCount($output);

        if ($in === null || $out !== $in) {
            throw new DenoiserUnavailableException("deep-filter changed the part's length ({$in} samples in, {$out} out).");
        }

        return $output;
    }

    /**
     * Samples per channel, counted by decoding.
     */
    public function sampleCount(string $wav): ?int
    {
        $process = new Process([
            (string) config('media-processing.ffmpeg.ffmpeg_path', '/usr/bin/ffmpeg'),
            '-v', 'error', '-nostdin', '-i', $wav, '-map', '0:a:0', '-ac', '1', '-f', 's16le', '-c:a', 'pcm_s16le', '-',
        ]);
        $process->setTimeout(1800);
        $process->run();

        return $process->isSuccessful() ? intdiv(strlen($process->getOutput()), 2) : null;
    }
}
