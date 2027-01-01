<?php

declare(strict_types=1);

namespace App\Services\HistoricMedia;

use App\Services\ChurchService\Structure\ServiceStructureEnsembleRunner;
use RuntimeException;

class HistoricProcessingMetadataSerializer
{
    private const PORTABLE_KEYS = [
        'historic_import',
        'rms_log_path',
        'service_artifacts',
        'service_structure',
        'service_structure_result',
        'service_transcript_path',
        'service_transcript_unobservable_windows',
        'raw_service_transcript_path',
        'compressed_service_audio_path',
        'processing_fingerprint',
        'service_source',
        'source_capabilities',
        'incumbent_recording',
        'audio_treatment',
        // Each output's spans and duration; the destination reads them back (MediaProcessingLog).
        'trim',
        'sermon_extraction_plan',
        // Evidence for the cut: what J4 read to split a join, and why a span's opening moved.
        'join_check',
        'leading_quiet',
        'leading_quiet_spans',
        // As counts and its rule only; see portableSermonBinding().
        'sermon_binding',
    ];

    /** The fields of `trim` that describe the files: their spans, durations and how they were planned. */
    private const TRIM_FIELDS = [
        'original_duration',
        'final_duration',
        'observed_duration',
        'audio_duration',
        'trim_start',
        'trim_end',
        'segments',
        'audio_segments',
        'source',
        'strategy',
        'mode',
    ];

    /**
     * The fields of `sermon_extraction_plan` that travel. Its `sermon_boundary` and
     * `selected_section_ids` name local section rows, and `cue_edge_widening` is the edge audit,
     * which stays with the local review evidence; the sections the export carries are their result.
     */
    private const EXTRACTION_PLAN_FIELDS = [
        'source',
        'mode',
        'strategy',
        'reason',
        'segments',
        'audio_segments',
        'media_processing',
        'resolved_at',
    ];

    /**
     * Blocks that stay with this machine: local review history, replay and repair records,
     * runtime caches, and evidence the exported rows already carry in their own columns.
     *
     * Each was dropped without a decision before the list existed (2026-11-19, audio-only
     * plan B13). Listing them made the decision explicit, so a block nobody has classified
     * fails the export instead of vanishing from it.
     */
    private const LOCAL_ONLY_KEYS = [
        'analysed_transcript',
        'audio_compression',
        // Each bound row's columns before the run, by local sermon id, so retiring the run here restores
        // them (HistoricRunRetirement). At the destination the production mapping names the rows.
        'bound_rows_before_run',
        'cached_local_video_path',
        'concatenated_source_restage',
        'corpus_rerun',
        // Retiring the source run uses these local IDs to remove rows it created.
        'created_sermon_ids',
        'date_extraction_method',
        'embedded_id3_metadata',
        'exclusion',
        // Why the last attempt failed, in the exception's own words; `error_message` carries the text that is safe to send.
        'failure',
        'file_format',
        'final_video_path',
        'format_details',
        'held_sermon_span',
        'historic_failed_transcript_repairs',
        'historic_tail_recovery',
        'id3_metadata',
        'identity_correction',
        // The operator's D25 audit of uncovered speech: local review evidence, read by nothing in the pipeline.
        'interior_speech_audit',
        'manual_review',
        'media_outputs',
        'metadata_conflicts',
        'mime_type',
        'public_audio',
        'purge',
        're_extraction',
        // The decision travels on the sermon's own `recording_metadata`.
        'recording_tail',
        'reconciliation_triggers',
        // How the upload page joined the run's files; `service_source` carries the result.
        'recorded_parts',
        // The shortening comparison and the operator's acceptance of it judge this machine's incumbent.
        'recut_shortening',
        'recut_shortening_acceptance',
        'rescinded_exclusions',
        'retirement',
        'sermon_adopted',
        'sermon_bounds',
        'sermon_composition',
        'sermon_composition_review',
        'sermon_creation_completed_at',
        'sermon_derived_from_service_transcript',
        'sermon_series_suggestion',
        'service_extraction_method',
        'service_structure_ensemble_ruling_corrections',
        'service_structure_projection',
        'service_structure_reading_recheck',
        'service_transcript_content',
        'service_transcript_suspect_blocks',
        // What the silent-audio check measured.
        'silent_source',
        'speaker_identification',
        'stored_video',
        'superseded_transcript_recovery_replays',
        'transcript_content',
        'transcript_recovery_replay',
        // A record of each repair attempt; the repaired transcript and its unobservable windows travel.
        'transcript_repetition_repair',
        'transcript_span_repair',
        'unplaced_content_hold_records',
        'unresolved_edge_answers',
        'untranscribed_speech_recovery',
        'upload_time',
        'video_quality',
        'visual_analysis_progress',
    ];

