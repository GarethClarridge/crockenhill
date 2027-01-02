<?php

declare(strict_types=1);

namespace App\Services\ChurchService\OutputEdges\OutputPasses;

use App\Services\ChurchService\OutputEdges\EdgeDecision;
use App\Services\ChurchService\OutputEdges\EdgeReason;
use App\Services\ChurchService\OutputEdges\OutputEdgeEvidence;
use App\Services\ChurchService\Structure\ServiceStructureValidator;
use App\Services\ChurchService\Structure\UntranscribedSpeechBeforeSection;
use App\Services\Media\Audio\UntranscribedSpeechRecovery;
use InvalidArgumentException;

/** Speech recovery could not decode, taken into every output that borders it (F11). */
class UnresolvedIntervals
{
    /** Seconds within which a section's bound borders an unresolved interval. */
    private const INTERVAL_REACH = 0.5;

    /** Seconds by which two copies of one cut may differ, as a candidate already cut is compared with its plan. */
    private const SAME_CUT = 0.01;

    /**
     * Speech recovery tried and could not decode, recorded as an F11 interval on the section after
     * it and as a failed attempt on the run, goes whole into every output whose spans border it: the cut is widened after
     * the last rule that places an edge, so none takes it back, and before the plan is validated, so held content
     * still blocks it. Within one output the widened spans merge, and the interval is cut once.
     * A song's output is not widened (operator, 2026-12-04, 1277 §3475: 19 s of untranscribable
     * talking ended "Our God is a great big God"): the item beside it still takes the interval.
     *
     * A cut that already covers the interval is not widened and leaves no entry in the audit: what an output must hold
     * is {@see self::required()}, never read from the audit.
     *
     * @param  list<array{start_time: float, end_time: float}>  $sectionSpans  The spans as the sections bound them
     * @param  list<array{start_time: float, end_time: float}>  $spans  The spans with their edges placed
     * @param  list<array<string, mixed>>  $audit
     * @return list<array{start_time: float, end_time: float}>
     */
    public function apply(OutputEdgeEvidence $evidence, array $sectionSpans, array $spans, array &$audit): array
    {
        $intervals = $this->undecoded($evidence);

        if ($intervals === []) {
            return $spans;
        }

        foreach ($sectionSpans as $index => $bounds) {
            foreach ($this->bordering($intervals, $bounds) as $interval) {
                [$from, $to] = $interval['interval'];
                $widened = ['start_time' => min($spans[$index]['start_time'], $from), 'end_time' => max($spans[$index]['end_time'], $to)];

                foreach (['start' => [$spans[$index]['start_time'], $widened['start_time']], 'end' => [$spans[$index]['end_time'], $widened['end_time']]] as $edge => [$was, $time]) {
                    if (abs($time - $was) >= 0.001) {
                        $audit[] = EdgeDecision::placed($index, $edge, $was, $time, EdgeReason::UnresolvedInterval,
                            ['interval' => [$from, $to], 'section_id' => $interval['section_id'], 'recovery' => $interval['recovery']])->toArray();
                    }
                }

                $spans[$index] = $widened;
            }
        }

        usort($spans, static fn (array $a, array $b): int => $a['start_time'] <=> $b['start_time']);

        return $spans;
    }

    /**
     * The intervals an output's final spans must hold between them, whether or not the cut had to be widened for them.
     *
     * Only an edge the operator set by ear takes any of one out, and nothing is required past the recording's end. An
     * answer to a refused edge does not: it chose between words, and this speech has none.
     *
     * @param  list<array{start_time: float, end_time: float}>  $sectionSpans  The spans as the sections bound them
     * @param  list<array<string, mixed>>  $audit  The finished plan's `cue_edge_widening`
     * @return list<array{interval: array{0: float, 1: float}, section_id: int}>
     */
    public function required(OutputEdgeEvidence $evidence, array $sectionSpans, array $audit): array
    {
        $intervals = $this->undecoded($evidence);
        $from = 0.0;
        $until = $evidence->duration === null ? INF : (float) $evidence->duration;

        foreach ($audit as $entry) {
            if (EdgeReason::of($entry) === EdgeReason::OperatorSetEdge) {
                $entry['edge'] === 'start' ? $from = max($from, (float) $entry['time']) : $until = min($until, (float) $entry['time']);
            }
        }

        $required = [];

        foreach ($sectionSpans as $bounds) {
            foreach ($this->bordering($intervals, $bounds) as $interval) {
                $kept = [max($from, $interval['interval'][0]), min($until, $interval['interval'][1])];

                if ($kept[1] - $kept[0] >= 0.001) {
                    $required[implode(' ', $interval['interval'])] = ['interval' => $kept, 'section_id' => $interval['section_id']];
                }
            }
        }

        return array_values($required);
    }

