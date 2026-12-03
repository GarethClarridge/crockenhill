<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Media\Audio;

use App\Services\Media\Audio\PlayedRecordingMatcher;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Tests\Support\SyntheticLoudness;

class PlayedRecordingMatcherTest extends TestCase
{
    #[Test]
    public function it_finds_the_same_recording_played_in_two_song_sections_cut_at_different_edges(): void
    {
        $recording = SyntheticLoudness::recording(1, 200);
        $first = SyntheticLoudness::reencoded(substr($recording, 30, 1700), 3);
        $second = SyntheticLoudness::startingLater(SyntheticLoudness::reencoded(substr($recording, 0, 1900), 4), 6, 99);

        $match = (new PlayedRecordingMatcher)->match($first, $second);

        $this->assertNotNull($match);
        $this->assertEqualsWithDelta(3.0 + 6.0, $match['offset_seconds'], 0.15);
        $this->assertGreaterThanOrEqual(2, count(array_filter($match['probes'], static fn (array $probe): bool => $probe['r'] >= PlayedRecordingMatcher::THRESHOLD)));
    }

    /**
     * Section 247598 (66 s) is the end of the recording that 3753 plays in full: probes from the long
     * section can land outside the short one, so the short side is probed too.
     */
    #[Test]
    public function it_finds_a_short_fragment_of_a_recording_whichever_is_asked_first(): void
    {
        $recording = SyntheticLoudness::recording(2, 180);
        $fragment = substr($recording, 1150, 600);
        $matcher = new PlayedRecordingMatcher;

        $this->assertNotNull($matcher->match($recording, $fragment));
        $this->assertNotNull($matcher->match($fragment, $recording));
    }

    #[Test]
    public function it_does_not_match_different_recordings(): void
    {
        $this->assertNull((new PlayedRecordingMatcher)->match(
            SyntheticLoudness::recording(5, 200),
            SyntheticLoudness::recording(6, 200),
        ));
    }

    /**
     * A congregation singing the same hymn on another Sunday follows the same tune at another pace,
     * so no single offset lines the two up for long.
     */
    #[Test]
    public function it_does_not_match_the_same_song_at_another_pace(): void
    {
        $recording = SyntheticLoudness::recording(7, 200);
        $slower = '';
        for ($i = 0; $i < (int) (strlen($recording) * 1.06); $i++) {
            $slower .= $recording[min(strlen($recording) - 1, (int) ($i / 1.06))];
        }

        $this->assertNull((new PlayedRecordingMatcher)->match($recording, $slower));
    }

    #[Test]
    public function it_does_not_judge_a_section_too_short_to_probe(): void
    {
        $recording = SyntheticLoudness::recording(8, 200);

        $this->assertNull((new PlayedRecordingMatcher)->match(substr($recording, 0, 190), substr($recording, 0, 190)));
    }
}
