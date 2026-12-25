<?php

declare(strict_types=1);

namespace App\Services\ChurchService\OutputEdges;

use App\Services\Media\Audio\AudioTimeline;

/**
 * One output as the edge planners and the output-level passes are given it: its parts as detected, what kind of output
 * it is, and the evidence of its run. Nothing here changes while the output is planned.
 */
final readonly class OutputToPlan
{
    /**
     * @param  list<array{start: float, end: float, text: string}>  $cues
     * @param  list<array{start_time: float, end_time: float}>  $composedSpans  The output as composed: the K16 question and the operator's answers are about it
     * @param  list<array{start_time: float, end_time: float}>  $spans  The parts the output is cut from, without those a K16 end falls before
     * @param  bool  $songEnds  Each span is a song
     * @param  bool  $sermonEnd  The last span ends a sermon output
     * @param  bool  $audioOnly  J4: on audio only, a join with more than 6 s of no voice is cut out, not played through
     * @param  SoundLevels|null  $levels  A song's levels; null for a spoken output, whose rules read them where they need them
     * @param  AudioTimeline|null  $timeline  A song's or sermon's classifier timeline
     * @param  string|null  $lyrics  The song's own lyrics
     * @param  array<int, array{end: float|null, ties_to_sermon: bool|null, line: string|null}|null>  $keptLines  By part, where a sermon part beside a song keeps its last line (K16); null where that was never asked
     * @param  bool  $talkEnd  The last span ends a talk's output
     */
    public function __construct(
        public OutputEdgeEvidence $evidence,
        public array $cues,
        public array $composedSpans,
        public array $spans,
        public bool $songEnds,
        public bool $sermonEnd,
        public bool $audioOnly,
        public ?SoundLevels $levels,
        public ?AudioTimeline $timeline,
        public ?string $lyrics,
        public array $keptLines,
        public bool $talkEnd = false,
    ) {}

    /**
     * Two parts that meet are one stretch of the output: no cut is made between them
     * (1050's reading ends where its sermon starts; placing both edges dropped the
     * sermon's first sentence).
     *
     * @param  'start'|'end'  $edge
     */
    public function meetsItsNeighbour(int $index, string $edge): bool
    {
        $neighbour = $edge === 'end' ? ($this->spans[$index + 1]['start_time'] ?? null) : ($this->spans[$index - 1]['end_time'] ?? null);

        return $neighbour !== null && abs($neighbour - $this->spans[$index][$edge.'_time']) < 0.001;
    }
}
