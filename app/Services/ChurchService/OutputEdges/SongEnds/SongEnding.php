<?php

declare(strict_types=1);

namespace App\Services\ChurchService\OutputEdges\SongEnds;

use App\Services\ChurchService\OutputEdges\EdgeReason;
use App\Services\ChurchService\OutputEdges\EdgeTimings;
use App\Services\ChurchService\PrepareOutputEdgeEvidence;

/**
 * Where a song ends, as the outputs beside it are told: its own clip's end, and the cut the next item is judged from.
 *
 * The two are not one time. A rule may carry the clip past its cut, over the outro and under the next item's opening
 * words, and that item still starts at the cut (E27): outputs overlap. The third measure, where the song's sound ends for
 * a spoken item, is {@see SongCutBefore}'s own. It does not ask that the music come back, because noise in the gap belongs
 * to neither output, and on 13 of the 448 spoken starts beside a song it is not the song's own cut (24 December 2026).
 */
final readonly class SongEnding
{
    /** @param list<array<string, mixed>> $entries What the plan recorded of the song's end */
    private function __construct(public ?float $clipEnd, private array $entries) {}

    /** @param array{segments: list<array{start_time: float, end_time: float}>, cue_edge_widening: list<array<string, mixed>>, ...<string, mixed>} $plan The song's own plan */
    public static function of(array $plan): self
    {
        return new self($plan['segments'] === [] ? null : $plan['segments'][array_key_last($plan['segments'])]['end_time'],
            array_values(array_filter($plan['cue_edge_widening'], static fn (array $entry): bool => $entry['edge'] === 'end')));
    }

    /** Whether a rule cut the song at a time. It may end earlier, where its sound died away before the cut. */
    public function isCutAt(float $time, EdgeReason $reason): bool
    {
        return $this->clipEnd !== null && array_any($this->entries, static fn (array $entry): bool => EdgeReason::of($entry) === $reason
            && abs((float) self::cutBeforeTheMove($entry)['time'] - $time) <= EdgeTimings::CUE_BOUNDARY_TOLERANCE);
    }

    /** Whether a rule ended the clip by a time. */
    public function endsBy(float $time, EdgeReason $reason): bool
    {
        return $this->clipEnd !== null && $this->clipEnd <= $time + EdgeTimings::CUE_BOUNDARY_TOLERANCE
            && array_any($this->entries, static fn (array $entry): bool => EdgeReason::of($entry) === $reason);
    }

    /**
     * A song end as the cut it replaced, where a rule moved it past that cut: the next item still
     * starts at the cut (E27), and the cut's evidence is prepared there, so its decodes and stems stay
     * the same ({@see PrepareOutputEdgeEvidence}).
     *
     * @param  array<string, mixed>  $entry
     * @return array<string, mixed>
     */
    public static function cutBeforeTheMove(array $entry): array
    {
        if (isset($entry['song_music_edge'])) {
            $entry = [...$entry, 'time' => $entry['song_music_edge']['placed_time'], 'reason' => $entry['song_music_edge']['placed_reason'],
                'fade_out' => $entry['song_music_edge']['placed_fade_out']];
        }
        if (isset($entry['sound_died_away'])) {
            $entry = [...$entry, 'time' => $entry['sound_died_away']['replaced_time'], 'fade_out' => $entry['sound_died_away']['replaced_fade_out']];
        }
        if (isset($entry['fade_speech'])) {
            $entry['time'] = $entry['fade_speech']['time'];
        }

        return EdgeReason::of($entry)?->endsPastTheCut() === true ? [...$entry, ...$entry['replaced']] : $entry;
    }
}