    /**
     * Local-only keys the export drops rather than guards.
     *
     * `extracted_audio_path` and `extracted_segment_path` are staging-relative
     * working copies of paths the section and run records already carry through
     * the asset roles, so the metadata copy is runtime state. Left unlisted they
     * hit the path branch of `guardUnknownKey`, which is what made every pilot
     * run fail portable inventory.
     *
     * `service_structure_proposal` is a rejected structure proposal kept for
     * local review. It names local order-of-service item keys and describes a
     * revision that was never applied, so it is local review state; it is listed
     * here rather than left to the generic `proposal` guard, which still fails
     * closed for any proposal key nobody has classified.
     *
     * `service_structure_ensemble` and `service_structure_ensemble_rulings` are the
     * structure draws, their composition and the operator's answers to them. They are
     * evidence for local review and replay, bound to this machine's artifact disk and
     * to local order-of-service ids and operators; the review they served has already
     * shaped the sections the export carries. Their files stay with the local service
     * artifacts and its backups. `service_structure_recompose` is a pending instruction to
     * compose those draws again, naming a local attempt; it lives only until its job settles.
     *
     * `service_structure_retry` records why a detection was retried, and
     * `structure_redetection_snapshot` the sections copied aside before a re-detection,
     * with their local item ids. Both are local review history; the sections the export
     * carries are what they settled into (2026-10-15).
     */
    private const RUNTIME_KEYS = [
        'historic_promotion',
        'attempt_count',
        'enhanced_audio_file_path',
        'extracted_audio_path',
        'extracted_segment_path',
        'job_id',
        'owner_user_id',
        'queue_name',
        'retry_state',
        'service_structure_ensemble',
        'service_structure_ensemble_rulings',
        'service_structure_proposal',
        'service_structure_recompose',
        'service_structure_retry',
        'source_file_path',
        'structure_redetection_snapshot',
    ];

    /**
     * @param  array<string, mixed>  $metadata
     * @return array<string, mixed>
     */
    public function serialize(array $metadata): array
    {
        $portable = [];

        foreach ($metadata as $key => $value) {
            if (in_array($key, self::RUNTIME_KEYS, true) || in_array($key, self::LOCAL_ONLY_KEYS, true)) {
                continue;
            }

            if (! in_array($key, self::PORTABLE_KEYS, true)) {
                $this->guardUnknownKey($key, $value);

                throw new RuntimeException("Unclassified processing metadata: {$key}.");
            }

            if ($key === 'service_source' && is_array($value)) {
                $value = $this->portableServiceSource($value);
            }

            if ($key === 'incumbent_recording' && is_array($value)) {
                unset($value['sermon_id'], $value['audio_file_path']);
            }

            if ($key === 'historic_import' && is_array($value)) {
                $value = $this->portableHistoricImport($value);
            }

            if ($key === 'service_structure' && is_array($value)) {
                $value = $this->portableServiceStructure($value);
            }

            if ($key === 'sermon_binding' && is_array($value)) {
                $value = $this->portableSermonBinding($value);
            }

            if ($key === 'trim' && is_array($value)) {
                $value = $this->portableCut($key, $value, self::TRIM_FIELDS);
            }

            if ($key === 'sermon_extraction_plan' && is_array($value)) {
                $value = $this->portableCut($key, $value, self::EXTRACTION_PLAN_FIELDS);
            }

            if ($key === 'service_artifacts' && is_array($value)) {
                $value = array_values(array_filter(
                    $value,
                    static fn (mixed $artifact): bool => ! is_array($artifact)
                        || ($artifact['kind'] ?? null) !== ServiceStructureEnsembleRunner::ARTIFACT_KIND,
                ));
            }

            $this->guardPortableValue($key, $value);
            $portable[$key] = $value;
        }

        ksort($portable);

        return $portable;
    }

