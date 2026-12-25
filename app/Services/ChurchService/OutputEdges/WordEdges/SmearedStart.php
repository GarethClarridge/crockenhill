<?php

declare(strict_types=1);

namespace App\Services\ChurchService\OutputEdges\WordEdges;

use App\Services\ChurchService\OutputEdges\OutputEdgeEvidence;
use App\Services\ChurchService\OutputEdges\SoundLevels;
use App\Services\Media\Audio\AudioTimeline;

/** A start whose first word the decode drew out over silence, put just before its sound. */
class SmearedStart
{
    /** Allow for quiet opening words before the first strong speech frame (960, 1257). */
    private const SMEARED_START_SOUND_LEAD = 1.0;

    public function boundBySound(OutputEdgeEvidence $evidence, SoundLevels $levels, float $from, float $to): float
    {
        $samples = $levels->between($from, $to);
        if ($samples === []) {
            return $from;
        }

        $timeline = $evidence->timeline();
        foreach ($samples as $sample) {
            if ($sample['rms'] < $levels->threshold + SoundLevels::ONSET_HEARD_ABOVE) {
                continue;
            }
            if ($timeline === null || ($window = $timeline->windowAt($sample['time'])) === null
                || $timeline->windows[$window]['speech'] >= AudioTimeline::SPEECH_CUTOFF) {
                return max($from, $sample['time'] - self::SMEARED_START_SOUND_LEAD);
            }
        }

        return $to;
    }
}
