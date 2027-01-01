<?php

declare(strict_types=1);

namespace App\Services\Media\Video;

use App\Exceptions\VideoProcessingException;
use Illuminate\Queue\Events\JobTimedOut;
use Symfony\Component\Process\Exception\ProcessSignaledException;
use Symfony\Component\Process\Process;

/**
 * An encode that stops at its time limit, with everything it started.
 *
 * The limit is kept by coreutils `timeout`, which signals its whole process group: it covers the
 * encoder's children, and it still holds when the worker that started it has been killed.
 */
class BoundedFfmpeg
{
    /** Seconds an encode told to stop is given before it is killed. */
    private const int STOP_GRACE_SECONDS = 10;

    private static ?Process $running = null;

    /**
     * @param  list<string>  $arguments  FFmpeg's arguments, unescaped, without the binary
     * @return string FFmpeg's console output
     *
     * @throws VideoProcessingException When FFmpeg fails or is stopped at the limit
     */
    public function run(array $arguments, string $step): string
    {
        $limit = max(1, (int) config('media-processing.video_extraction.encode_timeout_seconds', 3300));
        $process = new Process([
            'timeout',
            '--kill-after='.self::STOP_GRACE_SECONDS,
            (string) $limit,
            (string) config('media-processing.ffmpeg.ffmpeg_path'),
            ...$arguments,
        ], timeout: null);
        $process->disableOutput();

        $output = '';
        $startedAt = hrtime(true);
        self::$running = $process;

        try {
            $exitCode = $process->run(static function (string $type, string $written) use (&$output): void {
                $output .= $written;
            });
        } catch (ProcessSignaledException $exception) {
            // `timeout` dies with its group when the encoder ignores the first signal.
            $exitCode = 128 + $exception->getSignal();
        } finally {
            self::$running = null;
        }

        if ($exitCode !== 0 && (hrtime(true) - $startedAt) / 1e9 >= $limit) {
            throw new VideoProcessingException("FFmpeg {$step} was stopped at its limit of {$limit} seconds: ".trim($output));
        }

        if ($exitCode !== 0) {
            throw new VideoProcessingException("FFmpeg {$step} failed: ".trim($output));
        }

        return trim($output);
    }

    /**
     * Stop the encode this worker is running. A worker whose job runs out of time kills itself, which
     * would leave the encode going with nothing waiting for it ({@see JobTimedOut}).
     */
    public static function stopRunning(): void
    {
        if (self::$running?->isRunning()) {
            self::$running->signal(SIGTERM);
        }
    }
}
