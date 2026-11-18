<?php

declare(strict_types=1);

namespace App\Services\Media;

use App\Data\ServiceSourceMap;
use App\Data\ServiceSourcePart;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * Joins the parts of one service's recording into the single working file the
 * pipeline analyses and cuts, and records where each part sits on it.
 *
 * Each part's audio is decoded once and the samples are laid end to end, so the
 * working file is the parts' own sound with nothing re-encoded lossily, trimmed,
 * levelled or denoised, and every join falls on an exact sample. Parts that
 * disagree on rate or layout are decoded to one declared layout (48 kHz, the
 * widest channel count) rather than joined mismatched.
 *
 * The originals are only read. Nothing is exposed until every part has been
 * verified and the joined file re-read to the expected sample count; a part that
 * fails stops the assembly rather than leaving a shorter service behind.
 */
class ServiceSourceAssembler
{
    private const int CANONICAL_SAMPLE_RATE = 48000;

    private const int BYTES_PER_SAMPLE = 2;

    public function __construct(private readonly SourceMediaCapabilityProbe $probe) {}

    /**
     * @param  list<ServiceSourcePart>  $parts  in playing order
     * @return array{map: ServiceSourceMap, working_path: string}
     *
     * @throws RuntimeException naming the part or check that refused
     */
    public function assemble(array $parts, string $outputPath): array
    {
        if (count($parts) < 2) {
            throw new RuntimeException('Only a recording in more than one part needs assembling.');
        }

        if (is_file($outputPath)) {
            throw new RuntimeException("Working source [{$outputPath}] already exists; an assembly never overwrites one.");
        }

        $capabilities = [];

        foreach ($parts as $index => $part) {
            if ($part->ordinal !== $index + 1) {
                throw new RuntimeException('Source parts must be given in ordinal order from 1.');
            }

            $this->verifyBytes($part);
            $probed = $this->probe->probe($part->absolutePath);

            if (! $probed->hasAudio || $probed->audioStreamIndex === null) {
                throw new RuntimeException("Part {$part->ordinal} [{$part->sourceKey}] has no audio stream.");
            }

            $capabilities[] = $probed;
        }

        $rates = array_unique(array_map(static fn ($c): ?int => $c->audioSampleRate, $capabilities));
        $sampleRate = count($rates) === 1 && is_int($rates[0] ?? null) ? $rates[0] : self::CANONICAL_SAMPLE_RATE;
        $channels = max(1, (int) max(array_map(static fn ($c): int => $c->audioChannels ?? 1, $capabilities)));

        $attempt = dirname($outputPath).'/.assembly-'.Str::uuid()->toString();

        if (! @mkdir($attempt, 0775, true) && ! is_dir($attempt)) {
            throw new RuntimeException("Could not create assembly directory [{$attempt}].");
        }

        try {
            $joined = $attempt.'/joined.pcm';
            $joinedHandle = fopen($joined, 'wb');

            if ($joinedHandle === false) {
                throw new RuntimeException('Could not open the joined sample file.');
            }

            $mapParts = [];
            $axisStart = 0;

            foreach ($parts as $index => $part) {
                $pcm = $attempt.'/part-'.$part->ordinal.'.pcm';
                $this->run([
                    $this->ffmpeg(), '-v', 'error', '-nostdin', '-y',
                    '-i', $part->absolutePath,
                    '-map', '0:'.$capabilities[$index]->audioStreamIndex, '-vn',
                    '-ar', (string) $sampleRate, '-ac', (string) $channels,
                    '-f', 's16le', '-c:a', 'pcm_s16le', $pcm,
                ], "decode part {$part->ordinal} [{$part->sourceKey}]");

                $bytes = filesize($pcm);
                $frameBytes = $channels * self::BYTES_PER_SAMPLE;

                if ($bytes === false || $bytes === 0 || $bytes % $frameBytes !== 0) {
                    throw new RuntimeException("Part {$part->ordinal} [{$part->sourceKey}] decoded to no whole samples.");
                }

                $samples = intdiv($bytes, $frameBytes);
                $partHandle = fopen($pcm, 'rb');

                if ($partHandle === false || stream_copy_to_stream($partHandle, $joinedHandle) !== $bytes) {
                    throw new RuntimeException("Part {$part->ordinal} [{$part->sourceKey}] could not be joined.");
                }

                fclose($partHandle);
                unlink($pcm);

                $mapParts[] = [
                    'ordinal' => $part->ordinal,
                    'source_key' => $part->sourceKey,
                    'sha256' => $part->sha256,
                    'bytes' => $part->bytes,
                    'decoded_samples' => $samples,
                    'source_sample_rate' => $capabilities[$index]->audioSampleRate,
                    'axis_start_sample' => $axisStart,
                    'axis_end_sample' => $axisStart + $samples,
                ];
                $axisStart += $samples;
            }

            fclose($joinedHandle);

            $flac = $attempt.'/working.flac';
            $this->run([
                $this->ffmpeg(), '-v', 'error', '-nostdin', '-y',
                '-f', 's16le', '-ar', (string) $sampleRate, '-ac', (string) $channels, '-i', $joined,
                '-c:a', 'flac', $flac,
            ], 'write the working source');

            $readBack = $attempt.'/read-back.pcm';
            $this->run([
                $this->ffmpeg(), '-v', 'error', '-nostdin', '-y', '-i', $flac,
                '-map', '0:a:0', '-f', 's16le', '-c:a', 'pcm_s16le', $readBack,
            ], 'decode the working source back');

            if (filesize($readBack) !== filesize($joined) || hash_file('sha256', $readBack) !== hash_file('sha256', $joined)) {
                throw new RuntimeException('The working source does not decode back to the samples its parts decoded to.');
            }

            unlink($readBack);
            unlink($joined);

            $sha256 = hash_file('sha256', $flac);
            $size = filesize($flac);

            if (! is_string($sha256) || $size === false) {
                throw new RuntimeException('The working source could not be read back.');
            }

            if (! rename($flac, $outputPath)) {
                throw new RuntimeException("Could not place the working source at [{$outputPath}].");
            }

            return [
                'map' => new ServiceSourceMap($mapParts, $sampleRate, $channels, $axisStart, $sha256, $size),
                'working_path' => $outputPath,
            ];
        } finally {
            foreach (glob($attempt.'/*') ?: [] as $leftover) {
                @unlink($leftover);
            }

            @rmdir($attempt);
        }
    }

    private function verifyBytes(ServiceSourcePart $part): void
    {
        if (! is_file($part->absolutePath) || ! is_readable($part->absolutePath)) {
            throw new RuntimeException("Part {$part->ordinal} [{$part->sourceKey}] is not a readable file.");
        }

        if (filesize($part->absolutePath) !== $part->bytes) {
            throw new RuntimeException("Part {$part->ordinal} [{$part->sourceKey}] is not the approved size.");
        }

        if (hash_file('sha256', $part->absolutePath) !== $part->sha256) {
            throw new RuntimeException("Part {$part->ordinal} [{$part->sourceKey}] does not have the approved sha256.");
        }
    }

    /**
     * @param  list<string>  $command
     */
    private function run(array $command, string $what): void
    {
        $process = new Process($command);
        $process->setTimeout(3600);
        $process->run();

        if (! $process->isSuccessful()) {
            throw new RuntimeException("Could not {$what}: ".trim($process->getErrorOutput()));
        }
    }

    private function ffmpeg(): string
    {
        return (string) config('media-processing.ffmpeg.ffmpeg_path', '/usr/bin/ffmpeg');
    }
}
