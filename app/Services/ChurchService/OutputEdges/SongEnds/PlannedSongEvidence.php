<?php

declare(strict_types=1);

namespace App\Services\ChurchService\OutputEdges\SongEnds;

use App\Services\ChurchService\OutputEdges\EdgeReason;
use App\Services\ChurchService\OutputEdges\OutputEdgeEvidence;
use App\Services\ChurchService\SongEndSpeechOnset;
use App\Services\ChurchService\SongStartGap;

/**
 * The evidence a planned song's cuts are read from, asked for at every song and not only where a rule went on to read it:
 * a later plan of the same song can turn to it, and the other rules read whatever words are banked nearby.
 */
class PlannedSongEvidence
{
    public function __construct(
        private readonly SongEndSpeechOnset $songEndSpeechOnset,
        private readonly SongStartGap $songStartGap,
    ) {}

    /** @param array{segments: list<array{start_time: float, end_time: float}>, cue_edge_widening: list<array<string, mixed>>, ...<string, mixed>} $plan */
    public function ask(OutputEdgeEvidence $evidence, array $plan): void
    {
        $audit = $plan['cue_edge_widening'];
        $timeline = $evidence->timeline();
        $moved = array_find($audit, static fn (array $entry): bool => $entry['edge'] === 'start' && isset($entry['song_music_edge']));
        $start = $moved['song_music_edge']['music_time'] ?? $plan['segments'][0]['start_time'] ?? null;

        if ($timeline !== null && $start !== null && $this->songStartGap->isBesideTalking($timeline, (float) $start)) {
            $evidence->ask($this->songStartGap->windows((float) $start, $evidence->duration));
        }

        foreach ($audit as $entry) {
            // An end moved to its last note is decoded there, so talking over that note can end it sooner (E33).
            if ($entry['edge'] === 'end' && isset($entry['song_music_edge'])) {
                $evidence->ask($this->songEndSpeechOnset->windows((float) $entry['song_music_edge']['music_time'], $evidence->duration));
            }
        }

        foreach (self::endCuts($audit) as $cut) {
            if ($cut['faded'] ?? false) {
                $evidence->ask($this->songEndSpeechOnset->windows($cut['cut'], $evidence->duration));
            }
            $evidence->stems($cut['cut'], $cut['tail_end'] ?? null);
        }
    }

    /**
     * Every song end's cut, as the rules before {@see SongEndSpeechOnset} place it. Where the end fades into
     * speech or is a tail end (`faded`), its cut is also decoded again; a cut it or the voice track already moved is decoded at
     * the cut it replaced, so its windows stay the same. T uses its replaced cut, including a silence, with a
     * stem window covering the whole tail search; every other end is separated with that same window, so a
     * later tail reading of the end reuses it (journey 4: 29 of 96 flagged ends had no stems).
     *
     * @param  list<array<string, mixed>>  $audit
     * @return list<array{cut: float, tail_end?: float, faded?: true}>
     */
    public static function endCuts(array $audit): array
    {
        $cuts = [];

        foreach ($audit as $entry) {
            if ($entry['edge'] !== 'end') {
                continue;
            }
            if (isset($entry['song_music_edge'])) {
                // The evidence is the replaced cut's; only the clip ends elsewhere.
                $entry = ['time' => $entry['song_music_edge']['placed_time'], 'reason' => $entry['song_music_edge']['placed_reason']] + $entry;
                unset($entry['song_music_edge']);
            }
            if (($entry['reason'] ?? null) === EdgeReason::SongEndTailSpeechOnset->value) {
                $cuts[] = ['cut' => (float) ($entry['replaced']['time'] ?? $entry['original_time']),
                    'tail_end' => (float) $entry['original_time'], 'faded' => true];

                continue;
            }
            $decision = SongEnding::cutBeforeTheMove($entry);
            $cuts[] = EdgeReason::of($decision)?->fadesIntoSpeech() === true
                ? ['cut' => (float) $decision['time'], 'faded' => true]
                : ['cut' => (float) $decision['time'], 'tail_end' => (float) $entry['original_time']];
        }

        return $cuts;
    }
}
