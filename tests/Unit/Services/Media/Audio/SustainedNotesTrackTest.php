<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Media\Audio;

use App\Services\Media\Audio\SustainedNotesTrack;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Hum holds a note as an organ does, but its reading never changes. The shapes here are those measured
 * before "To God Be The Glory" (4315) and "We Are Here To Praise You" (3922).
 */
class SustainedNotesTrackTest extends TestCase
{
    private const array HUM = [12.0, 13.5, 11.8, 14.1, 12.6, 13.0, 11.2, 14.4, 12.9, 13.3];

    private const array MUSIC = [25.0, 41.0, 18.0, 33.0, 12.0, 38.0, 29.0, 15.0, 44.0, 22.0];

    #[Test]
    public function steady_hum_is_not_heard_as_music(): void
    {
        $track = $this->track([...$this->seconds(self::HUM, 9), ...array_fill(0, 11, 1.0), ...$this->seconds(self::MUSIC, 6)]);

        $this->assertNull($track->musicStartsBefore(8.0, 0.0));
        $this->assertEqualsWithDelta(0.0, $track->shareHeard(0.0, 9.0), 0.02);
        $this->assertEqualsWithDelta(10.1, $track->musicStartsBefore(15.0, 0.0), 0.11);
    }

    #[Test]
    public function music_that_comes_in_over_hum_starts_where_the_hum_ends(): void
    {
        $onset = [0.0, 0.1, 2.5, 9.9, 10.1, 8.5, 7.8, 9.8];
        $track = $this->track([...$this->seconds(self::HUM, 9), ...$onset, ...$this->seconds(self::MUSIC, 6)]);

        $this->assertEqualsWithDelta(9.0, $track->musicStartsBefore(14.0, 0.0), 0.11);
    }

    #[Test]
    public function a_first_note_louder_than_the_hum_before_it_is_heard_at_once(): void
    {
        $track = $this->track([...$this->seconds(self::HUM, 9), ...$this->seconds(self::MUSIC, 6)]);

        $this->assertEqualsWithDelta(9.0, $track->musicStartsBefore(14.0, 0.0), 0.21);
    }

    #[Test]
    public function a_held_last_chord_is_still_music(): void
    {
        $chord = array_map(static fn (int $frame): float => 45.0 - 1.1 * $frame, range(0, 29));
        $track = $this->track([...$this->seconds(self::MUSIC, 6), ...$chord, ...array_fill(0, 40, 1.0)]);

        $this->assertEqualsWithDelta(9.0, $track->musicStopsAfter(4.0, 13.0), 0.21);
    }

    #[Test]
    public function a_held_note_stops_where_it_is_no_longer_heard(): void
    {
        $track = $this->track([...$this->seconds(self::MUSIC, 6), 1.0, 1.0, 25.0, 30.0, 28.0, ...array_fill(0, 40, 1.0)]);

        $this->assertEqualsWithDelta(6.5, $track->noteHeldAtStops(4.0, 10.0), 0.11, 'A blink inside the note does not end it.');
        $this->assertNull($track->noteHeldAtStops(7.5, 10.0), 'Nothing is sounding.');
        $this->assertNull($track->noteHeldAtStops(2.0, 4.0), 'Still held.');
    }

    /**
     * @param  list<float>  $second
     * @return list<float>
     */
    private function seconds(array $second, int $count): array
    {
        return array_merge(...array_fill(0, $count, $second));
    }

    /** @param  list<float>  $notes */
    private function track(array $notes): SustainedNotesTrack
    {
        return new SustainedNotesTrack(0.1, count($notes) / 10, $notes);
    }
}
