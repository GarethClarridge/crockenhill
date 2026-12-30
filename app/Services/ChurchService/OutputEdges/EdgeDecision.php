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
     * @param  list<array{start:float,end:float,window_rule?:string,word_timing?:string}>  $windows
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
