<?php

declare(strict_types=1);

namespace App\Services\ChurchService\OutputEdges\SpokenEnds;

use App\Services\ChurchService\OutputEdges\OutputEdgeEvidence;
use App\Services\ChurchService\SermonSongIntroductionCheck;

/** K16: a sermon followed by a song ends where the banked introduction answer says. */
class SermonBesideSong
{
    public function __construct(
        private readonly KeptLine $keptLine,
        private readonly SermonSongIntroductionCheck $sermonSongIntroductionCheck,
    ) {}

    /**
     * The sermon's parts, with the last line each part beside a song keeps.
     *
     * @param  list<array{start: float, end: float, text: string}>  $cues
     * @param  list<array{start_time: float, end_time: float}>  $composedSpans
     * @return array{spans: list<array{start_time: float, end_time: float}>, kept_lines: array<int, array{end: float|null, ties_to_sermon: bool|null, line: string|null}|null>, ended_before: list<array{start_time: float, end_time: float}>} `kept_lines`: by part, null where the question was never asked; `ended_before`: the trailing parts the end falls before, left out of the output
     */
    public function read(OutputEdgeEvidence $evidence, array $cues, array $composedSpans): array
    {
        $check = $this->sermonSongIntroductionCheck;
        $join = $check->join($evidence, $composedSpans);
        $lastLine = $join === null ? null : $this->keptLine($evidence, $cues, $composedSpans, $join['end']);
        // An earlier part with a song before the next part ends on its own last line the same way.
        $keptLines = [];
        foreach ($check->innerParts($evidence, $composedSpans) as $part) {
            $innerJoin = $check->join($evidence, $composedSpans, $part);
            $keptLines[$part] = $innerJoin === null ? null : $this->keptLine($evidence, $cues, $composedSpans, $innerJoin['end'], $part);
        }
        // 962: the answer ends the sermon at its own last line, before a part of its own that follows
        // (the Lord's Prayer); the video ends there, so a part the end falls before is not in it.
        $spans = $composedSpans;
        $endedBefore = [];
        while (($lastLine['end'] ?? null) !== null && count($spans) > 1 && $lastLine['end'] <= $spans[array_key_last($spans)]['start_time'] + 0.001) {
            $endedBefore = [$spans[array_key_last($spans)], ...$endedBefore];
            array_pop($spans);
        }
        if ($join !== null && $spans !== []) {
            $keptLines[array_key_last($spans)] = $lastLine;
        }

        return ['spans' => $spans, 'kept_lines' => $keptLines, 'ended_before' => $endedBefore];
    }

    /**
     * @param  list<array{start: float, end: float, text: string}>  $cues
     * @param  list<array{start_time: float, end_time: float}>  $composedSpans
     * @return array{end: float|null, ties_to_sermon: bool|null, line: string|null}|null
     */
    private function keptLine(OutputEdgeEvidence $evidence, array $cues, array $composedSpans, float $until, ?int $part = null): ?array
    {
        $answer = $this->sermonSongIntroductionCheck->read($evidence, $composedSpans, $part);

        if ($answer === null) {
            $evidence->askWhereTheSermonEnds($composedSpans, $part);

            return null;
        }
        if ($answer['end'] !== null) {
            $evidence->askAround($cues, $answer['end']);
        }

        return $this->keptLine->whereKeptLineWasHeard($evidence, $cues, $this->keptLine->atKeptCue($cues, $answer), $until);
    }
}
