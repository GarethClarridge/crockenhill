<?php

declare(strict_types=1);

namespace App\Services\ChurchService\OutputEdges\OutputPasses;

use App\Models\ServiceSection;
use App\Services\ChurchService\CueSafeExtractionPlan;
use App\Services\ChurchService\OutputEdgeAnswers;
use App\Services\ChurchService\OutputEdges\EdgeDecision;
use App\Services\ChurchService\OutputEdges\EdgeReason;
use App\Services\ChurchService\OutputEdges\EdgeTimings;
use App\Services\ChurchService\OutputEdges\OutputEdgeEvidence;
use App\Services\ChurchService\Structure\SongMusicalIntroduction;
use App\Support\ServiceTimestamp;
use Illuminate\Support\Collection;

/** The start and end the operator set by ear. */
class OperatorEdges
{
    /**
     * The operator's start and end for this output ({@see OutputEdgeAnswers}), set by ear: applied
     * last, after the edge rules, the dead-feed rule (E18's order) and the unresolved intervals, so
     * no word-timing move takes them back. The planner's own edge is kept beside the answer.
     *
     * An answer is refused, and the planner's edge stands, where it would leave a part out, fall
     * outside the recording, or, moved outward past the planner's edge, cut into a section this
     * output does not include. Content the planner already reaches is not new: 1224's end, carried
     * into the hymn, may be set anywhere inside that stretch. A song's start may reach back into a
     * spoken section before it: "An intro to the song can also be the end of the sermon" (10-24,
     * 1149 §2219), as the musical-introduction rule crosses into a talk's tail
     * ({@see SongMusicalIntroduction::STOPS_AT}); another song or music before the service is not. The validator refuses a plan with a
     * refused answer ({@see CueSafeExtractionPlan::refusedOperatorEdges()}), so it is changed, never silently dropped.
     *
     * @param  list<array{start_time: float, end_time: float}>  $sectionSpans
     * @param  list<array{start_time: float, end_time: float}>  $spans
     * @param  list<array<string, mixed>>  $audit
     * @return list<array{start_time: float, end_time: float}>
     */
    public function apply(OutputEdgeEvidence $evidence, array $sectionSpans, array $spans, array &$audit, ?OutputEdgeAnswers $answers): array
    {
        if ($answers === null || $answers->isEmpty() || $spans === []) {
            return $spans;
        }

        $others = $evidence->sections()->filter(static fn (ServiceSection $section): bool => ! in_array($section->id, $answers->outputSectionIds, true))->values();
        $ownerIsSong = $evidence->songSections()->contains(static fn (ServiceSection $song): bool => $song->id === $answers->ownerSectionId);

        foreach ($answers->answers as $edge => $answer) {
            $index = $edge === 'start' ? array_key_first($spans) : array_key_last($spans);
            $key = $edge === 'start' ? 'start_time' : 'end_time';
            $planned = $edge === 'start' ? $spans[$index]['start_time'] : $spans[$index]['end_time'];
            $time = (float) $answer['time'];
            $record = ['section_id' => $answers->ownerSectionId, ...$answer];
            $refusal = $this->operatorEdgeRefusal($evidence, $spans[$index], $edge, $planned, $time, $ownerIsSong && $edge === 'start'
                ? $others->filter(static fn (ServiceSection $section): bool => in_array($section->section_type, SongMusicalIntroduction::STOPS_AT, true))
                : $others);
            $entryKey = EdgeDecision::indexIn($audit, $index, $edge);
            if ($refusal === null && $ownerIsSong && $edge === 'end' && $entryKey !== null) {
                $refusal = $this->operatorSongEndRefusal($evidence, $time, $audit[$entryKey]);
            }
            $original = $entryKey === null ? (float) ($sectionSpans[$index][$key] ?? $planned) : (float) $audit[$entryKey]['original_time'];

            if ($refusal !== null) {
                $audit[] = EdgeDecision::placed($index, $edge, $original, $planned, EdgeReason::OperatorEdgeRefused,
                    [...EdgeDecision::NO_WORDS, 'seconds_added' => 0.0, 'seconds_moved' => 0.0, 'refusal' => $refusal, 'operator_edge' => $record])->toArray();

                continue;
            }

            $spans[$index] = $edge === 'start' ? ['start_time' => $time, 'end_time' => $spans[$index]['end_time']]
                : ['start_time' => $spans[$index]['start_time'], 'end_time' => $time];
            $audit = EdgeDecision::amend($audit, $index, $edge, $original, $time, EdgeReason::OperatorSetEdge,
                ['planned_reason' => $entryKey === null ? null : $audit[$entryKey]['reason'] ?? null, 'planned_time' => $planned, 'operator_edge' => $record]);
        }

        return $spans;
    }

    /** @param array<string, mixed> $entry */
    private function operatorSongEndRefusal(OutputEdgeEvidence $evidence, float $time, array $entry): ?string
    {
        $removal = $entry['voice_removal'] ?? null;
        if (! is_array($removal)) {
            return null;
        }
        $instruments = $removal['instruments'] ?? null;
        $window = is_array($instruments) && is_string($instruments['disk'] ?? null) && is_string($instruments['path'] ?? null)
            ? $evidence->instrumentsWindow(['disk' => $instruments['disk'], 'path' => $instruments['path']])
            : null;
        if ($window === null) {
            return 'The song end cannot be checked because the separated-audio window is missing. Restore its evidence before setting the end.';
        }
        if ($time < $window['start'] || $time > $window['end']) {
            return sprintf('The song end at %s is outside the separated-audio window (%s–%s). Choose an end inside that window so voice removal cannot leave a silent tail.',
                ServiceTimestamp::format($time), ServiceTimestamp::format($window['start']), ServiceTimestamp::format($window['end']));
        }

        return null;
    }

    /**
     * Why an operator's edge cannot be applied to its part, or null when it can.
     *
     * @param  array{start_time: float, end_time: float}  $span  The output's first part for a start, its last for an end
     * @param  Collection<int, ServiceSection>  $others  The run's sections this output does not cut
     */
    private function operatorEdgeRefusal(OutputEdgeEvidence $evidence, array $span, string $edge, float $planned, float $time, Collection $others): ?string
    {
        $at = ServiceTimestamp::format($time);

        if ($time < 0.0 || ($evidence->duration !== null && $time > (float) $evidence->duration + 0.001)) {
            return sprintf('The %s at %s is outside the recording.', $edge, $at);
        }

        if ($edge === 'start' ? $time >= $span['end_time'] - 0.001 : $time <= $span['start_time'] + 0.001) {
            return sprintf('The %s at %s would leave out the whole %s part (%s–%s).', $edge, $at, $edge === 'start' ? 'first' : 'last',
                ServiceTimestamp::format($span['start_time']), ServiceTimestamp::format($span['end_time']));
        }

        $outward = $edge === 'start' ? $time < $planned - 0.001 : $time > $planned + 0.001;

        if (! $outward) {
            return null;
        }

        [$from, $to] = [min($planned, $time), max($planned, $time)];

        foreach ($others as $section) {
            $overlap = min($to, (float) $section->end_time) - max($from, (float) $section->start_time);

            if ($overlap > EdgeTimings::CUE_BOUNDARY_TOLERANCE) {
                return sprintf('The %s at %s would cut %.1f s into “%s” (%s, §%d), which this output does not include. Move that section\'s bound first, or choose a time outside it.',
                    $edge, $at, $overlap, (string) $section->title, strtolower($section->section_type->label()), $section->id);
            }
        }

        return null;
    }
}
