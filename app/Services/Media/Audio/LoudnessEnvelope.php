<?php

declare(strict_types=1);

namespace App\Services\Media\Audio;

use Illuminate\Support\Facades\Process;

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
            $decibels = is_numeric($level) ? max((float) self::FLOOR_DB, min(0.0, (float) $level)) : (float) self::FLOOR_DB;
            $bytes .= chr((int) round(($decibels - self::FLOOR_DB) * self::SCALE));
        }

        return $bytes;
    }
}
