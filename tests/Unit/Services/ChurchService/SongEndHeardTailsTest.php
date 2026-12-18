<?php

declare(strict_types=1);

namespace Tests\Unit\Services\ChurchService;

use App\Services\ChurchService\SongEndOutro;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * Song ends heard on the 12-12 "Song Tail Check" page (journey 4), from their banked separations and the word
 * ownership the planner passed with them; no media or database access. Where an end kept speech, the operator
 * asked for the words to be taken out, never for an earlier cut, so every planned cut here stays where it is.
 */
class SongEndHeardTailsTest extends TestCase
{
    /**
     * 1300 §4642 ("keeps 'do please'"): the voice goes quiet at 1284.4 s and comes back at 1286.23 s ("do"),
     * running on into "please". Ownership placed the last sung word at 1286.53 s, inside that same stretch of
     * voice, so removal began 0.3 s after the talking. It now starts where the voice came back.
     */
    #[Test]
    public function talking_read_as_the_last_sung_word_is_taken_out_from_where_the_voice_came_back(): void
    {
        $row = $this->fixture('1300/4642');
        $ending = (new SongEndOutro)->ending($row['stems'], $row['onset'], $row['stems']['cut'], $row['ownership']);

        $this->assertNotNull($ending);
        $this->assertSame($row['today']['time'], $ending['time'], 'the cut does not move');
        $this->assertSame($row['today']['fade_out'], $ending['fade_out']);
        $this->assertEqualsWithDelta(1286.23, $ending['voice_removal']['from'], 0.001);
    }

    /**
     * Songs ending in silence, so the planner read no stems. 1274 §3430 ("includes 'please sit down'"): the voice
     * sits far below the singing through the instrumental outro, then rises to about −55 dB for the last 2.5 s.
     * 1075 §1725 ("ideally you wouldn't be able to hear 'please sit down'"): the talking runs −55 to −64 dB, about
     * the quiet floor. Every heard frame is taken out, from just before the voice comes back; the cut is not moved.
     */
    #[Test]
    #[TestWith(['1274/3430', 732.46])]
    #[TestWith(['1075/1725', 601.10])]
    public function voice_left_before_a_silence_cut_is_taken_out(string $key, float $talkingRises): void
    {
        $row = $this->fixture($key);
        $cut = $row['planned_end'];
        $removal = (new SongEndOutro)->voiceLeftBeforeTheCut($row['stems'], $cut);

        $this->assertNotNull($removal);
        $this->assertLessThanOrEqual($talkingRises, $removal['from']);
        $this->assertGreaterThanOrEqual($talkingRises - 1.0, $removal['from'], 'the instruments do not replace the whole outro');
        $this->assertSame($row['stems']['instruments'], $removal['instruments']);
        $this->assertSame($row['stems']['start'], $removal['instruments_start']);
    }

    /**
     * 1032 §1435 (heard right): the outro ends in a recording cut with the voice at −81 dB; nothing to take out.
     */
    #[Test]
    public function a_silence_cut_with_no_voice_after_the_singing_takes_nothing_out(): void
    {
        $row = $this->fixture('1032/1435');

        $this->assertNull((new SongEndOutro)->voiceLeftBeforeTheCut($row['stems'], $row['planned_end']));
    }

    /**
     * Ends heard right keep today's treatment: 3811, 3919, 1089 and 2814. 969 §936 keeps it too: its removal
     * already starts at 418.61 s, before the talking returns at 420.0 s. What is heard there is the talking in
     * the instruments track under the fade, which is a listening question (journey 4, step 4), not this rule.
     */
    #[Test]
    #[TestWith(['1298/3811'])]
    #[TestWith(['1308/3919'])]
    #[TestWith(['971/1089'])]
    #[TestWith(['1228/2814'])]
    #[TestWith(['969/936'])]
    public function other_heard_ends_keep_todays_treatment(string $key): void
    {
        $row = $this->fixture($key);

        $this->assertEquals($row['today'], (new SongEndOutro)->ending($row['stems'], $row['onset'], $row['stems']['cut'], $row['ownership']));
    }

    /** @return array<string, mixed> */
    private function fixture(string $key): array
    {
        $path = dirname(__DIR__, 3).'/Fixtures/ChurchService/song-end-heard-tails.json.gz';
        $rows = json_decode((string) gzdecode((string) file_get_contents($path)), true, flags: JSON_THROW_ON_ERROR);

        return array_find($rows, static fn (array $row): bool => $row['key'] === $key) ?? $this->fail("No fixture row {$key}");
    }
}
