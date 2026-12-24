<?php

declare(strict_types=1);

namespace App\Services\ChurchService\OutputEdges\SpokenEnds;

use App\Exceptions\OutputEdgeTimingsMissing;
use App\Services\ChurchService\OutputEdges\OutputEdgeEvidence;
use App\Services\ChurchService\TranscriptCueEvidence;

/** The sermon's own last line beside a song, as the K16 answer names it, at the time it was heard. */
class KeptLine
{
    /**
     * K16's answer with its kept line as the cue that line ends on.
     *
     * K16 asks with cues joined into sentences (item 6, 11-04), so its kept line can span cues:
     * 1219's "Our trust must be in him, and in no one else." is two. The plan finds the kept line
     * among the raw cues (its later copies, the next line's start, the closing cue's pause), so it
     * reads the line's last cue, which is the line itself whenever K16 asked with the raw cues.
     *
     * @param  list<array{start: float, end: float, text: string}>  $cues
     * @param  array{end: float|null, ties_to_sermon: bool|null, line: string|null}  $introduction
     * @return array{end: float|null, ties_to_sermon: bool|null, line: string|null}
     */
    public function atKeptCue(array $cues, array $introduction): array
    {
        $line = $introduction['line'] === null ? null : trim($introduction['line']);
        if ($line === null || $introduction['end'] === null) {
            return $introduction;
        }

        foreach ($cues as $cue) {
            $text = trim($cue['text']);
            if (abs($cue['end'] - $introduction['end']) <= 0.001 && $text !== '' && $text !== $line && str_ends_with($line, ' '.$text)) {
                return [...$introduction, 'line' => $text];
            }
        }

        return $introduction;
    }

    /**
     * The line K16 keeps, where its words were said. A merged transcript can carry a passage twice:
     * 1219's whole-second cues run ~11 s early, so "and in no one else." is cued at 3834.9–3836.9,
     * where the decode heard "Jesus said, I am the way", and again on true times at 3852.52–3854.94.
     * When the line's last word is not heard at its cue, the first later copy before the song whose
     * decode heard it is the line; copies none of whose decodes heard it leave the end to the operator.
     * A line heard at its cue, or with no later copy, stands (most unheard lines are decoder spellings).
     *
     * @param  list<array{start: float, end: float, text: string}>  $cues
     * @param  array{end: float|null, ties_to_sermon: bool|null, line: string|null}  $introduction
     * @return array{end: float|null, ties_to_sermon: bool|null, line: string|null, unheard_at?: float|null}
     */
    public function whereKeptLineWasHeard(OutputEdgeEvidence $evidence, array $cues, array $introduction, float $until): array
    {
        $copies = $this->unheardKeptLineCopies($evidence, $cues, $introduction, $until);
        if ($copies === []) {
            return $introduction;
        }

        foreach ($copies as $copy) {
            $evidence->askAround($cues, $copy['end']);
        }
        $tokens = TranscriptCueEvidence::tokens((string) $introduction['line']);
        foreach ($copies as $copy) {
            if ($this->lastWordHeardAt($evidence, $cues, $copy['end'], (string) end($tokens))) {
                return [...$introduction, 'end' => $copy['end'], 'unheard_at' => $introduction['end']];
            }
        }

        return [...$introduction, 'end' => null, 'unheard_at' => $introduction['end']];
    }

    /**
     * Later cues with the kept line's words before `$until`, when its own cue's decode did not hear its
     * last word; none otherwise, or while that decode is still to be made.
     *
     * @param  list<array{start: float, end: float, text: string}>  $cues
     * @param  array{end: float|null, ties_to_sermon: bool|null, line: string|null}  $introduction
     * @return list<array{start: float, end: float, text: string}>
     */
    public function unheardKeptLineCopies(OutputEdgeEvidence $evidence, array $cues, array $introduction, float $until): array
    {
        $tokens = $introduction['line'] === null ? [] : TranscriptCueEvidence::tokens($introduction['line']);
        if ($introduction['end'] === null || $tokens === []) {
            return [];
        }
        $end = $introduction['end'];
        $copies = array_values(array_filter($cues, static fn (array $cue): bool => $cue['start'] >= $end - 0.001
            && $cue['start'] < $until && abs($cue['end'] - $end) > 0.001 && TranscriptCueEvidence::tokens($cue['text']) === $tokens));
        if ($copies === []) {
            return [];
        }
        try {
            return $this->lastWordHeardAt($evidence, $cues, $end, end($tokens)) ? [] : $copies;
        } catch (OutputEdgeTimingsMissing) {
            return [];
        }
    }

    /** @param  list<array{start: float, end: float, text: string}>  $cues */
    private function lastWordHeardAt(OutputEdgeEvidence $evidence, array $cues, float $end, string $token): bool
    {
        $window = $evidence->timingWindow($cues, $end);
        if ($window === null) {
            return true;
        }

        return in_array($token, TranscriptCueEvidence::tokens(implode(' ', array_column($evidence->decode($window)['words'], 'word'))), true);
    }
}