    /**
     * The sermon rows a run re-cuts are local ids, which mean nothing at the destination; there the
     * production mapping names the rows (ProductionSermonBinding). What must travel is how many
     * published parts the run absorbed and how many sections it linked, so a mapping that leaves an
     * absorbed row out is refused (review blocker 2, 2026-11-23). The block is idempotent: a block
     * already in this form is carried as it is.
     *
     * @param  array<string, mixed>  $binding
     * @return array{absorbed_parts: int, linked_sections: int, rule: string}
     */
    private function portableSermonBinding(array $binding): array
    {
        $count = static fn (string $ids, string $carried): int => is_array($binding[$ids] ?? null)
            ? count($binding[$ids])
            : (is_int($binding[$carried] ?? null) ? $binding[$carried] : 0);

        return [
            'absorbed_parts' => $count('absorbed_sermon_ids', 'absorbed_parts'),
            'linked_sections' => $count('linked_section_sermon_ids', 'linked_sections'),
            'rule' => (string) ($binding['rule'] ?? ''),
        ];
    }

    /**
     * A cut's record, kept to the listed fields. Its span lists carry only their two times, so a
     * span that names anything else (a section row, say) fails the export rather than travelling.
     *
     * @param  array<string, mixed>  $cut
     * @param  list<string>  $fields
     * @return array<string, mixed>
     */
    private function portableCut(string $key, array $cut, array $fields): array
    {
        $portable = array_intersect_key($cut, array_flip($fields));

        foreach (['segments', 'audio_segments'] as $spansKey) {
            foreach ((array) ($portable[$spansKey] ?? []) as $span) {
                if (! is_array($span) || array_diff(array_keys($span), ['start_time', 'end_time']) !== []) {
                    throw new RuntimeException("Portable processing metadata has a span with unexpected fields in {$key}.{$spansKey}.");
                }
            }
        }

        return $portable;
    }

    /**
     * A part's `source_key` names where its file sat on this machine. The part is bound by its
     * sha256 and size, which the map's own hash covers, so the local key is blanked rather than
     * carried; the map still verifies at the destination.
     *
     * @param  array<string, mixed>  $source
     * @return array<string, mixed>
     */
    private function portableServiceSource(array $source): array
    {
        if (! is_array($source['parts'] ?? null)) {
            return $source;
        }

        $source['parts'] = array_map(static function (mixed $part): mixed {
            if (is_array($part) && array_key_exists('source_key', $part)) {
                $part['source_key'] = '';
            }

            return $part;
        }, $source['parts']);

        return $source;
    }

    /**
     * Structure sections carry `oos_item_id`, the local primary key of the
     * order-of-service item a section was aligned to. That identity means
     * nothing at the destination — the same service is a different row there —
     * so it is dropped rather than carried.
     *
     * Only this one known-local key is removed. Anything else identity-bearing
     * that appears in `service_structure` later still reaches `guardPortableValue`
     * and fails the export closed, which is the behaviour that surfaced this
     * field in the first place.
     *
     * @param  array<string, mixed>  $structure
     * @return array<string, mixed>
     */
    private function portableServiceStructure(array $structure): array
    {
        if (! is_array($structure['sections'] ?? null)) {
            return $structure;
        }

        $sections = [];

        foreach ($structure['sections'] as $section) {
            if (is_array($section)) {
                unset($section['oos_item_id']);
            }

            $sections[] = $section;
        }

        $structure['sections'] = $sections;

        return $structure;
    }

    /**
     * @param  array<string, mixed>  $historicImport
     * @return array<string, mixed>
     */
    private function portableHistoricImport(array $historicImport): array
    {
        $sources = [];

        foreach ($historicImport['sources'] ?? [] as $source) {
            if (! is_array($source)) {
                continue;
            }

            $sources[] = [
                'sha256' => $source['sha256'] ?? null,
                'size' => $source['size'] ?? null,
            ];
        }

        return array_filter([
            'tag' => $historicImport['tag'] ?? null,
            'concatenation' => $historicImport['concatenation'] ?? null,
            'codec_fingerprint' => $historicImport['codec_fingerprint'] ?? null,
            'sources' => $sources,
            'editorial_facts' => $this->portableEditorialFacts($historicImport['editorial_facts'] ?? null),
            'scripture_passage_outcomes' => $this->portableScripturePassageOutcomes(
                $historicImport['scripture_passage_outcomes'] ?? null
            ),
        ], fn (mixed $value): bool => $value !== null);
    }

