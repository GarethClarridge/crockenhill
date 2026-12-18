<?php

declare(strict_types=1);

namespace Tests\Unit\Services\ChurchService;

use App\Services\ChurchService\SongEndOutro;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A song ends once its sound has died away (journey 4, heard 12-13 and 12-14). The fixture holds the banked
 * separation for the last 8 s before each heard end, read with no media or database access.
 *
 * "Song Sound End" (12-13) cut 0.3 s after the last sound above −50 dB with a 0.5 s fade: every end over near
 * silence was heard better, but a held last note or word dying through −50 dB was clipped (1648, 1030, 2484) and
 * a short fade over a natural decay was "too sudden" (336104). "Song Sound End 2" (12-14) heard the rule below at
 * the 25 ends it moves that were not yet heard there: 22 better, 3 either, none worse.
 */
class SongEndSoundDiesAwayTest extends TestCase
{
    /** @var array<string, array<string, mixed>>|null */
    private static ?array $rows = null;

    /** @return array<string, array{string}> */
    public static function heardAtTheRulesEnd(): array
    {
        return array_map(static fn (array $row): array => [$row['key']],
            array_filter(self::rows(), static fn (array $row): bool => $row['page'] === 'sound-end-2'));
    }

    /**
     * Each end heard at this rule's point keeps the cut and fade that were heard.
     */
    #[Test]
    #[DataProvider('heardAtTheRulesEnd')]
    public function an_end_heard_at_the_rules_point_is_placed_there(string $key): void
    {
        $row = self::rows()[$key];
        $ending = (new SongEndOutro)->whereTheSoundDiesAway($row['stems'], $row['cut'], $row['voice_removal_from']);

        $this->assertNotNull($ending);
        $this->assertEqualsWithDelta($row['heard']['cut'], $ending['time'], 0.011);
        $this->assertEqualsWithDelta($row['heard']['fade'], $ending['fade_out'], 0.011);
    }

    /**
     * 336104, 1030 and 2484 were heard better uncut: a held last note or word that dies away through −50 dB
     * is still sound, so the end does not move. 1648's held note is the fourth; its end was heard again on the
     * second page, after the note had died away.
     */
    #[Test]
    public function an_end_whose_last_note_is_still_dying_away_does_not_move(): void
    {
        foreach (['18429/336104', '978/1030', '1198/2484'] as $key) {
            $row = self::rows()[$key];

            $this->assertSame('a', $row['answer'], $key);
            $this->assertNull((new SongEndOutro)->whereTheSoundDiesAway($row['stems'], $row['cut'], $row['voice_removal_from']), $key);
        }
    }

    /**
     * Ends over near silence heard better cut 0.3 s after the last sound above −50 dB land within 0.2 s of it:
     * that sound fell straight to below −65 dB.
     */
    #[Test]
    public function an_end_over_near_silence_moves_to_where_the_sound_stopped(): void
    {
        foreach (['1038/4805', '1080/174347', '1241/2994'] as $key) {
            $row = self::rows()[$key];
            $ending = (new SongEndOutro)->whereTheSoundDiesAway($row['stems'], $row['cut'], $row['voice_removal_from']);

            $this->assertSame('b', $row['answer'], $key);
            $this->assertNotNull($ending, $key);
            $this->assertEqualsWithDelta($row['heard']['cut'], $ending['time'], 0.2, $key);
        }
    }

    /**
     * Voice the plan already takes out is not sound that holds the end open; voice it keeps is.
     */
    #[Test]
    public function only_voice_that_is_kept_holds_the_end_open(): void
    {
        $stems = $this->stems(instruments: [...array_fill(0, 30, -30.0), ...array_fill(0, 50, -90.0)],
            voice: [...array_fill(0, 30, -30.0), ...array_fill(0, 50, -40.0)]);

        $this->assertNull((new SongEndOutro)->whereTheSoundDiesAway($stems, 108.0, null));
        $ending = (new SongEndOutro)->whereTheSoundDiesAway($stems, 108.0, 103.0);
        $this->assertNotNull($ending);
        $this->assertEqualsWithDelta(103.3, $ending['time'], 1e-6);
        $this->assertEqualsWithDelta(0.5, $ending['fade_out'], 1e-6);
    }

    /**
     * A sound shorter than 0.6 s after the song has died away does not hold the end open (1012 §1289: "a silent gap
     * and then come back for a split second").
     */
    #[Test]
    public function a_short_burst_after_the_song_does_not_hold_the_end_open(): void
    {
        $instruments = [...array_fill(0, 30, -30.0), ...array_fill(0, 50, -90.0)];
        array_splice($instruments, 45, 3, [-35.0, -35.0, -35.0]);
        $ending = (new SongEndOutro)->whereTheSoundDiesAway($this->stems($instruments), 108.0, null);

        $this->assertNotNull($ending);
        $this->assertEqualsWithDelta(103.3, $ending['time'], 1e-6);
    }

    /**
     * The fade follows the sound's decay: it starts where the sound last held above −50 dB.
     */
    #[Test]
    public function the_fade_runs_from_the_last_audible_sound_to_the_cut(): void
    {
        $decay = array_map(static fn (int $frame): float => -45.0 - $frame, range(0, 19));
        $ending = (new SongEndOutro)->whereTheSoundDiesAway($this->stems([...array_fill(0, 30, -30.0), ...$decay, ...array_fill(0, 30, -90.0)]), 108.0, null);

        $this->assertNotNull($ending);
        $this->assertEqualsWithDelta(105.3, $ending['time'], 1e-6, 'the sound holds at −65 dB until 105.0 s');
        $this->assertEqualsWithDelta(1.7, $ending['fade_out'], 1e-6, 'from 103.6 s, where the sound last held at −50 dB');
    }

    /**
     * An end that would move by 0.3 s or less stays where it is.
     */
    #[Test]
    public function an_end_that_would_barely_move_stays(): void
    {
        $this->assertNull((new SongEndOutro)->whereTheSoundDiesAway($this->stems([...array_fill(0, 78, -30.0), -90.0, -90.0]), 108.0, null));
        $this->assertNull((new SongEndOutro)->whereTheSoundDiesAway($this->stems(array_fill(0, 80, -90.0)), 108.0, null), 'no sound at all');
    }

    /**
     * Stems from 100.0 s in 0.1 s frames.
     *
     * @param  list<float>  $instruments
     * @param  list<float>|null  $voice
     * @return array{start: float, frame_seconds: float, voice_db: list<float>, instruments_db: list<float>, instruments: array{disk: string, path: string}}
     */
    private function stems(array $instruments, ?array $voice = null): array
    {
        return ['start' => 100.0, 'frame_seconds' => 0.1, 'voice_db' => $voice ?? array_fill(0, count($instruments), -100.0),
            'instruments_db' => $instruments, 'instruments' => ['disk' => 'service_artifacts', 'path' => 'song-end-stems/test.flac']];
    }

    /** @return array<string, array<string, mixed>> The latest page's row for each end */
    private static function rows(): array
    {
        if (self::$rows === null) {
            $raw = gzdecode((string) file_get_contents(__DIR__.'/../../../Fixtures/ChurchService/song-end-sound-dies-away.json.gz'));
            self::$rows = [];
            foreach (json_decode((string) $raw, true, flags: JSON_THROW_ON_ERROR) as $row) {
                if (! isset(self::$rows[$row['key']]) || $row['page'] === 'sound-end-2') {
                    self::$rows[$row['key']] = $row;
                }
            }
        }

        return self::$rows;
    }
}
