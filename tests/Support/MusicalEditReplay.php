<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Services\ChurchService\SongMusicEdges;
use InvalidArgumentException;

/**
 * Project observations onto simple song edits only. Keeping the existing 0.2 s
 * editorial lead and requested fade isolates placement from a change of taste.
 * A proposal never authorises rendering, even when all timestamp checks pass.
 */
final class MusicalEditReplay
{
    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    public static function project(array $row): array
    {
        $plans = $row['baseline'];
        $holds = [];
        foreach ($row['attributed'] ?? [] as $key => $trace) {
            if (($row['ownership'][$key]['status'] ?? null) !== 'attributed' || ($row['types'][$key] ?? null) !== 'song') {
                throw new InvalidArgumentException('Unattributed observation');
            }
            $before = $plans[$key];
            $section = substr($key, strlen('section:'));
            if (isset($row['overrides'][$section])) {
                $holds[$key] = 'operator_override';

                continue;
            }
            if ($trace['status'] !== 'observed') {
                $holds[$key] = $trace['status'];

                continue;
            }
            if (count($before['segments'] ?? []) !== 1 || ! empty($before['audio_segments']) || ! empty($before['audio_voice_removal'])
                || isset($before['voice_removal']) || isset($before['fade_out']) || isset($before['reason'])) {
                $holds[$key] = 'unavailable_or_complex';

                continue;
            }
            $span = $before['segments'][0];
            $edit = MusicalBoundaryCandidate::edit($trace, 0.2, SongMusicEdges::TAIL, (float) ($before['audio_fade_out'] ?? 0.0));
            if ($edit === null || $edit['start'] >= $edit['end'] || $span['start_time'] >= $trace['decay'] || $span['end_time'] <= $trace['attack']) {
                $holds[$key] = 'incompatible_trace';

                continue;
            }
            $plans[$key]['segments'][0] = [...$span, 'start_time' => $edit['start'], 'end_time' => $edit['end']];
            if (isset($before['audio_fade_out'])) {
                $plans[$key]['audio_fade_out'] = $edit['fade'];
            }
        }
        $plans = RuledEndingPlanSnapshots::normalise($plans);
        // Compare both sets before reverting either proposal. Two songs can expand into
        // the same gap without either expansion touching its neighbour's old cut.
        $proposed = $plans;
        foreach ($proposed as $key => $plan) {
            if ($plan === $row['baseline'][$key]) {
                continue;
            }
            $span = $plan['segments'][0];
            foreach ([$row['baseline'], $proposed] as $outputs) {
                foreach ($outputs as $other => $neighbour) {
                    if ($key === $other) {
                        continue;
                    }
                    foreach ([...($neighbour['segments'] ?? []), ...($neighbour['audio_segments'] ?? [])] as $part) {
                        if ($span['start_time'] < $part['end_time'] && $span['end_time'] > $part['start_time']) {
                            $plans[$key] = $row['baseline'][$key];
                            $holds[$key] = 'overlap';
                            break 3;
                        }
                    }
                }
            }
        }
        $comparison = EdgeReplayReport::compare($row['baseline'], $plans);
        $row['comparison']['music'] = $comparison;
        $row['changed_plans']['music'] = array_intersect_key($plans, $comparison['changes']);
        $row['music_holds'] = $holds;
        $row['candidates'][self::class] = hash_file('sha256', __FILE__);

        return $row;
    }
}
