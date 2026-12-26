<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Media\Audio\AudioTimeline;
use App\Services\Media\Audio\SustainedNotesTrack;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Tests\Support\SongOwnershipCandidate;

final class SongOwnershipCandidateTest extends TestCase
{
    private const FIRST = 'Morning sunlight fills the valleys';

    private const SECOND = 'Evening shadows cross the mountains';

    #[Test]
    public function speech_between_songs_separates_two_sets_of_lyrics_even_when_the_announcement_quotes_one(): void
    {
        $first = $this->infer(10);
        $second = $this->infer(11);
        self::assertSame('attributed', $first['status']);
        self::assertSame('attributed', $second['status']);
        self::assertSame([4.0, 16.0], [$first['from'], $first['until']]);
        self::assertSame([19.0, 31.0], [$second['from'], $second['until']]);
        self::assertNotSame($second['lyrics_sha256'], $this->infer(11, first: 'Another opening lyric')['lyrics_sha256']);
    }

    #[Test]
    public function adjacent_songs_without_a_spoken_divider_are_held(): void
    {
        self::assertSame('ambiguous_songs', $this->infer(10, divider: false)['status']);
        self::assertSame('ambiguous_songs', $this->infer(11, divider: false)['status']);
    }

    #[Test]
    public function shared_words_missing_lyrics_and_reversed_service_order_cannot_prove_ownership(): void
    {
        self::assertSame('no_unique_lyrics', $this->infer(10, first: self::SECOND)['status']);
        self::assertSame('missing_lyrics', $this->infer(10, first: null)['status']);
        self::assertSame('out_of_order', $this->infer(10, reversed: true)['status']);
    }

    #[Test]
    public function a_missing_spoken_boundary_cannot_be_replaced_by_the_edge_of_the_recording(): void
    {
        self::assertSame('unbounded', $this->infer(10, omitCue: 0)['status']);
        self::assertSame('unbounded', $this->infer(11, omitCue: 4)['status']);
        self::assertSame('missing_evidence', SongOwnershipCandidate::infer(10, [10 => self::FIRST], [], null, null)['status']);
    }

    #[Test]
    public function the_same_song_on_both_sides_of_a_spoken_interruption_is_not_one_unbroken_performance(): void
    {
        $result = $this->infer(10, repeat: true);
        self::assertSame('interrupted_lyrics', $result['status']);
        self::assertNull($result['from']);
        self::assertNull($result['until']);
    }

    #[Test]
    public function a_spoken_line_in_a_mixed_window_stops_ownership_but_a_sung_amen_does_not(): void
    {
        self::assertSame(12.0, $this->infer(10, line: 'Amen. Please sit down.')['until']);
        self::assertSame(16.0, $this->infer(10, line: 'Amen')['until']);
        self::assertSame(16.0, $this->infer(10, line: self::FIRST)['until']);
    }

    /** @return array<string, mixed> */
    private function infer(int $id, ?string $first = self::FIRST, bool $divider = true, bool $reversed = false, ?int $omitCue = null, bool $repeat = false, ?string $line = null): array
    {
        $cues = [
            ['start' => 1.0, 'end' => 4.0, 'text' => 'Please stand and sing'],
            ['start' => 7.0, 'end' => 11.0, 'text' => self::FIRST],
            ['start' => 16.0, 'end' => 19.0, 'text' => 'We will sing '.self::SECOND],
            ['start' => 22.0, 'end' => 27.0, 'text' => $repeat ? self::FIRST : self::SECOND],
            ['start' => 31.0, 'end' => 33.0, 'text' => 'Please take a seat'],
        ];
        if ($line !== null) {
            array_splice($cues, 2, 0, [['start' => 12.0, 'end' => 16.0, 'text' => $line]]);
        }
        if ($omitCue !== null) {
            array_splice($cues, $omitCue, 1);
        }
        $windows = [];
        $notes = [];
        for ($start = 0; $start < 35; $start += 5) {
            $speaking = in_array($start, [0, 30], true) || ($start === 15 && $divider);
            $windows[] = ['start' => $start, 'end' => $start + 5, 'music' => $speaking ? 0.0 : 1.0, 'speech' => $speaking ? 1.0 : 0.0];
            for ($i = 0; $i < 50; $i++) {
                $notes[] = $speaking ? 0.0 : ($i % 2 === 0 ? 15.0 : 40.0);
            }
        }
        if ($line !== null) {
            $windows[2]['speech'] = 0.48;
            $windows[2]['music'] = 0.47;
        }
        $timeline = AudioTimeline::fromArray(['model' => 'test', 'model_revision' => '1', 'window_seconds' => 5.0, 'audio_seconds' => 35.0, 'windows' => $windows]);
        $lyrics = [10 => $first, 11 => self::SECOND];

        return SongOwnershipCandidate::infer($id, $reversed ? array_reverse($lyrics, true) : $lyrics, $cues, $timeline, new SustainedNotesTrack(0.1, 35.0, $notes));
    }
}
