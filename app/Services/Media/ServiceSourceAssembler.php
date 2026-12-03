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

    /** Level, in dBFS over a 20 ms window, at or below which a stretch at a join counts as silence. */
    private const float SILENCE_DBFS = -45.0;

    private const float WINDOW_SECONDS = 0.02;

    /** The most of either side of a join that is looked at for silence. */
    private const float MAX_SCAN_SECONDS = 120.0;

    /** Silence kept on each side of a join, so the speech still pauses where the tape was turned. */
    private const float KEPT_SECONDS = 0.25;

    /** Silence at a join, both sides together, past which it is cut. A shorter pause is left as recorded. */
    private const float CUT_ABOVE_SECONDS = 1.5;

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
            $silences = [];
            $frameBytes = $channels * self::BYTES_PER_SAMPLE;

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
                $silences[$index] = [
                    'pcm' => $pcm,
                    'samples' => $samples,
                    'head' => $this->silentFrames($pcm, $frameBytes, $sampleRate, $samples, tail: false),
                    'tail' => $this->silentFrames($pcm, $frameBytes, $sampleRate, $samples, tail: true),
                ];
            }

            $trims = $this->trims($silences, $sampleRate);

            foreach ($parts as $index => $part) {
                $pcm = $silences[$index]['pcm'];
                $samples = $silences[$index]['samples'];
                [$headTrim, $tailTrim] = $trims[$index];
                $kept = $samples - $headTrim - $tailTrim;
                $partHandle = fopen($pcm, 'rb');

                if ($partHandle === false || fseek($partHandle, $headTrim * $frameBytes) !== 0
                    || stream_copy_to_stream($partHandle, $joinedHandle, $kept * $frameBytes) !== $kept * $frameBytes) {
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
                    'trimmed_head_samples' => $headTrim,
                    'trimmed_tail_samples' => $tailTrim,
                    'source_sample_rate' => $capabilities[$index]->audioSampleRate,
                    'axis_start_sample' => $axisStart,
                    'axis_end_sample' => $axisStart + $kept,
                ];
                $axisStart += $kept;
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

    /**
     * How much of each part's head and tail to drop. Tape sides are turned over mid-recording, so the
     * silence on either side of a join can run to many seconds and sit in the middle of a sentence. When
     * the two together pass {@see self::CUT_ABOVE_SECONDS}, each side keeps a quarter second and loses the
     * rest. The first part's head and the last part's tail are not joins and are never touched, and a part
     * that is nothing but silence is left whole.
     *
     * @param  array<int, array{pcm: string, samples: int, head: int, tail: int}>  $silences
     * @return array<int, array{0: int, 1: int}> head and tail frames to drop, per part
     */
    private function trims(array $silences, int $sampleRate): array
    {
        $trims = [];
        $kept = (int) round(self::KEPT_SECONDS * $sampleRate);
        $threshold = (int) round(self::CUT_ABOVE_SECONDS * $sampleRate);
        $last = array_key_last($silences);

        $heads = array_fill_keys(array_keys($silences), 0);
        $tails = $heads;

        foreach ($silences as $index => $silence) {
            if ($index === $last) {
                continue;
            }

            $next = $silences[$index + 1];

            if ($threshold >= $silence['tail'] + $next['head']
                || $silence['tail'] >= $silence['samples'] || $next['head'] >= $next['samples']) {
                continue;
            }

            $tails[$index] = max(0, $silence['tail'] - $kept);
            $heads[$index + 1] = max(0, $next['head'] - $kept);
        }

        foreach (array_keys($silences) as $index) {
            $trims[$index] = [$heads[$index], $tails[$index]];
        }

        return $trims;
    }

    /**
     * The frames of silence at one end of a decoded part, counted in 20 ms windows from that end until one
     * is louder than {@see self::SILENCE_DBFS}, looking no further than {@see self::MAX_SCAN_SECONDS}.
     */
    private function silentFrames(string $pcm, int $frameBytes, int $sampleRate, int $samples, bool $tail): int
    {
        $frameBytes = max(1, $frameBytes);
        $window = max(1, (int) round(self::WINDOW_SECONDS * $sampleRate));
        $limit = min($samples, (int) round(self::MAX_SCAN_SECONDS * $sampleRate));
        $handle = fopen($pcm, 'rb');

        if ($handle === false) {
            throw new RuntimeException("Could not read [{$pcm}] to find the silence at its edge.");
        }

        $floor = 32768.0 * (10 ** (self::SILENCE_DBFS / 20.0));
        $silent = 0;

        try {
            while ($silent + $window <= $limit) {
                $startFrame = $tail ? $samples - $silent - $window : $silent;

                if (fseek($handle, $startFrame * $frameBytes) !== 0) {
                    break;
                }

                $bytes = (string) fread($handle, $window * $frameBytes);
                $values = unpack('s*', $bytes);

                if ($values === false || $values === []) {
                    break;
                }

                $sum = 0.0;

                foreach ($values as $value) {
                    $sum += $value * $value;
                }

                if (sqrt($sum / count($values)) > $floor) {
                    break;
                }

                $silent += $window;
            }
        } finally {
            fclose($handle);
        }

        return $silent;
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
