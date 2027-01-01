<?php

declare(strict_types=1);

namespace Tests\Support;

use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * Small real recordings, for the parts of the pipeline that only real files can prove.
 */
final class RecordingFixture
{
    public const string FFMPEG = '/usr/bin/ffmpeg';

    /**
     * A plain picture of one colour with a steady tone. A `volume` of 0 makes it silent.
     *
     * @param  list<string>  $arguments  extra output arguments, after the defaults
     */
    public static function video(string $path, float $seconds, string $colour = 'red', string $size = '64x48', float $volume = 1.0, array $arguments = []): string
    {
        self::ffmpeg([
            '-f', 'lavfi', '-i', "color=c={$colour}:s={$size}:r=25:d={$seconds}",
            '-f', 'lavfi', '-i', "sine=frequency=440:sample_rate=48000:duration={$seconds},volume={$volume}",
            '-c:v', 'libx264', '-preset', 'ultrafast', '-pix_fmt', 'yuv420p', '-c:a', 'aac', '-ac', '2',
            ...$arguments, $path,
        ]);

        return $path;
    }

    public static function audio(string $path, float $seconds, int $frequency = 440): string
    {
        self::ffmpeg(['-f', 'lavfi', '-i', "sine=frequency={$frequency}:sample_rate=48000:duration={$seconds}", $path]);

        return $path;
    }

    /**
     * The colour of the picture at a time, as `red`, `blue` or its three channel values.
     */
    public static function colourAt(string $path, float $seconds): string
    {
        $bytes = self::ffmpeg(['-ss', (string) $seconds, '-i', $path, '-frames:v', '1', '-vf', 'scale=1:1', '-f', 'rawvideo', '-pix_fmt', 'rgb24', '-']);
        $channels = array_values((array) unpack('C3', $bytes));

        return match (true) {
            $channels[0] > 200 && $channels[2] < 60 => 'red',
            $channels[2] > 200 && $channels[0] < 60 => 'blue',
            default => implode(',', $channels),
        };
    }

    public static function hasSoundBetween(string $path, float $from, float $to): bool
    {
        $samples = self::ffmpeg(['-i', $path, '-vn', '-af', "atrim={$from}:{$to}", '-ac', '1', '-f', 's16le', '-']);

        return max(array_map(abs(...), (array) unpack('s*', $samples))) > 500;
    }

    /** @param  list<string>  $arguments */
    public static function ffmpeg(array $arguments): string
    {
        $process = new Process([self::FFMPEG, '-v', 'error', '-nostdin', '-y', ...$arguments]);
        $process->run();

        if (! $process->isSuccessful()) {
            throw new RuntimeException('Could not make a recording fixture: '.$process->getErrorOutput());
        }

        return $process->getOutput();
    }
}
