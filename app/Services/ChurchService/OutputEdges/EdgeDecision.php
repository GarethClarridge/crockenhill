<?php

declare(strict_types=1);

namespace App\Services\ChurchService\OutputEdges;

/**
 * Where one edge of an output was put, and why: an entry of a plan's `cue_edge_widening`. The array it makes is what
 * is stored, read by the review screens and hashed into an operator's answer, so its shape is fixed.
 */
final readonly class EdgeDecision
{
    /** What an entry records of the words at the edge, where no word placed it. */
    public const NO_WORDS = ['window' => null, 'cue' => null, 'cues' => [], 'chosen_pause' => null, 'word_before' => null, 'word_after' => null];

    /**
     * @param  'start'|'end'  $edge
     * @param  array<string, mixed>  $evidence  What the rule that placed the edge recorded: its window and lines, the
     *                                          pause it chose and the words either side, a song's fade and voice
     *                                          removal, and the cut it replaced
     */
    private function __construct(
        public int $spanIndex,
        public string $edge,
        public float $originalTime,
        public float $time,
        public EdgeReason $reason,
        private array $evidence,
    ) {}

    /**
     * An edge a rule has placed.
     *
     * @param  'start'|'end'  $edge
     * @param  array<string, mixed>  $evidence
     */
    public static function placed(int $spanIndex, string $edge, float $originalTime, float $time, EdgeReason $reason, array $evidence = []): self
    {
        return new self($spanIndex, $edge, $originalTime, $time, $reason, $evidence);
    }

    /**
     * Where the entry for an edge is in the audit: its first, whose reason and evidence later rules amend. An
     * interval that speech recovery left widens a span's own entry and is not the edge's.
     *
     * @param  list<array<string, mixed>>  $audit
     */
    public static function indexIn(array $audit, int $spanIndex, string $edge): ?int
    {
        return array_find_key($audit, static fn (array $entry): bool => $entry['span_index'] === $spanIndex && $entry['edge'] === $edge
            && EdgeReason::of($entry) !== EdgeReason::UnresolvedInterval);
    }

    /**
     * A failed timing check still needs review when the planner leaves the detected time unchanged.
     *
     * @param  list<array<string,mixed>>  $audit
     * @param  'start'|'end'  $edge
     * @param  list<array{start:float,end:float,window_rule?:string,word_timing?:string,unusable_stretches:list<array{0:float,1:float}>|null}>  $windows
     */
    public static function recordRejectedWindows(array &$audit, int $index, string $edge, float $original, float $time, array $windows): void
    {
        if ($windows === []) {
            return;
        }
        $key = self::indexIn($audit, $index, $edge);
        if ($key === null) {
            $audit[] = self::placed($index, $edge, $original, $time, EdgeReason::UnusableWordTimes,
                [...self::NO_WORDS, 'rejected_windows' => $windows])->toArray();

            return;
        }
        $audit[$key]['rejected_windows'] = [...($audit[$key]['rejected_windows'] ?? []), ...$windows];
    }

    /**
     * Sends an edge to review where it rests on words whose times cannot be trusted, and forgets every other rejected
     * decode. It rests on them where the edge would cross sound if they were said as early or as late as they could have
     * been ({@see OutputEdgeEvidence::withUntrustedWordsMoved()}); a decode that kept no words cannot be tried, so any
     * edge read from one is reviewed.
     *
     * A song's end is reviewed only for such a lost decode. It is read from the music as well as the words, and every one
     * heard of those that badly timed words could have moved was right (#1561).
     *
     * @param  list<array<string,mixed>>  $audit
     * @param  list<array{start_time:float,end_time:float}>  $detected
     * @param  list<array{start_time:float,end_time:float}>  $spans
     * @param  list<list<array{start_time:float,end_time:float}>>  $moved  The spans as they come out with those words moved
     * @return list<array<string,mixed>>
     */
    public static function reviewUntrustedTimes(array $audit, array $detected, array $spans, array $moved, ?SoundLevels $levels, bool $songEnds): array
    {
        $rests = [];
        foreach ($spans as $index => $span) {
            foreach ($songEnds ? ['start'] : ['start', 'end'] as $edge) {
                $times = [$span[$edge.'_time'], ...array_map(static fn (array $other): float => $other[$index][$edge.'_time'] ?? INF, $moved)];
                [$from, $to] = [min($times), max($times)];
                if ($to - $from > 0.001 && ($levels === null || $to === INF || $levels->soundBetween($from, $to))) {
                    $rests[$index][$edge] = $to === INF ? [] : [round($from, 3), round($to, 3)];
                    if (self::indexIn($audit, $index, $edge) === null) {
                        $audit[] = self::placed($index, $edge, $detected[$index][$edge.'_time'], $span[$edge.'_time'], EdgeReason::UnusableWordTimes, self::NO_WORDS)->toArray();
                    }
                }
            }
        }

        $reviewed = [];
        foreach ($audit as $key => $entry) {
            $lost = array_values(array_filter($entry['rejected_windows'] ?? [], static fn (array $window): bool => $window['unusable_stretches'] === null));
            $range = $key === self::indexIn($audit, $entry['span_index'], $entry['edge']) ? $rests[$entry['span_index']][$entry['edge']] ?? null : null;
            $reason = EdgeReason::of($entry);
            unset($entry['rejected_windows']);
            if ($lost === [] && $range === null) {
                // An entry made only to carry the rejection has nothing else to say.
                if ($reason !== EdgeReason::UnusableWordTimes) {
                    $reviewed[] = $entry;
                }

                continue;
            }
            $entry = [...$entry, ...($lost === [] ? [] : ['rejected_windows' => $lost]), ...($range === null ? [] : ['could_be_between' => $range])];
            $reviewed[] = $reason?->isUnresolved() ? $entry : [...$entry, 'proposed_reason' => $entry['reason'], 'reason' => EdgeReason::UnusableWordTimes->value];
        }

        return $reviewed;
    }

    /**
     * Whether the operator placed an edge, by an answer to a refusal or by ear, so that no rule moves it.
     *
     * @param  list<array<string, mixed>>  $audit
     * @param  'start'|'end'  $edge
     */
    public static function isTheOperators(array $audit, int $spanIndex, string $edge): bool
    {
        return array_any($audit, static fn (array $entry): bool => $entry['span_index'] === $spanIndex && $entry['edge'] === $edge
            && EdgeReason::of($entry)?->isTheOperators() === true);
    }

    /**
     * The audit with an edge moved by a later rule: its entry amended, or a new one where nothing had placed the edge.
     *
     * @param  list<array<string, mixed>>  $audit
     * @param  'start'|'end'  $edge
     * @param  float  $original  Where detection put the edge, for an edge with no entry yet
     * @param  array<string, mixed>  $evidence  What the rule records, on an amended entry and a new one alike
     * @param  bool  $keepsReason  Whether an amended entry keeps the reason of the rule that first placed the edge
     * @param  array<string, mixed>  $whenNew  What only a new entry records
     * @return list<array<string, mixed>>
     */
    public static function amend(array $audit, int $spanIndex, string $edge, float $original, float $time, EdgeReason $reason, array $evidence, bool $keepsReason = false, array $whenNew = []): array
    {
        $index = self::indexIn($audit, $spanIndex, $edge);

        if ($index === null) {
            $audit[] = self::placed($spanIndex, $edge, $original, $time, $reason, [...self::NO_WORDS, ...$whenNew, ...$evidence])->toArray();

            return $audit;
        }

        $moved = $time - (float) $audit[$index]['original_time'];
        $audit[$index] = [...$audit[$index], 'time' => $time, 'seconds_moved' => $moved, 'seconds_added' => abs($moved),
            ...($keepsReason ? [] : ['reason' => $reason->value]), ...$evidence];

        return $audit;
    }

    /** @return array<string, mixed> The entry as a plan stores it */
    public function toArray(): array
    {
        return ['span_index' => $this->spanIndex, 'edge' => $this->edge, 'original_time' => $this->originalTime, 'time' => $this->time,
            'seconds_added' => abs($this->time - $this->originalTime), 'seconds_moved' => $this->time - $this->originalTime,
            'reason' => $this->reason->value, 'text_disagreement' => false, ...$this->evidence];
    }
}
