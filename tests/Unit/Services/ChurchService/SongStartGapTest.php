<?php

declare(strict_types=1);

namespace Tests\Unit\Services\ChurchService;

use App\Services\ChurchService\SongMusicEdges;
use App\Services\ChurchService\SongStartGap;
use App\Services\Media\Audio\AudioTimeline;
use App\Services\Media\Audio\SustainedNotesTrack;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Songs that opened on talking, with the evidence around each start as the pipeline has it: the classifier's
 * windows, the held notes, the transcript's lines, and the two decodes at the music's first note. Operator, 24 December
 * 2026: songs start at the music, whole, and no sentence is cut; the two do not overlap.
 */
class SongStartGapTest extends TestCase
{
    #[Test]
    #[DataProvider('starts')]
    public function a_song_opens_between_the_last_word_and_its_music(array $song): void
    {
        $timeline = $this->timeline($song['windows']);
        $notes = static fn (): SustainedNotesTrack => new SustainedNotesTrack(0.1, count($song['windows']) * 5.0, $song['notes']);
        $before = array_values(array_filter($song['songs'], static fn (array $other): bool => $other[0] < $song['cut']));
        $music = (new SongMusicEdges)->start($timeline, $notes, $song['cut'],
            array_map(static fn (array $other): array => ['start' => $other[0], 'end' => $other[1]], $before),
            array_map(static fn (array $cue): array => ['start' => $cue[0], 'end' => $cue[1], 'text' => $cue[2]], $song['cues']));

        $this->assertEqualsWithDelta($song['music'], $music['time'] ?? $song['cut'], 0.05, 'the music');
        $decodes = array_map(static fn (array $decode): array => array_map(static fn (array $token): array => ['start' => $token[0], 'end' => $token[1], 'word' => $token[3]]
            + ($token[2] === null ? [] : ['aligned_end' => $token[2]]), $decode['tokens']), $song['decodes']);
        $gap = new SongStartGap;
        $this->assertEqualsWithDelta($song['start'], $gap->startFrom($gap->isBesideTalking($timeline, $song['music']) ? $decodes : [], $song['music'],
            $music === null ? $song['music'] : $song['cut']), 0.05, $song['why']);
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function starts(): iterable
    {
        foreach (json_decode((string) file_get_contents(dirname(__DIR__, 4).'/tests/Fixtures/SongMusicEdges/talking-starts.json'), true, flags: JSON_THROW_ON_ERROR) as $song) {
            yield $song['section'].' '.$song['why'] => [$song];
        }
    }

    /** 3163, 176126 and 4291: each opened up to a second into a soft first note. */
    #[Test]
    public function a_start_with_nobody_talking_before_it_leaves_room_for_a_soft_first_note(): void
    {
        $this->assertEqualsWithDelta(98.7, (new SongStartGap)->startFrom([], 100.0, 90.0), 0.001);
        $this->assertSame(99.5, (new SongStartGap)->startFrom([], 100.0, 99.5), 'Never back past the cut it was moved from.');
    }

    #[Test]
    public function a_start_never_goes_back_into_the_last_word(): void
    {
        $gap = new SongStartGap;

        $this->assertEqualsWithDelta(99.5, $gap->startFrom([$this->decode(['sing' => 99.2]), $this->decode(['sing' => 98.0])], 100.0, 90.0), 0.001, 'The later of the two.');
        $this->assertSame(100.0, $gap->startFrom([$this->decode(['sing' => 99.9])], 100.0, 90.0), 'No room left before the note.');
    }

    /** 2566: "love for us" finished 0.2 s after the start. */
    #[Test]
    public function a_start_waits_for_a_word_to_finish_only_when_both_decodes_heard_it(): void
    {
        $gap = new SongStartGap;

        $this->assertSame(100.2, $gap->startFrom([$this->decode(['for' => 99.7, 'us' => 100.2]), $this->decode(['for' => 99.7, 'us' => 100.2])], 100.0, 100.0));
        $this->assertSame(100.0, $gap->startFrom([$this->decode(['sing' => 98.0, 'so' => 100.2]), $this->decode(['sing' => 98.0])], 100.0, 100.0));
        $this->assertSame(100.0, $gap->startFrom([$this->decode(['sing' => 98.0, 'Praise' => 100.9]), $this->decode(['sing' => 98.0, 'Praise' => 100.9])], 100.0, 100.0), 'A sung line is not waited for.');
    }

    /** #1546: one decode timing the last word a little early or late neither clips that word nor the first note. */
    #[Test]
    public function a_start_stays_between_the_last_word_and_the_note_as_the_pause_and_the_decodes_vary(): void
    {
        foreach ([97.0, 98.4, 98.5, 99.0, 99.6, 99.8, 100.0] as $lastWord) {
            foreach ([-0.1, 0.0, 0.1] as $drift) {
                $start = (new SongStartGap)->startFrom([$this->decode(['sing' => $lastWord]), $this->decode(['sing' => $lastWord + $drift])], 100.0, 90.0);
                $this->assertTrue($start >= $lastWord && $start <= 100.0, "the word ends at {$lastWord}, one decode {$drift} s off: {$start}");
            }
        }
    }

    #[Test]
    public function only_a_start_just_after_talking_is_looked_at(): void
    {
        $timeline = $this->timeline([[0.7, 0.02, 0.0, 0.0], [0.01, 0.8, 0.0, 0.0], [0.7, 0.02, 0.0, 0.0], [0.7, 0.02, 0.0, 0.0]]);

        $this->assertTrue((new SongStartGap)->isBesideTalking($timeline, 11.0));
        $this->assertFalse((new SongStartGap)->isBesideTalking($timeline, 12.0));
        $this->assertFalse((new SongStartGap)->isBesideTalking($timeline, 4.0));
    }

    /**
     * @param  array<string, float>  $ends  Each word's aligned end
     * @return list<array{start: float, end: float, aligned_end: float, word: string}>
     */
    private function decode(array $ends): array
    {
        return array_map(static fn (string $word, float $end): array => ['start' => $end - 0.3, 'end' => $end, 'aligned_end' => $end, 'word' => ' '.$word], array_keys($ends), $ends);
    }

    /** @param  list<array{0: float, 1: float, 2: float, 3: float}>  $scores */
    private function timeline(array $scores): AudioTimeline
    {
        $windows = array_map(static fn (int $index, array $score): array => ['start' => $index * 5.0, 'end' => $index * 5.0 + 5.0,
            'music' => $score[0], 'speech' => $score[1], 'singing' => $score[2], 'choir' => $score[3]], array_keys($scores), $scores);

        return AudioTimeline::fromArray(['model' => 'ast', 'model_revision' => 'test', 'window_seconds' => 5.0, 'audio_seconds' => count($scores) * 5.0, 'windows' => $windows]);
    }
}
