<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Tests\Support\MusicalEditReplay;

final class MusicalEditReplayTest extends TestCase
{
    #[Test]
    public function independent_extensions_into_the_same_gap_hold_both_songs(): void
    {
        $row = [];
        foreach ([5 => [1, 4, 1, 5.1], 6 => [6, 9, 5.2, 9]] as $id => [$start, $end, $attack, $decay]) {
            $key = 'section:'.$id;
            $row['types'][$key] = 'song';
            $row['baseline'][$key] = ['segments' => [['start_time' => $start, 'end_time' => $end]]];
            $row['ownership'][$key] = ['status' => 'attributed'];
            $row['attributed'][$key] = ['status' => 'observed', 'start_status' => 'observed', 'end_status' => 'observed', 'attack' => $attack, 'decay' => $decay, 'safe_from' => $attack - 0.2, 'safe_until' => $decay + 0.3];
        }
        $result = MusicalEditReplay::project($row);
        self::assertSame([], $result['comparison']['music']['listen']);
        self::assertSame(['section:5' => 'overlap', 'section:6' => 'overlap'], $result['music_holds']);
    }

    #[Test]
    public function a_fade_cannot_consume_the_decay_and_a_neighbour_blocks_extension(): void
    {
        $row = [
            'types' => ['section:5' => 'song'],
            'baseline' => ['section:5' => ['segments' => [['start_time' => 2.0, 'end_time' => 8.0]], 'audio_fade_out' => 1.5]],
            'ownership' => ['section:5' => ['status' => 'attributed']],
            'attributed' => ['section:5' => ['status' => 'observed', 'start_status' => 'observed', 'end_status' => 'observed', 'attack' => 1.0, 'decay' => 8.2, 'safe_from' => 0.9, 'safe_until' => 8.3]],
        ];
        $result = MusicalEditReplay::project($row);
        self::assertSame(['section:5'], $result['comparison']['music']['listen']);
        self::assertSame(['segments' => [['start_time' => 0.9, 'end_time' => 8.3]], 'audio_fade_out' => 0.1], $result['changed_plans']['music']['section:5']);
        self::assertSame($row['baseline'], $result['baseline']);
        $row['baseline']['sermon'] = ['segments' => [['start_time' => 8.25, 'end_time' => 12.0]]];
        self::assertSame('overlap', MusicalEditReplay::project($row)['music_holds']['section:5']);
        $row['overrides'][5] = ['end' => 8.0];
        self::assertSame('operator_override', MusicalEditReplay::project($row)['music_holds']['section:5']);
        self::assertSame([], MusicalEditReplay::project($row)['comparison']['music']['listen']);
    }
}
