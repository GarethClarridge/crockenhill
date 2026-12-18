<?php

declare(strict_types=1);

namespace Tests\Unit\Services\ChurchService;

use App\Services\ChurchService\SongEndOutro;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The two checks that replace the trailing-content hold (journey 4 step 5, 12-15): talking left in the clip and
 * singing past the cut. The fixture holds the banked separation for 10 s before and 6 s after each end, at the cut
 * that was heard, read with no media or database access: the 12-12 Song Tail Check, where the old hold was wrong on
 * 12 of 20, and the three ends heard keeping speech at today's cut (939, 2500, 4616).
 */
class SongEndHeardAtTheCutTest extends TestCase
{
    /** @var array<string, array<string, mixed>>|null */
    private static ?array $rows = null;

    /** @return array<string, array{string}> */
    public static function heardRight(): array
    {
        return array_map(static fn (array $row): array => [$row['key']],
            array_filter(self::rows(), static fn (array $row): bool => $row['answer'] === 'right'));
    }

    /** Each end heard right at its cut raises neither check. */
    #[Test]
    #[DataProvider('heardRight')]
    public function an_end_heard_right_is_not_held(string $key): void
    {
        $row = self::rows()[$key];
        $outro = new SongEndOutro;

        $this->assertNull($outro->talkingInTheClip($row['stems'], $row['cut'], $row['voice_removal_from']));
        $this->assertLessThan(SongEndOutro::SINGING_PAST_THE_CUT, $outro->singingPastTheCut($row['stems'], $row['cut']));
    }

    /** 939, 2500 and 4616 were heard keeping speech at the cut ("Let's remain standing as we sing"). */
    #[Test]
    public function talking_heard_in_the_clip_is_found(): void
    {
        foreach ([['939', 893.015], ['2500', 966.888], ['4616', 4354.46]] as [$key, $talking]) {
            $row = self::rows()[$key];

            $this->assertSame('inward', $row['expect'], (string) $key);
            $this->assertEqualsWithDelta($talking, (new SongEndOutro)->talkingInTheClip($row['stems'], $row['cut'], $row['voice_removal_from']), 0.001, (string) $key);
        }
    }

    /**
     * 936 and 4623 were heard with a word left under the fade and kept: the plan already takes the voice out
     * before it returns, so what is heard is bleed through the instruments, not talking the clip leaves in.
     */
    #[Test]
    public function talking_the_plan_already_takes_out_is_not_held(): void
    {
        foreach (['936', '4623'] as $key) {
            $row = self::rows()[$key];

            $this->assertSame('keep', $row['expect'], (string) $key);
            $this->assertNotNull($row['voice_removal_from'], (string) $key);
            $this->assertNull((new SongEndOutro)->talkingInTheClip($row['stems'], $row['cut'], $row['voice_removal_from']), (string) $key);
        }
    }

    /** 4652: "the actual singing is cut short. It needs an extra 7 seconds or so". */
    #[Test]
    public function singing_cut_short_is_found(): void
    {
        $row = self::rows()['4652'];

        $this->assertEqualsWithDelta(3.1, (new SongEndOutro)->singingPastTheCut($row['stems'], $row['cut']), 0.001);
    }

    /**
     * 3779 and 4786 lose 1.5–2 s of a dying outro, heard "not a disaster" and "not a big problem". Neither check
     * reads that, by decision: an outro check would mostly fire on ends heard fine (22 of 39 on 12-15).
     */
    #[Test]
    public function an_outro_cut_a_second_or_two_short_is_not_held(): void
    {
        foreach (['3779', '4786'] as $key) {
            $row = self::rows()[$key];
            $outro = new SongEndOutro;

            $this->assertSame('outward', $row['expect'], (string) $key);
            $this->assertNull($outro->talkingInTheClip($row['stems'], $row['cut'], $row['voice_removal_from']), (string) $key);
            $this->assertLessThan(SongEndOutro::SINGING_PAST_THE_CUT, $outro->singingPastTheCut($row['stems'], $row['cut']), (string) $key);
        }
    }

    /** A singer's next line rises like talking, but over the accompaniment at the song's level. */
    #[Test]
    public function a_voice_rising_over_the_music_is_singing_not_talking(): void
    {
        $quietThenVoice = [...array_fill(0, 75, -30.0), ...array_fill(0, 15, -80.0), ...array_fill(0, 10, -30.0)];

        $overTheMusic = ['start' => 0.0, 'frame_seconds' => 0.1, 'voice_db' => $quietThenVoice, 'instruments_db' => array_fill(0, 100, -25.0)];
        $overSilence = [...$overTheMusic, 'instruments_db' => [...array_fill(0, 75, -25.0), ...array_fill(0, 25, -60.0)]];

        $this->assertNull((new SongEndOutro)->talkingInTheClip($overTheMusic, 10.0, null));
        $this->assertEqualsWithDelta(9.0, (new SongEndOutro)->talkingInTheClip($overSilence, 10.0, null), 0.001);
        $this->assertNull((new SongEndOutro)->talkingInTheClip($overSilence, 10.0, 8.8), 'Voice the plan takes out is not left in the clip.');
    }

    /** Speech after the song has no accompaniment under it, so it is not singing past the cut. */
    #[Test]
    public function speech_after_the_cut_is_not_singing(): void
    {
        $stems = ['start' => 0.0, 'frame_seconds' => 0.1, 'voice_db' => array_fill(0, 150, -30.0),
            'instruments_db' => [...array_fill(0, 100, -25.0), ...array_fill(0, 50, -60.0)]];

        $this->assertSame(0.0, (new SongEndOutro)->singingPastTheCut($stems, 10.0));
        $this->assertEqualsWithDelta(4.9, (new SongEndOutro)->singingPastTheCut([...$stems, 'instruments_db' => array_fill(0, 150, -25.0)], 10.0), 0.001);
    }

    /** @return array<string, array<string, mixed>> */
    private static function rows(): array
    {
        if (self::$rows === null) {
            $raw = gzdecode((string) file_get_contents(__DIR__.'/../../../Fixtures/song-end-heard-at-the-cut.json.gz'));
            self::$rows = array_column(json_decode((string) $raw, true, flags: JSON_THROW_ON_ERROR), null, 'key');
        }

        return self::$rows;
    }
}
