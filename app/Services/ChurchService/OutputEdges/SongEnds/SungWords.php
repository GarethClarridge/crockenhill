<?php

declare(strict_types=1);

namespace App\Services\ChurchService\OutputEdges\SongEnds;

use App\Enums\SoundClass;
use App\Services\ChurchService\OutputEdges\EdgeTimings;
use App\Services\Media\Audio\AudioTimeline;

/** Whether decoded words are sung, and where the singing at a song's end stops. */
class SungWords
{
    /**
     * How far before a song's end its singing may stop and speech start inside the section: the
     * window around the end reaches back over the cues touching it (1028 §1400's benediction
     * started 29 s before it, 1108 §1896's "Thank you, Aled" 15 s).
     */
    private const SONG_END_INSIDE_REACH = 30.0;

    /**
     * A plausible word the song itself sang: in a window holding music, when the timeline says.
     *
     * @param  array{start: float, end: float, word: string}  $word
     */
    public function isSung(array $word, ?AudioTimeline $timeline): bool
    {
        if ($word['end'] - $word['start'] > EdgeTimings::LONGEST_HEARD_WORD) {
            return false;
        }

        $window = $timeline?->windowAt(($word['start'] + $word['end']) / 2);

        return $timeline === null || ($window !== null && $timeline->windows[$window]['music'] >= AudioTimeline::MUSIC_CUTOFF);
    }

    /**
     * Where the classifier hears a song's singing stop for good before speech: the start of the
     * last window holding music before the first window of speech alone, when no window of music
     * alone follows that speech up to the song's end. Null without a timeline, or when no speech
     * follows the singing within reach. `speech_by` is the end of the first window holding speech
     * after the singing: no onset can lie later. `speech_alone_from` is that window's start when it
     * holds speech alone. `inside` says that window starts before the
     * song's end: only then may silence inside the section end the song, since a second of quiet
     * before a final chord is not its end (1112 §3739, ruled right at 1984.26).
     *
     * @return array{from: float, speech_by: float, speech_alone_from: float|null, inside: bool}|null
     */
    public function singingStops(?AudioTimeline $timeline, float $end): ?array
    {
        if ($timeline === null) {
            return null;
        }

        $last = $timeline->windowCount() - 1;
        $low = $timeline->windowAt(max(0.0, $end - self::SONG_END_INSIDE_REACH));
        $high = $timeline->windowAt($end + EdgeTimings::SONG_END_REACH) ?? $last;
        $atEnd = $timeline->windowAt($end) ?? $last;

        if ($low === null || $last < 0) {
            return null;
        }

        for ($speech = $low; $speech <= $high; $speech++) {
            if ($timeline->classOf($speech) !== SoundClass::Speech) {
                continue;
            }

            $resumes = false;

            for ($later = $speech + 1; $later <= $atEnd; $later++) {
                $resumes = $resumes || $timeline->classOf($later) === SoundClass::Music;
            }

            if ($resumes) {
                continue;
            }

            $music = null;

            for ($earlier = $speech - 1; $earlier >= $low && $music === null; $earlier--) {
                $music = $timeline->windows[$earlier]['music'] >= AudioTimeline::MUSIC_CUTOFF ? $earlier : null;
            }

            if ($music === null) {
                return null;
            }

            $first = $music;

            while ($timeline->windows[$first]['speech'] < AudioTimeline::SPEECH_CUTOFF) {
                $first++;
            }

            return ['from' => $timeline->windows[$music]['start'], 'speech_by' => $timeline->windows[$first]['end'],
                'speech_alone_from' => $timeline->classOf($first) === SoundClass::Speech ? $timeline->windows[$first]['start'] : null,
                'inside' => $timeline->windows[$first]['start'] < $end];
        }

        return null;
    }
}
