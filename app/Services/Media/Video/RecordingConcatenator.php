<?php

declare(strict_types=1);

namespace App\Services\Media\Video;

use RuntimeException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

/**
 * Joins video recordings end to end, in the order given. The recordings themselves are only read.
 *
 * A service uploaded in parts uses both joins. The historic import shares reencode(), through
 * {@see HistoricVideoReencodeConcatenator}, and the rebuild of its joined sources shares copy(). The importer
 * keeps its own inline copy join until it is deleted (#1434).
 */
class RecordingConcatenator
{
    /**
     * Join recordings of one format by copying their packets, so nothing is encoded again.
     *
     * @param  list<string>  $files  in playing order
     *
     * @throws RuntimeException
     */
    public function copy(array $files, string $outputPath, ?float $timeoutSeconds = null): void
    {
        $listPath = $outputPath.'.txt';
        $lines = array_map(static fn (string $file): string => "file '".str_replace("'", "'\\''", $file)."'", $files);

        if (file_put_contents($listPath, implode("\n", $lines)."\n") === false) {
            throw new RuntimeException('Failed to write the FFmpeg concat list.');
        }

        try {
            $this->run(['-f', 'concat', '-safe', '0', '-i', $listPath, '-c', 'copy', $outputPath], 'concat', $timeoutSeconds);
        } finally {
            @unlink($listPath);
        }
    }

    /**
     * Join recordings whose formats differ, encoding them again as one. Their pictures must be one size.
     *
     * @param  list<string>  $files  in playing order
     *
     * @throws RuntimeException
     */
    public function reencode(array $files, string $outputPath, ?float $timeoutSeconds = null): void
    {
        if (count($files) < 2) {
            throw new RuntimeException('Re-encode concatenation requires at least two input files.');
        }

        $inputs = [];
        $streams = '';

        foreach ($files as $index => $file) {
            array_push($inputs, '-i', $file);
            $streams .= "[{$index}:v][{$index}:a]";
        }

        $this->run([
            ...$inputs,
            '-filter_complex', $streams.'concat=n='.count($files).':v=1:a=1[outv][outa]',
            '-map', '[outv]', '-map', '[outa]',
            '-c:v', 'libx264', '-preset', 'veryfast', '-c:a', 'aac', '-b:a', '192k',
            $outputPath,
        ], 're-encode concat', $timeoutSeconds);
    }

    /**
     * @param  list<string>  $arguments
     */
    private function run(array $arguments, string $what, ?float $timeoutSeconds): void
    {
        $process = new Process([
            (string) config('media-processing.ffmpeg.ffmpeg_path', '/usr/bin/ffmpeg'),
            '-v', 'error', '-nostdin', '-y', ...$arguments,
        ]);
        $process->setTimeout($timeoutSeconds);

        try {
            $process->run();
        } catch (ProcessTimedOutException $exception) {
            throw new RuntimeException("FFmpeg {$what} did not finish in time.", previous: $exception);
        }

        if (! $process->isSuccessful()) {
            throw new RuntimeException("FFmpeg {$what} failed: ".implode(' ', array_slice(explode("\n", trim($process->getErrorOutput())), -3)));
        }
    }
}
