<?php

declare(strict_types=1);

namespace App\Services\ChurchService;

use App\Models\MediaProcessingLog;
use App\Models\ServiceSection;
use App\Services\ChurchService\OutputEdges\OutputPasses\UnresolvedIntervals;
use InvalidArgumentException;

/**
 * The checks an output's final spans must pass after every adjustment — membership, review,
 * cue-safe widening and merging — before extraction may execute them (S6). Kept apart from
 * how each plan is composed, so a sermon and a section candidate are judged by the same rules.
 *
 * Spans no recording could hold are refused outright: they mean a defect upstream, not a
 * question for an operator. Spans that are possible but would publish the wrong content are
 * returned as violations, which send the plan to review.
 */
class PublicationPlanValidator
{
    public function __construct(private readonly CueSafeExtractionPlan $cutPlans) {}

    /**
     * @param  list<ServiceSection>  $selected  The sections the output publishes
     * @param  list<array{start_time: float, end_time: float}>  $spans  The final cut, after every adjustment
     * @param  list<array<string, mixed>>  $edges  The cut's `cue_edge_widening` audit, one span per selected section
     * @param  list<array{interval: array{0: float, 1: float}, section_id: int}>  $unresolvedIntervals  The cut's `unresolved_intervals`
     * @param  list<array{start_time: float, end_time: float}>|null  $audioSpans  The MP3's own spans (J4b), if it has any
     * @return list<array{kind: 'unresolved_interval_left_out'|'selected_section_not_cut'|'crosses_held_section'|'edge_unresolved'|'operator_edge_refused', section_ids: list<int>}>
     */
    public function validate(MediaProcessingLog $log, array $selected, array $spans, array $edges = [], array $unresolvedIntervals = [], ?array $audioSpans = null): array
    {
        $this->refuseImpossible($log, $spans);

        $violations = [];

        // An edge may move inward to a pause and spans may merge, but each chosen section
        // must still reach the output.
        $dropped = array_values(array_map(
            static fn (ServiceSection $section): int => $section->id,
            array_filter($selected, static fn (ServiceSection $section): bool => ! array_any(
                $spans,
                static fn (array $span): bool => $span['start_time'] < (float) $section->end_time && $span['end_time'] > (float) $section->start_time,
            )),
        ));

        if ($dropped !== []) {
            $violations[] = ['kind' => 'selected_section_not_cut', 'section_ids' => $dropped];
        }

        // Selected sections answer for their own holds; a widened edge must not carry another
        // section's held content in, whatever authority the selected sections have (F09).
        $crossed = $this->cutPlans->heldSectionsCrossed(
            $log,
            $spans,
            array_map(static fn (ServiceSection $section): int => $section->id, $selected),
        );

        if ($crossed !== []) {
            $violations[] = ['kind' => 'crosses_held_section', 'section_ids' => $crossed];
        }

        // An edge the words could not place keeps every occurrence of its cue, which may carry
        // in words that are not this output's (F03); it is asked, not cut.
        $unresolved = array_values(array_unique(array_filter(array_map(
            static fn (array $edge): ?int => ($selected[$edge['span_index']] ?? null)?->id,
            CueSafeExtractionPlan::unresolvedEdges($edges),
        ))));

        if ($unresolved !== []) {
            $violations[] = ['kind' => 'edge_unresolved', 'section_ids' => $unresolved];
        }

        // Speech nobody could transcribe goes whole into the output beside it (F11). Whatever took it back out, in the
        // picture or only in the MP3, disagrees with the classifier that heard it, so it is asked, not cut.
        $leftOut = [...UnresolvedIntervals::leftOut($unresolvedIntervals, $spans), ...($audioSpans === null ? [] : UnresolvedIntervals::leftOut($unresolvedIntervals, $audioSpans))];

        if ($leftOut !== []) {
            $violations[] = ['kind' => 'unresolved_interval_left_out', 'section_ids' => array_values(array_unique(array_column($leftOut, 'section_id')))];
        }

        // An operator's edge the plan could not apply is never dropped: the plan waits for it.
        $refused = array_values(array_unique(array_filter(array_column(CueSafeExtractionPlan::refusedOperatorEdges($edges), 'section_id'), is_int(...))));

        if ($refused !== []) {
            $violations[] = ['kind' => 'operator_edge_refused', 'section_ids' => $refused];
        }

        return $violations;
    }

    /** @param  list<array{start_time: float, end_time: float}>  $spans */
    private function refuseImpossible(MediaProcessingLog $log, array $spans): void
    {
        if ($spans === []) {
            throw new InvalidArgumentException('A publication plan must cut at least one span');
        }

        $previousEnd = 0.0;

        foreach ($spans as $span) {
            $start = $span['start_time'];
            $end = $span['end_time'];

            if (! is_finite($start) || ! is_finite($end) || $start < $previousEnd || $end <= $start
                || ($log->duration !== null && $end > $log->duration + 0.001)) {
                throw new InvalidArgumentException('Final cut bounds are unordered, overlapping or outside source');
            }

            $previousEnd = $end;
        }
    }
}
