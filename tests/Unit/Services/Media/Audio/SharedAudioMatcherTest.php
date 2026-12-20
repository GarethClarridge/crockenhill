<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Media\Audio;

use App\Services\Media\Audio\SharedAudioMatcher;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Tests\Support\SyntheticLoudness;

class SharedAudioMatcherTest extends TestCase
{
    #[Test]
    public function a_talk_needs_the_same_audio_throughout_with_only_small_edge_changes(): void
    {
        $matcher = new SharedAudioMatcher;
        $talk = SyntheticLoudness::recording(35, 245);
        $shifted = SyntheticLoudness::startingLater(SyntheticLoudness::reencoded($talk, 20), 5, 31);

        $this->assertTrue($matcher->sameTalk($talk, $shifted));
        $this->assertTrue($matcher->sameTalk($shifted, $talk));
        $this->assertFalse($matcher->sameTalk($talk, 'x'.$shifted));
        $this->assertFalse($matcher->sameTalk($talk, substr($talk, 0, -51)));
        $this->assertFalse($matcher->sameTalk($talk, substr_replace($talk, SyntheticLoudness::recording(8, 20), 900, 200)));
        $this->assertFalse($matcher->sameTalk(substr($talk, 0, 1199), substr($talk, 0, 1199)));
        $this->assertFalse($matcher->sameTalk(str_repeat('x', 2400), str_repeat('y', 2400)));
    }

    #[Test]
    public function it_finds_the_same_recording_at_another_offset(): void
    {
        $original = SyntheticLoudness::recording(1, 1800);
        $copy = SyntheticLoudness::reencoded(SyntheticLoudness::startingLater($original, 37, 99), 5);

        $match = (new SharedAudioMatcher)->match($original, $copy);

        $this->assertNotNull($match);
        $this->assertGreaterThanOrEqual(2, count(array_filter($match['probes'], static fn (array $probe): bool => $probe['r'] >= 0.75)));
        $this->assertEqualsWithDelta(37.0, $match['probes'][0]['offset_seconds'], 1.0);
    }

    #[Test]
    public function it_finds_the_same_recording_whichever_is_asked_first(): void
    {
        $original = SyntheticLoudness::recording(2, 1500);
        $copy = SyntheticLoudness::startingLater($original, 12, 98);

        $this->assertNotNull((new SharedAudioMatcher)->match($copy, $original));
    }

    /**
     * Sermon 347 (11-27): a Good Friday address recorded over the tape of sermon 201, so its first
     * 16 minutes are its own and the rest is 201's audio at the same position. The probes taken from
     * 347 all land in its own part; only probes taken from 201 find the shared stretch.
     */
    #[Test]
    public function it_finds_a_recording_whose_later_part_is_another_recordings_audio_whichever_is_asked_first(): void
    {
        $original = SyntheticLoudness::recording(8, 2670);
        $own = SyntheticLoudness::recording(9, 2070);
        $recordedOver = substr($own, 0, 9900).substr($original, 9900, 20700 - 9900);
        $matcher = new SharedAudioMatcher;

        $asked = $matcher->match($recordedOver, $original);
        $reverse = $matcher->match($original, $recordedOver);

        $this->assertNotNull($reverse);
        $this->assertNotNull($asked);
        $this->assertEqualsWithDelta(0.0, $asked['probes'][0]['offset_seconds'], 1.0);
    }

    #[Test]
    public function it_does_not_match_different_recordings(): void
    {
        $this->assertNull((new SharedAudioMatcher)->match(
            SyntheticLoudness::recording(3, 1800),
            SyntheticLoudness::recording(4, 1800),
        ));
    }

    #[Test]
    public function it_makes_no_claim_about_a_recording_too_short_to_probe(): void
    {
        $short = SyntheticLoudness::recording(5, 40);

        $this->assertNull((new SharedAudioMatcher)->match($short, $short));
    }

    #[Test]
    public function it_does_not_match_a_recording_that_shares_only_one_probe(): void
    {
        $original = SyntheticLoudness::recording(6, 1800);
        // Only the first third of the probed region is shared; the rest is other sound.
        $other = SyntheticLoudness::recording(7, 1800);
        $mixed = substr($other, 0, 8100).substr($original, 8100, 300).substr($other, 8400);

        $this->assertNull((new SharedAudioMatcher)->match($original, $mixed));
    }

    /**
     * Two recordings that merely resemble each other (the same loudness habits, a shared hymn) reached 0.75
     * to 0.87 on a probe in the local catalogue, and 62 pairs passed the first threshold of 0.75 where 3
     * pass 0.90.
     */
    #[Test]
    public function it_does_not_match_recordings_that_only_resemble_each_other(): void
    {
        $original = SyntheticLoudness::recording(11, 1800);
        $other = SyntheticLoudness::recording(12, 1800);
        $blend = '';

        for ($i = 0, $n = strlen($original); $i < $n; $i++) {
            $blend .= chr((int) round(ord($original[$i]) * 0.5 + ord($other[$i]) * 0.5));
        }

        $this->assertNull((new SharedAudioMatcher)->match($original, $blend));
    }
}
