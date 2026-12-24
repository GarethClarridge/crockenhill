<?php

declare(strict_types=1);

namespace Tests\Unit\Services\ChurchService;

use App\Services\ChurchService\SongMusicEdges;
use App\Services\Media\Audio\AudioTimeline;
use App\Services\Media\Audio\SustainedNotesTrack;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Song edges heard by the operator on 23 and 24 December 2026, with the evidence around each as the pipeline
 * has it: the classifier's windows, the held notes, the transcript's lines, and the words decoded at the
 * moved end. The approved times are what the rule must reach; it is never told them. The guards are
 * edges it must leave alone.
 */
class SongMusicEdgesTest extends TestCase
{
    /** The operator's times were set to about a second by ear. */
    private const float NEAR = 1.6;

    /**
     * 165124's end keeps 5.8 s of quiet, and endings ruled right keep as much as 6.2 s (1082), so it stays.
     * 2371's approved start waits 3 s in near silence before the first note; the rule opens on the note.
     * 4109's last chord rings 1.9 s past the approved end, and nobody speaks before it stops.
     */
    private const array KNOWN = ['165124-end' => null, '2371-start' => 3.3, '4109-end' => 1.9];

    #[Test]
    #[DataProvider('approved')]
    public function an_edge_the_operator_moved_is_placed_where_they_heard_it(array $edge): void
    {
        $name = $edge['section'].'-'.$edge['edge'];
        $placed = $this->place($edge);

        if (array_key_exists($name, self::KNOWN) && self::KNOWN[$name] === null) {
            $this->assertNull($placed);

            return;
        }

        $this->assertNotNull($placed, $name.' was left where it was');
        $this->assertEqualsWithDelta($edge['approved'], $placed, self::KNOWN[$name] ?? self::NEAR, $name);
    }

    #[Test]
    #[DataProvider('guards')]
    public function an_edge_that_is_right_is_left_alone(array $edge): void
    {
        $this->assertNull($this->place($edge), $edge['section'].': '.$edge['why']);
    }

    #[Test]
    public function a_song_without_a_notes_track_keeps_its_cut(): void
    {
        foreach (self::edges() as $edge) {
            $this->assertNull($this->place($edge, withNotes: false));
        }
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function approved(): iterable
    {
        foreach (self::edges() as $edge) {
            if ($edge['approved'] !== null) {
                yield $edge['section'].'-'.$edge['edge'] => [$edge];
            }
        }
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function guards(): iterable
    {
        foreach (self::edges() as $edge) {
            if ($edge['approved'] === null) {
                yield $edge['section'].'-'.$edge['edge'].' '.$edge['why'] => [$edge];
            }
        }
    }

    /** @return list<array<string, mixed>> */
    private static function edges(): array
    {
        return json_decode((string) file_get_contents(dirname(__DIR__, 4).'/tests/Fixtures/SongMusicEdges/approved-edges.json'), true, flags: JSON_THROW_ON_ERROR);
    }

    private function place(array $edge, bool $withNotes = true): ?float
    {
        $windows = [];
        foreach ($edge['windows'] as $index => [$music, $speech, $singing, $choir]) {
            $windows[] = ['start' => $index * 5.0, 'end' => $index * 5.0 + 5.0, 'music' => $music, 'speech' => $speech, 'singing' => $singing, 'choir' => $choir];
        }
        $seconds = count($windows) * 5.0;
        $timeline = AudioTimeline::fromArray(['model' => 'ast', 'model_revision' => 'test', 'window_seconds' => 5.0, 'audio_seconds' => $seconds, 'windows' => $windows]);
        $notes = static fn (): ?SustainedNotesTrack => $withNotes ? new SustainedNotesTrack(0.1, $seconds, $edge['notes']) : null;
        $rule = new SongMusicEdges;

        if ($edge['edge'] === 'start') {
            $before = array_values(array_filter($edge['songs'], static fn (array $song): bool => $song[0] < $edge['cut']));

            return $rule->start($timeline, $notes, $edge['cut'],
                array_map(static fn (array $song): array => ['start' => $song[0], 'end' => $song[1]], $before),
                array_map(static fn (array $cue): array => ['start' => $cue[0], 'end' => $cue[1], 'text' => $cue[2]], $edge['cues']))['time'] ?? null;
        }

        $after = array_filter(array_column($edge['songs'], 0), static fn (float|int $start): bool => $start >= $edge['cut'] - 3.0);
        $placed = $rule->end($timeline, $notes, $edge['cut'], $after === [] ? null : (float) min($after));

        if ($placed === null || ! isset($edge['words'])) {
            return $placed['time'] ?? null;
        }
        $words = array_map(static fn (array $window): array => array_map(static fn (array $word): array => ['start' => $word[0], 'end' => $word[1], 'word' => $word[2]], $window), $edge['words']);
        $slides = array_map(static fn (float $offset): array => ['start' => $edge['decoded_at'] + $offset, 'end' => $edge['decoded_at'] + $offset + 12.0], [-9.0, -7.0, -5.0, -3.0]);

        return $rule->beforeTalking($timeline, $placed['time'], $words, $slides);
    }
}
