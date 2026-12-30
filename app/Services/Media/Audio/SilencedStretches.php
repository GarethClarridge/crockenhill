<?php

declare(strict_types=1);

namespace App\Services\Media\Audio;

use App\Exceptions\VideoProcessingException;
use Symfony\Component\Process\Process;

/**
 * Finds where the noise model all but silenced a part's sound, and puts the part's own sound back there.
 *
 * The model leaves a voice at its level or takes it for noise and removes it: over 9,881 windows of ten talks
 * and four sermons (2026-12-30) it lowered 95% by under 5 dB and most of the rest by 35 to 55, with 58 between 10 and 25. It does this
 * to voices away from the microphone, and to every pause, so a stretch found here is only a candidate:
 * {@see SpeechTreatmentChooser} puts one back when a transcriber heard words in it that the model lost.
 */
class SilencedStretches
{
    /** Levels are read ten times a second. */
    private const int FRAMES_PER_SECOND = 10;

    /** Rumble under the voice, which the model leaves in, would hide that the voice has gone. */
    private const string LEVEL_FILTERS = 'highpass=f=80,aresample=48000,asetnsamples=n=4800:p=0';

    /** A window's voice level is the one this share of it stays under. */
    private const float LOUD_SHARE = 0.9;

    /** Background that switches on and off is distracting, so it comes in and goes out slowly, outside the lost words. */
    private const float CROSSFADE_SECONDS = 1.5;

    /** Stretches nearer than this are put back as one, so the background stays between them (operator listening, 2026-12-30). */
    private const float JOIN_SECONDS = 5.0;

    /**
     * Every stretch of at least `$windowSeconds` whose loud moments the model lowered by `$lossDb` or more.
     *
     * @return list<array{start: float, end: float}> seconds from the part's start
     */
    public function find(string $original, string $treated, float $lossDb, float $windowSeconds): array
    {
        $before = $this->levels($original);
        $after = $this->levels($treated);
        $window = max(1, (int) round($windowSeconds * self::FRAMES_PER_SECOND));
        $last = min(count($before), count($after)) - $window;
        $stretches = [];

        for ($frame = 0; $frame <= $last; $frame += intdiv(self::FRAMES_PER_SECOND, 2)) {
            if ($this->loudLevel(array_slice($before, $frame, $window)) - $this->loudLevel(array_slice($after, $frame, $window)) < $lossDb) {
                continue;
            }

            $previous = array_key_last($stretches);

            if ($previous !== null && $frame <= $stretches[$previous][1]) {
                $stretches[$previous][1] = $frame + $window;
            } else {
                $stretches[] = [$frame, $frame + $window];
            }
        }

        // A window is found with a little kept sound at its edge, so each stretch is drawn in to where the loss begins and ends.
        $drawnIn = array_map(static function (array $stretch) use ($before, $after, $lossDb): array {
            [$from, $to] = $stretch;

            while ($from < $to - 1 && $lossDb > $before[$from] - $after[$from]) {
                $from++;
            }

            while ($to > $from + 1 && $lossDb > $before[$to - 1] - $after[$to - 1]) {
                $to--;
            }

            return ['start' => $from / self::FRAMES_PER_SECOND, 'end' => $to / self::FRAMES_PER_SECOND];
        }, $stretches);

        // Drawn in to much less than a window, it was a brief noise in a quiet stretch, not a voice.
        return array_values(array_filter($drawnIn, static fn (array $stretch): bool => self::LOUD_SHARE * $windowSeconds <= $stretch['end'] - $stretch['start']));
    }

    /**
     * The treated sound with `$original` faded in before each stretch and out after it, close stretches together. Both hold the same samples, and so does the output.
     *
     * @param  non-empty-list<array{start: float, end: float}>  $stretches
     */
    public function putBack(string $original, string $treated, array $stretches, string $output): string
    {
        $joined = [];

        foreach ($stretches as $stretch) {
            $start = $stretch['start'] - self::CROSSFADE_SECONDS / 2;
            $end = $stretch['end'] + self::CROSSFADE_SECONDS / 2;
            $previous = array_key_last($joined);

            if ($previous !== null && $start - $joined[$previous]['end'] < self::JOIN_SECONDS) {
                $joined[$previous]['end'] = $end;
            } else {
                $joined[] = ['start' => $start, 'end' => $end];
            }
        }

        $share = implode('+', array_map(static fn (array $stretch): string => sprintf(
            'clip(min(t-%1$.3F,%2$.3F-t)/%3$.3F+0.5,0,1)', $stretch['start'], $stretch['end'], self::CROSSFADE_SECONDS,
        ), $joined));
        $this->ffmpeg([
            '-y', '-i', $treated, '-i', $original, '-filter_complex',
            "[0:a]asetnsamples=n=240:p=0,volume='1-min(1,{$share})':eval=frame[treated];"
            ."[1:a]asetnsamples=n=240:p=0,volume='min(1,{$share})':eval=frame[original];"
            .'[treated][original]amix=inputs=2:normalize=0[out]',
            '-map', '[out]', '-ar', '48000', '-c:a', 'pcm_f32le', $output,
        ]);

        return $output;
    }

    /**
     * @return list<float> dB RMS, digital silence as −120
     */
    private function levels(string $path): array
    {
        $printed = $this->ffmpeg(['-i', $path, '-af', self::LEVEL_FILTERS
            .',astats=metadata=1:reset=1,ametadata=print:key=lavfi.astats.Overall.RMS_level:file=-', '-f', 'null', '-']);
        preg_match_all('/RMS_level=(\S+)/', $printed, $matches);

        if ($matches[1] === []) {
            throw new VideoProcessingException('The speech treatment check could not read the sound levels.');
        }

        return array_map(static fn (string $level): float => is_numeric($level) ? max(-120.0, (float) $level) : -120.0, $matches[1]);
    }

    /**
     * The level a voice reaches in the window: gaps between words do not lower it.
     *
     * @param  list<float>  $levels
     */
    private function loudLevel(array $levels): float
    {
        sort($levels);

        return $levels[(int) (self::LOUD_SHARE * (count($levels) - 1))];
    }

    /**
     * @param  list<string>  $arguments
     */
    private function ffmpeg(array $arguments): string
    {
        $process = new Process([(string) config('media-processing.ffmpeg.ffmpeg_path', '/usr/bin/ffmpeg'), '-v', 'error', '-nostdin', ...$arguments]);
        $process->setTimeout(1800);
        $process->run();

        if (! $process->isSuccessful()) {
            throw new VideoProcessingException('Speech treatment check failed: '.trim($process->getErrorOutput()));
        }

        return $process->getOutput();
    }
}