    /**
     * The required intervals that spans, taken together, do not hold whole. Spans that meet are one stretch.
     *
     * @param  list<array{interval: array{0: float, 1: float}, section_id: int}>  $required  As {@see self::required()} gives them
     * @param  list<array{start_time: float, end_time: float}>  $spans  In time order
     * @return list<array{interval: array{0: float, 1: float}, section_id: int}>
     */
    public static function leftOut(array $required, array $spans): array
    {
        return array_values(array_filter($required, static function (array $needed) use ($spans): bool {
            [$heldTo, $to] = $needed['interval'];

            foreach ($spans as $span) {
                if ($span['start_time'] <= $heldTo + self::SAME_CUT) {
                    $heldTo = max($heldTo, $span['end_time']);
                }
            }

            return $heldTo < $to - self::SAME_CUT;
        }));
    }

    /**
     * The intervals that border a part: they overlap it, or lie between its bound and the section beside it.
     *
     * @param  list<array{interval: array{0: float, 1: float}, section_id: int, after_start: float, before_end: float|null, recovery: list<array{start: float, end: float, words: int}>}>  $intervals
     * @param  array{start_time: float, end_time: float}  $bounds
     * @return list<array{interval: array{0: float, 1: float}, section_id: int, after_start: float, before_end: float|null, recovery: list<array{start: float, end: float, words: int}>}>
     */
    private function bordering(array $intervals, array $bounds): array
    {
        return array_values(array_filter($intervals, static fn (array $interval): bool => ($bounds['start_time'] < $interval['interval'][1] && $bounds['end_time'] > $interval['interval'][0])
            || abs($bounds['start_time'] - $interval['after_start']) <= self::INTERVAL_REACH
            || ($interval['before_end'] !== null && abs($bounds['end_time'] - $interval['before_end']) <= self::INTERVAL_REACH)));
    }

    /**
     * The recorded intervals recovery tried and failed on. A marker no failed attempt stands behind is stale, and must
     * not undo a repair (1025 §1373).
     *
     * @return list<array{interval: array{0: float, 1: float}, section_id: int, after_start: float, before_end: float|null, recovery: list<array{start: float, end: float, words: int}>}>
     */
    private function undecoded(OutputEdgeEvidence $evidence): array
    {
        $marked = $this->unresolvedIntervals($evidence);

        if ($marked === []) {
            return [];
        }

        $recorded = $evidence->recorded(UntranscribedSpeechRecovery::METADATA_KEY);
        $undecoded = [];

        foreach ($marked as $interval) {
            [$from, $to] = $interval['interval'];
            $attempts = array_values(array_filter(is_array($recorded) ? $recorded : [], static fn (mixed $attempt): bool => is_array($attempt)
                && (float) ($attempt['start'] ?? INF) < $to && (float) ($attempt['end'] ?? -INF) > $from));

            if (array_any($attempts, static fn (array $attempt): bool => (int) ($attempt['cues'] ?? 0) === 0)) {
                $undecoded[] = [...$interval, 'recovery' => array_map(
                    static fn (array $attempt): array => ['start' => (float) $attempt['start'], 'end' => (float) $attempt['end'], 'words' => (int) ($attempt['words'] ?? 0)], $attempts)];
            }
        }

        return $undecoded;
    }

    /**
     * The F11 intervals the run's sections still record, with the bounds of the two sections
     * either side: the song before and the section that records it.
     *
     * @return list<array{interval: array{0: float, 1: float}, section_id: int, after_start: float, before_end: float|null}>
     */
    private function unresolvedIntervals(OutputEdgeEvidence $evidence): array
    {
        $intervals = [];
        $previous = null;

        foreach ($evidence->sections() as $section) {
            $before = $previous;
            $previous = $section;

            if (! in_array(ServiceStructureValidator::FLAG_UNTRANSCRIBED_SPEECH_BEFORE_SECTION, $section->metadata->reviewFlags ?? [], true)) {
                continue;
            }

            $notes = $section->metadata->raw['ai_notes'] ?? [];

            foreach (is_array($notes) ? $notes : [] as $note) {
                $interval = is_string($note) ? UntranscribedSpeechBeforeSection::interval($note) : null;

                if ($interval !== null) {
                    $intervals[] = ['interval' => $interval, 'section_id' => $section->id, 'after_start' => (float) $section->start_time,
                        'before_end' => $before !== null ? (float) $before->end_time : null];
                }
            }
        }

        return $intervals;
    }

    /**
     * A plan's recorded `unresolved_intervals`, checked back into their shape.
     *
     * @return list<array{interval: array{0: float, 1: float}, section_id: int}>
     */
    public static function recorded(mixed $value): array
    {
        if (! is_array($value)) {
            throw new InvalidArgumentException('Recorded unresolved intervals are malformed.');
        }

        $intervals = [];

        foreach ($value as $entry) {
            $from = data_get($entry, 'interval.0');
            $to = data_get($entry, 'interval.1');
            $sectionId = data_get($entry, 'section_id');

            if (! (is_int($from) || is_float($from)) || ! (is_int($to) || is_float($to)) || ! is_int($sectionId)) {
                throw new InvalidArgumentException('Recorded unresolved intervals are malformed.');
            }

            $intervals[] = ['interval' => [(float) $from, (float) $to], 'section_id' => $sectionId];
        }

        return $intervals;
    }
}
