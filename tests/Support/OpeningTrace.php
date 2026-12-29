<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Actions\TrimPlannedSermon;
use App\Services\ChurchService\OutputEdges\EdgeReason;
use App\Services\ChurchService\OutputEdges\OutputPasses\OutOfDeadFeed;

/**
 * Where a captured spoken output opens, which rule put it there, what protects it, and every move before that.
 *
 * The last start entry in an audit is not always the one that stands: a rule may amend the edge's first entry, and
 * {@see OutOfDeadFeed} keeps that entry's reason when it does.
 */
final class OpeningTrace
{
    /** The reason given for a start no rule moved. */
    public const string DETECTED = 'where detection put it';

    /** The trim a sermon's opening takes when it is cut, after its plan ({@see TrimPlannedSermon}). */
    public const string SERMON_TRIM = 'sermon_leading_quiet';

    private const float SAME_TIME = 0.001;

    /**
     * @param  array<string, mixed>  $output  One output of a recording, as capture-archive.php writes it
     * @return array{start: float, placed_by: string|null, protections: list<string>, moves: list<array{reason: string, to: float|null}>}|null Null where nothing was planned; `placed_by` is null where no move explains the start
     */
    public static function of(array $output): ?array
    {
        $plan = $output['plan'] ?? null;
        $start = $plan['segments'][0]['start_time'] ?? null;

        if ($start === null) {
            return null;
        }

        $audit = $plan['cue_edge_widening'] ?? $plan['metadata']['cue_edge_widening'] ?? [];
        $moves = [];
        $protections = [];

        foreach ($audit as $entry) {
            if ($entry['span_index'] !== 0 || $entry['edge'] !== 'start') {
                continue;
            }

            $moves[] = ['reason' => $entry['reason'], 'to' => self::placedTime($entry)];

            if (EdgeReason::of($entry)?->isTheOperators() === true) {
                $protections[] = sprintf('the operator placed it at %.2f', $entry['time']);
            }
        }

        foreach ($audit as $entry) {
            if ($entry['span_index'] === 0 && $entry['edge'] === 'start' && isset($entry['dead_feed'])) {
                $moves = self::withDeadFeed($moves, (float) $entry['dead_feed']['placed_time'], (float) $entry['dead_feed']['time']);
            }
        }

        foreach ($audit as $entry) {
            if ($entry['span_index'] === 0 && $entry['edge'] === 'start' && $entry['reason'] === EdgeReason::OperatorSetEdge->value) {
                $moves = self::withTheOperatorsLast($moves, $entry);
            }
        }

        foreach ($plan['unresolved_intervals'] ?? $plan['metadata']['unresolved_intervals'] ?? [] as $needed) {
            $protections[] = sprintf('speech nobody could transcribe, %.2f to %.2f', ...$needed['interval']);
        }

        $standing = array_find(array_reverse($moves), static fn (array $move): bool => $move['to'] !== null && abs($move['to'] - $start) <= self::SAME_TIME);
        $placedBy = $moves === [] ? self::DETECTED : ($standing['reason'] ?? null);
        $final = $output['final']['segments'][0]['start_time'] ?? $start;

        if (abs($final - $start) > self::SAME_TIME) {
            $moves[] = ['reason' => self::SERMON_TRIM, 'to' => (float) $final];
            $placedBy = self::SERMON_TRIM;
        }

        return ['start' => (float) $final, 'placed_by' => $placedBy, 'protections' => $protections, 'moves' => $moves];
    }

    /**
     * Where an entry's own rule put the start, or null where dead feed or the operator has written over it.
     *
     * @param  array<string, mixed>  $entry
     */
    private static function placedTime(array $entry): ?float
    {
        return isset($entry['dead_feed']) || $entry['reason'] === EdgeReason::OperatorSetEdge->value ? null : (float) $entry['time'];
    }

    /**
     * The operator's start is applied after every rule, but it is written over the edge's first entry, which says what
     * that rule was and where the last rule had left the start.
     *
     * @param  list<array{reason: string, to: float|null}>  $moves
     * @param  array<string, mixed>  $entry
     * @return list<array{reason: string, to: float|null}>
     */
    private static function withTheOperatorsLast(array $moves, array $entry): array
    {
        $first = array_find_key($moves, static fn (array $move): bool => $move['reason'] === EdgeReason::OperatorSetEdge->value);
        $planned = $entry['planned_reason'] ?? null;

        if ($planned === null) {
            array_splice($moves, $first, 1);
        } else {
            $elsewhere = array_any($moves, static fn (array $move): bool => $move['to'] !== null && abs($move['to'] - $entry['planned_time']) <= self::SAME_TIME);
            $moves[$first] = ['reason' => $planned, 'to' => $moves[$first]['to'] ?? ($elsewhere ? null : (float) $entry['planned_time'])];
        }

        return [...$moves, ['reason' => EdgeReason::OperatorSetEdge->value, 'to' => (float) $entry['time']]];
    }

    /**
     * The move out of a dead feed, after the move that gave the start it began from.
     *
     * @param  list<array{reason: string, to: float|null}>  $moves
     * @return list<array{reason: string, to: float|null}>
     */
    private static function withDeadFeed(array $moves, float $from, float $to): array
    {
        $before = array_find_key(array_reverse($moves, true), static fn (array $move): bool => $move['to'] !== null && abs($move['to'] - $from) <= self::SAME_TIME);

        if ($before === null) {
            // Nothing else gives that start, so the entry dead feed amended did.
            $before = array_find_key($moves, static fn (array $move): bool => $move['to'] === null) ?? -1;
            if ($before >= 0) {
                $moves[$before]['to'] = $from;
            }
        }

        array_splice($moves, $before + 1, 0, [['reason' => EdgeReason::DeadFeed->value, 'to' => $to]]);

        return $moves;
    }
}
