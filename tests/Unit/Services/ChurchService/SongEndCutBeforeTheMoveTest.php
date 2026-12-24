<?php

declare(strict_types=1);

namespace Tests\Unit\Services\ChurchService;

use App\Services\ChurchService\CueSafeExtractionPlan;
use App\Services\ChurchService\OutputEdges\EdgeReason;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A rule that moves a song's end past its cut keeps the cut it replaced: the next item still starts
 * there, and the cut's evidence is prepared there, so its decodes and stems stay the same (E27, E30).
 */
class SongEndCutBeforeTheMoveTest extends TestCase
{
    /** @return array<string, array{string}> */
    public static function movesPastTheCut(): array
    {
        return ['agreed speech onset' => [EdgeReason::SongEndAgreedSpeechOnset->value], 'voice-track talking' => [EdgeReason::SongEndVoiceTrackTalking->value]];
    }

    #[Test]
    #[DataProvider('movesPastTheCut')]
    public function a_song_end_moved_past_its_cut_reads_as_the_cut_it_replaced(string $reason): void
    {
        $entry = ['edge' => 'end', 'time' => 1004.3, 'reason' => $reason, 'replaced' => ['time' => 1000.0, 'reason' => 'song_end_speech']];

        $cut = CueSafeExtractionPlan::cutBeforeTheMove($entry);

        $this->assertSame(1000.0, $cut['time']);
        $this->assertSame('song_end_speech', $cut['reason']);
        $this->assertSame('end', $cut['edge']);
    }

    /**
     * A song that ends where its sound died away (journey 4) keeps the cut it was planned at for the next item and
     * the evidence: a dip between two songs still places the next song's start.
     */
    #[Test]
    public function a_song_end_where_the_sound_died_away_reads_as_the_cut_it_replaced(): void
    {
        $entry = ['edge' => 'end', 'time' => 1569.8, 'reason' => 'song_change_dip', 'fade_out' => 0.8,
            'sound_died_away' => ['audible_until' => 1569.0, 'replaced_time' => 1571.5, 'replaced_fade_out' => null]];

        $cut = CueSafeExtractionPlan::cutBeforeTheMove($entry);

        $this->assertSame(1571.5, $cut['time']);
        $this->assertNull($cut['fade_out']);
        $this->assertSame('song_change_dip', $cut['reason']);
    }

    #[Test]
    public function a_song_end_where_the_sound_died_away_after_a_move_past_the_cut_reads_as_the_first_cut(): void
    {
        $entry = ['edge' => 'end', 'time' => 1002.0, 'reason' => EdgeReason::SongEndAgreedSpeechOnset->value, 'replaced' => ['time' => 1000.0, 'reason' => 'song_end_speech'],
            'sound_died_away' => ['audible_until' => 1001.4, 'replaced_time' => 1004.3, 'replaced_fade_out' => 1.5]];

        $this->assertSame(1000.0, CueSafeExtractionPlan::cutBeforeTheMove($entry)['time']);
    }

    #[Test]
    public function a_song_end_no_rule_moved_is_its_own_cut(): void
    {
        $entry = ['edge' => 'end', 'time' => 1000.0, 'reason' => EdgeReason::SongEndFade->value];

        $this->assertSame($entry, CueSafeExtractionPlan::cutBeforeTheMove($entry));
    }
}
