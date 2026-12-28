<?php

declare(strict_types=1);

namespace App\Services\Sermon;

use App\Jobs\ExtractSermon;
use App\Services\ChurchService\Structure\ServiceStructureValidator;
use App\Support\SermonAutoExtractionPolicy;

/**
 * Which check stopped a sermon cut, from the plan {@see SermonExtractionPlanResolver::resolve()} made.
 *
 * {@see ExtractSermon} parks every plan that needs review as `sermon_composition_review`. Before this,
 * it gave one message for all of them, so 30 of the 37 runs held on 2026-12-09 with a settled
 * composition read as composition questions when their cut edge was what remained open.
 */
final class SermonHoldBlockers
{
    /** Flags the composition's own risks put on the sermon: they echo a risk, never add a question. */
    private const COMPOSITION_ECHO_FLAGS = [
        SermonAutoExtractionPolicy::COMPOSITION_REVIEW_FLAG,
        ServiceStructureValidator::FLAG_SERMON_BOUNDARY_MATERIAL_RISK,
    ];

    /**
     * @param  array<string, mixed>  $planMetadata
     * @return array{message: string, blockers: list<array<string, mixed>>}
     */
    public static function fromPlan(array $planMetadata, int $segmentCount): array
    {
        $blockers = [];
        $sentences = [];

        $risks = array_values(array_filter(is_array($planMetadata['risks'] ?? null) ? $planMetadata['risks'] : [], is_array(...)));
        foreach ($risks as $risk) {
            $blockers[] = ['check' => 'composition_risk', 'kind' => (string) ($risk['kind'] ?? 'unknown'), 'detail' => (string) ($risk['detail'] ?? '')];
            $sentences[] = rtrim((string) ($risk['detail'] ?? 'A sermon composition question is open'), '.').'.';
        }

        foreach (is_array($planMetadata['review_state_blocked_sections'] ?? null) ? $planMetadata['review_state_blocked_sections'] : [] as $section) {
            if (! is_array($section)) {
                continue;
            }
            $flags = array_values(array_filter(is_array($section['flags'] ?? null) ? $section['flags'] : [], is_string(...)));
            if ($risks !== [] && $flags !== [] && array_diff($flags, self::COMPOSITION_ECHO_FLAGS) === []) {
                continue;
            }
            $id = (int) ($section['section_id'] ?? 0);
            $blockers[] = ['check' => 'section_review_state', 'section_id' => $id, 'flags' => $flags];
            $sentences[] = sprintf(
                'Section %d (%s) is flagged for review (%s): answer it on the service page.',
                $id,
                str_replace('_', ' ', (string) ($section['section_type'] ?? 'section')),
                $flags === [] ? 'needs manual review' : str_replace('_', ' ', implode(', ', $flags)),
            );
        }

        foreach (is_array($planMetadata['plan_violations'] ?? null) ? $planMetadata['plan_violations'] : [] as $violation) {
            if (! is_array($violation)) {
                continue;
            }
            $kind = (string) ($violation['kind'] ?? 'unknown');
            $ids = array_values(array_map(intval(...), is_array($violation['section_ids'] ?? null) ? $violation['section_ids'] : []));
            $blockers[] = ['check' => 'plan_violation', 'kind' => $kind, 'section_ids' => $ids];
            $at = $ids === [] ? '' : ' at section '.implode(', ', $ids);
            $sentences[] = match ($kind) {
                'edge_unresolved' => "The edge of the cut{$at} is unresolved: answer where it starts or ends on the service page.",
                'crosses_held_section' => "The cut reaches held content{$at}: settle that hold first.",
                'unresolved_interval_left_out' => "The cut leaves out speech nobody could transcribe{$at}: answer whether anything is missing from that section's start.",
                default => 'The planned cut fails validation ('.str_replace('_', ' ', $kind).")$at.",
            };
        }

        if ($blockers === [] && $segmentCount === 0) {
            return ['message' => 'No span of the recording could be planned for the sermon.', 'blockers' => [['check' => 'no_span']]];
        }

        if ($blockers === []) {
            return ['message' => 'Resolve the identified sermon sections and uncovered speech before extraction.', 'blockers' => []];
        }

        $message = implode(' ', $sentences);
        if ($risks === []) {
            $message = 'The sermon composition is settled, but the cut cannot be made yet. '.$message;
        }

        return ['message' => $message, 'blockers' => $blockers];
    }
}