    /**
     * F59 settles a publication that resolved no passage on an approved terminal
     * absence, and HistoricProcessingResultInventory reads that settlement from
     * here to emit `scripture_passage_outcome`.
     *
     * This allow-list dropped it, so an export replaced the curator's decision
     * with nothing. Before HIR3 the destination read the omission as approval
     * and applied the publication with no Scripture relationship at all; after
     * it, the apply refuses. Either way the settlement has to travel, so it does.
     *
     * The block is keyed by publication slug, which is portable, and only the
     * two decision fields are carried.
     *
     * @return array<string, array<string, string>>|null
     */
    private function portableScripturePassageOutcomes(mixed $outcomes): ?array
    {
        if (! is_array($outcomes)) {
            return null;
        }

        $portable = [];

        foreach ($outcomes as $slug => $outcome) {
            if (! is_string($slug) || ! is_array($outcome)) {
                continue;
            }

            $settled = [];

            foreach (['status', 'reason'] as $field) {
                $value = $outcome[$field] ?? null;

                if (is_string($value) && $value !== '') {
                    $settled[$field] = $value;
                }
            }

            if ($settled !== []) {
                $portable[$slug] = $settled;
            }
        }

        ksort($portable);

        return $portable === [] ? null : $portable;
    }

    /**
     * F44 requires the curated occasion/title/speaker/scripture/series facts to
     * survive the one-time import. Title, speaker, scripture and series reach the
     * destination on the sermon itself, but `occasion` has no column anywhere, so
     * without carrying the block the curated fact is destroyed at this boundary.
     *
     * @return array<string, string>|null
     */
    private function portableEditorialFacts(mixed $editorialFacts): ?array
    {
        if (! is_array($editorialFacts)) {
            return null;
        }

        $portable = [];

        foreach (['occasion', 'title', 'speaker', 'scripture_reference', 'series'] as $field) {
            $value = $editorialFacts[$field] ?? null;

            if (is_string($value) && $value !== '') {
                $portable[$field] = $value;
            }
        }

        return $portable === [] ? null : $portable;
    }

    private function guardUnknownKey(string $key, mixed $value): void
    {
        if (
            HistoricProcessingResultFieldClassifier::isIdentityKey($key)
            || HistoricProcessingResultFieldClassifier::isPathKey($key)
            || preg_match('/(^|_)(token|secret|key)$/i', $key) === 1
            || str_contains(mb_strtolower($key), 'proposal')
            || str_contains(mb_strtolower($key), 'retry')
            || $this->containsAbsolutePath($value)
        ) {
            throw new RuntimeException("Unsupported ID-bearing, path or runtime processing metadata: {$key}.");
        }
    }

    private function guardPortableValue(string $key, mixed $value): void
    {
        if ($this->containsAbsolutePath($value)) {
            throw new RuntimeException("Portable processing metadata contains an absolute path in {$key}.");
        }

        if ($this->containsForbiddenNestedKey($value, $key === 'service_artifacts')) {
            throw new RuntimeException("Portable processing metadata contains a local identity or runtime field in {$key}.");
        }
    }

    private function containsAbsolutePath(mixed $value): bool
    {
        if (is_string($value)) {
            return str_starts_with($value, '/')
                || preg_match('/\A[A-Za-z]:[\\\\\\/]/', $value) === 1
                || str_starts_with($value, 'file://');
        }

        if (! is_array($value)) {
            return false;
        }

        foreach ($value as $nested) {
            if ($this->containsAbsolutePath($nested)) {
                return true;
            }
        }

        return false;
    }

    private function containsForbiddenNestedKey(mixed $value, bool $allowArtifactPath = false): bool
    {
        if (! is_array($value)) {
            return false;
        }

        foreach ($value as $key => $nested) {
            if (is_string($key) && (
                HistoricProcessingResultFieldClassifier::isIdentityKey($key)
                || in_array($key, self::RUNTIME_KEYS, true)
                || str_contains(mb_strtolower($key), 'proposal')
                || str_contains(mb_strtolower($key), 'retry')
                || (
                    HistoricProcessingResultFieldClassifier::isPathKey($key)
                    && ! ($allowArtifactPath && $key === 'path')
                )
            )) {
                return true;
            }

            if ($this->containsForbiddenNestedKey($nested, $allowArtifactPath)) {
                return true;
            }
        }

        return false;
    }
}
