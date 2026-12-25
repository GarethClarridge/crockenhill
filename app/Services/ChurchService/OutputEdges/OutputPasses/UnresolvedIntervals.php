<?php

declare(strict_types=1);

namespace App\Services\ChurchService\OutputEdges\OutputPasses;

use App\Services\ChurchService\OutputEdges\EdgeDecision;
use App\Services\ChurchService\OutputEdges\EdgeReason;
use App\Services\ChurchService\OutputEdges\OutputEdgeEvidence;
use App\Services\ChurchService\Structure\ServiceStructureValidator;
use App\Services\ChurchService\Structure\UntranscribedSpeechBeforeSection;
use App\Services\Media\Audio\UntranscribedSpeechRecovery;

/** Speech recovery could not decode, taken into every output that borders it (F11). */
class UnresolvedIntervals
{
    /** Seconds within which a section's bound borders an unresolved interval. */
    private const INTERVAL_REACH = 0.5;

    /**
     * Speech recovery tried and could not decode, recorded as an F11 interval on the section after
     * it and as a failed attempt on the run, goes whole into every output whose spans border it: the cut is widened after its edges are
     * placed, so no edge rule takes it back, and before the plan is validated, so held content
     * still blocks it. Within one output the widened spans merge, and the interval is cut once.
     * A song's output is not widened (operator, 2026-12-04, 1277 §3475: 19 s of untranscribable
     * talking ended "Our God is a great big God"): the item beside it still takes the interval.
     *
     * @param  list<array{start_time: float, end_time: float}>  $sectionSpans  The spans as the sections bound them
     * @param  list<array{start_time: float, end_time: float}>  $spans  The spans with their edges placed
     * @param  list<array<string, mixed>>  $audit
     * @return list<array{start_time: float, end_time: float}>
     */
    public function apply(OutputEdgeEvidence $evidence, array $sectionSpans, array $spans, array &$audit): array
    {
        $intervals = $this->unresolvedIntervals($evidence);

        if ($intervals === []) {
            return $spans;
        }

        $attempts = $evidence->recorded(UntranscribedSpeechRecovery::METADATA_KEY) ?? [];

        foreach ($sectionSpans as $index => $bounds) {
            foreach ($intervals as $interval) {
                [$from, $to] = $interval['interval'];
                $borders = ($bounds['start_time'] < $to && $bounds['end_time'] > $from)
                    || abs($bounds['start_time'] - $interval['after_start']) <= self::INTERVAL_REACH
                    || ($interval['before_end'] !== null && abs($bounds['end_time'] - $interval['before_end']) <= self::INTERVAL_REACH);

                // Only speech recovery tried and failed on: a marker no failed attempt stands
                // behind is stale, and must not undo a repair (1025 §1373).
                $failed = array_any(is_array($attempts) ? $attempts : [], static fn (mixed $attempt): bool => is_array($attempt)
                    && (int) ($attempt['cues'] ?? 0) === 0 && (float) ($attempt['start'] ?? INF) < $to && (float) ($attempt['end'] ?? -INF) > $from);

                if (! $borders || ! $failed) {
                    continue;
                }

                $recovery = array_values(array_map(
                    static fn (array $attempt): array => ['start' => (float) $attempt['start'], 'end' => (float) $attempt['end'], 'words' => (int) ($attempt['words'] ?? 0)],
                    array_filter(is_array($attempts) ? $attempts : [], static fn (mixed $attempt): bool => is_array($attempt)
                        && (float) ($attempt['start'] ?? INF) < $to && (float) ($attempt['end'] ?? -INF) > $from),
                ));
                $widened = ['start_time' => min($spans[$index]['start_time'], $from), 'end_time' => max($spans[$index]['end_time'], $to)];

                foreach (['start' => [$spans[$index]['start_time'], $widened['start_time']], 'end' => [$spans[$index]['end_time'], $widened['end_time']]] as $edge => [$was, $time]) {
                    if (abs($time - $was) >= 0.001) {
                        $audit[] = EdgeDecision::placed($index, $edge, $was, $time, EdgeReason::UnresolvedInterval,
                            ['interval' => [$from, $to], 'section_id' => $interval['section_id'], 'recovery' => $recovery])->toArray();
                    }
                }

                $spans[$index] = $widened;
            }
        }

        usort($spans, static fn (array $a, array $b): int => $a['start_time'] <=> $b['start_time']);

        return $spans;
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
}
