<?php

declare(strict_types=1);

namespace App\Services\Media\Audio;

use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * A recording's loudness as one byte per 100 ms (video plan W19, check 1): the RMS level of each
 * 100 ms window in decibels, floored at {@see self::FLOOR_DB} and scaled to 0..252, so an hour is
 * 36 KB. Compared by {@see SharedAudioMatcher}; it holds no speech and cannot be played back.
 */
class LoudnessEnvelope
{
    public const int VERSION = 1;

    public const int FLOOR_DB = -90;

    private const float SCALE = 2.8;

    /**
     * @param  array{disk: string, path: string}  $located
     */
    public function fromStorage(array $located): ?string
    {
        if (config("filesystems.disks.{$located['disk']}.driver") === 'local') {
            return $this->fromFile(Storage::disk($located['disk'])->path($located['path']));
        }

        $copy = 'temp/loudness-fingerprint/'.Str::uuid().'.src';
        $local = Storage::disk('local');
        $stream = Storage::disk($located['disk'])->readStream($located['path']);

        if (! is_resource($stream)) {
            return null;
        }

        try {
            $local->makeDirectory(dirname($copy));
            if (! $local->writeStream($copy, $stream)) {
                return null;
            }

            return $this->fromFile($local->path($copy));
        } finally {
            fclose($stream);
            $local->delete($copy);
        }
    }

    /**
     * @return string|null one byte per 100 ms, or null when ffmpeg could not read the file
     */
    public function fromFile(string $absolutePath): ?string
    {
        $result = Process::timeout(900)->run([
            'ffmpeg', '-v', 'error', '-nostats', '-i', $absolutePath, '-vn', '-ac', '1',
            '-af', 'aresample=4000,asetnsamples=n=400:p=0,astats=metadata=1:reset=1,ametadata=print:key=lavfi.astats.Overall.RMS_level:file=-',
            '-f', 'null', '-',
        ]);

        if ($result->failed()) {
            return null;
        }

        preg_match_all('/lavfi\.astats\.Overall\.RMS_level=(\S+)/', $result->output(), $levels);

        if ($levels[1] === []) {
            return null;
        }

        $bytes = '';
        foreach ($levels[1] as $level) {
            $bytes .= $this->byte(is_numeric($level) ? (float) $level : null);
        }

        return $bytes;
    }

    /**
     * The same scale read from a span of a run's RMS log ({@see VideoSegmentationService::generateRmsLog()}:
     * one `astats` level per decoded frame, about 23 ms at 8 kHz), so a section is measured with no
     * further ffmpeg pass. Each 100 ms window is the power average of the frames that start in it,
     * which for equal frames is the window's own RMS; a window with no frame, or only digital
     * silence, is the floor.
     *
     * @return string one byte per 100 ms from $from to $to
     */
    public function fromRmsLog(string $rmsLog, float $from, float $to): string
    {
        $windows = max(0, (int) floor(($to - $from) * 10 + 1e-9));
        $power = array_fill(0, $windows, 0.0);
        $frames = array_fill(0, $windows, 0);

        preg_match_all('/pts_time:(\d+(?:\.\d+)?)\s*\n\s*lavfi\.astats\.Overall\.RMS_level=(\S+)/', $rmsLog, $rows, PREG_SET_ORDER);

        foreach ($rows as [, $time, $level]) {
            $window = (int) floor(((float) $time - $from) * 10 + 1e-9);

            if ($window < 0 || $window >= $windows) {
                continue;
            }

            $frames[$window]++;

            if (is_numeric($level)) {
                $power[$window] += 10 ** ((float) $level / 10);
            }
        }

        $bytes = '';
        for ($i = 0; $i < $windows; $i++) {
            $mean = $frames[$i] > 0 ? $power[$i] / $frames[$i] : 0.0;
            $bytes .= $this->byte($mean > 0.0 ? 10 * log10($mean) : null);
        }

        return $bytes;
    }

    private function byte(?float $decibels): string
    {
        $clamped = $decibels === null ? (float) self::FLOOR_DB : max((float) self::FLOOR_DB, min(0.0, $decibels));

        return chr((int) round(($clamped - self::FLOOR_DB) * self::SCALE));
    }
}
