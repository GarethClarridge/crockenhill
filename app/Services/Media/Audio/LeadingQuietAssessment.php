<?php

declare(strict_types=1);

namespace App\Services\Media\Audio;

/**
 * Where a cut's voice really begins, from the level log, so a cut that opens on a long near-silent stretch
 * can start just ahead of the voice instead. See `media-processing.leading_quiet`.
 */
class LeadingQuietAssessment
{
    /**
     * @param  list<array{time: float, rms: float}>  $rms  one entry per level window, in time order
     * @param  list<array{start: float, end: float, text?: string}>  $cues  the transcript's cues
     * @param  list<array{0: float, 1: float}>  $untranscribed  Speech the classifier heard and nobody could transcribe, which has no cue
     * @return array{decision: 'trimmed'|'none'|'words_in_quiet'|'untranscribed_speech_in_quiet'|'no_levels', original_start: float, new_start: float|null, lead_seconds: float|null, first_sound_seconds: float|null, speech_level_db: float|null, floor_db: float|null}
     */
    public function assess(array $rms, float $spanStart, float $spanEnd, array $cues, array $untranscribed = []): array
    {
        $below = (float) config('media-processing.leading_quiet.below_speech_db', 12.0);
        $maxLead = (float) config('media-processing.leading_quiet.max_lead_seconds', 3.0);
        $keep = (float) config('media-processing.leading_quiet.keep_before_seconds', 1.0);
        $window = (float) config('media-processing.leading_quiet.speech_window_seconds', 300.0);

        $levels = [];

        foreach ($rms as $sample) {
            if ($sample['time'] >= $spanStart && $sample['time'] < min($spanEnd, $spanStart + $window)) {
                $levels[] = ['time' => $sample['time'], 'rms' => max(-120.0, $sample['rms'])];
            }
        }

        $result = ['decision' => 'no_levels', 'original_start' => $spanStart, 'new_start' => null, 'lead_seconds' => null,
            'first_sound_seconds' => null, 'speech_level_db' => null, 'floor_db' => null];

        if (count($levels) < 20) {
            return $result;
        }

        $sorted = array_column($levels, 'rms');
        sort($sorted);
        $speech = $sorted[(int) floor(0.75 * (count($sorted) - 1))];
        $floor = $speech - $below;
        $result['speech_level_db'] = round($speech, 2);
        $result['floor_db'] = round($floor, 2);

        $firstSound = null;

        for ($i = 0, $n = count($levels); $i < $n; $i++) {
            if ($levels[$i]['rms'] <= $floor) {
                continue;
            }

            $above = 0;

            for ($j = $i; $j < min($n, $i + 5); $j++) {
                $above += $levels[$j]['rms'] > $floor ? 1 : 0;
            }

            if ($above >= 4) {
                $firstSound = $levels[$i]['time'];

                break;
            }
        }

        $result['decision'] = 'none';

        if ($firstSound === null) {
            return $result;
        }

        $lead = $firstSound - $spanStart;
        $result['first_sound_seconds'] = round($firstSound, 3);
        $result['lead_seconds'] = round($lead, 3);

        if ($lead <= $maxLead) {
            return $result;
        }

        $newStart = $firstSound - $keep;

        // Words the transcript puts wholly inside the stretch that would go are never cut away on level alone.
        if (array_any($cues, static fn (array $cue): bool => $cue['start'] >= $spanStart && $cue['end'] <= $newStart)) {
            $result['decision'] = 'words_in_quiet';

            return $result;
        }

        // Nor is speech with no words, which may be only too quiet to decode: none of it may go.
        if (array_any($untranscribed, static fn (array $speech): bool => $speech[1] > $spanStart && $speech[0] < $newStart)) {
            $result['decision'] = 'untranscribed_speech_in_quiet';

            return $result;
        }

        $result['decision'] = 'trimmed';
        $result['new_start'] = round($newStart, 3);

        return $result;
    }
}
