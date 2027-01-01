<?php

declare(strict_types=1);

namespace App\Services\ChurchService\Structure;

use App\Data\ServiceStructure;
use App\Enums\ChurchServiceItemSource;
use App\Enums\ChurchServiceSource;
use App\Enums\HistoricVideoCorroborationGrade;
use App\Enums\ServiceSectionType;
use App\Models\ChurchServiceItem;
use App\Models\ChurchServiceItemAssertion;
use App\Models\ChurchServiceSourceRecord;
use App\Models\MediaProcessingLog;
use App\Models\ServiceSection;
use App\Services\ChurchService\ChurchServiceItemEvidence;
use App\Services\Scripture\ScriptureReferenceResolver;
use App\Support\ServiceArtifactDisk;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Storage;
use Throwable;

/** Fail closed when a banked ensemble is incomplete or has unresolved claims. */
class EnsembleReviewGate
{
    /**
     * Refuse a cut whose sections have not taken the banked composition and answers: the
     * projection stamp must match them, and an answer saved without a re-sync refuses. An open
     * question does not refuse here (G7 finding B, 2026-12-02): it flags the section it
     * concerns, and the run's own gates hold that output — {@see self::requiresReview()} with
     * the plan's spans for the sermon, the flag for publication candidates. Refusing on any
     * flag (10-03, before the stamp existed) left runs like canary 163 able to run but never
     * re-cut.
     */
    public function projectionRefusal(MediaProcessingLog $log): ?string
    {
        $metadata = $log->processing_metadata?->toArray() ?? [];
        $bank = $metadata['service_structure_ensemble'] ?? null;

        if (! is_array($bank) || $bank === []) {
            return null;
        }

        $latest = end($bank);
        $composition = is_array($latest) ? ($latest['composition'] ?? null) : null;
        $provenance = $this->projectionProvenance($metadata);
        $projected = $metadata['service_structure_projection'] ?? null;

        if ($provenance === null
            || ! is_array($projected)
            || ($composition['sections_synced'] ?? null) === false
            || ($provenance !== $projected && $this->provenance($metadata, canonical: false) !== $projected)) {
            return 'Banked composition/answers are not reflected in projected sections; run historic-import:rerun-recompose before extraction.';
        }

        return null;
    }

    /**
     * The bank inputs used by a section projection, before validator-derived flags.
     * Hash the complete composition and ruling history, including a same-content re-answer.
     *
     * @param  array<string, mixed>  $metadata
     * @return array{attempt_id: string, composition_rulings_sha256: string}|null
     */
    public function projectionProvenance(array $metadata): ?array
    {
        return $this->provenance($metadata, canonical: true);
    }

    /**
     * Floats are hashed at 12 significant digits. MySQL prints a JSON double with at most 16, so
     * one that needs 17 reads back as a neighbour (1340's snap delta -5.684341886080803e-14 came
     * back …804e-14): a stamp made before saving never matched the metadata read after it. Stamps
     * made before 2026-10-18 hashed the raw values, and the gate still accepts those.
     *
     * @param  array<string, mixed>  $metadata
     * @return array{attempt_id: string, composition_rulings_sha256: string}|null
     */
    private function provenance(array $metadata, bool $canonical): ?array
    {
        $bank = $metadata['service_structure_ensemble'] ?? null;
        $latest = is_array($bank) && $bank !== [] ? end($bank) : null;
        $composition = is_array($latest) ? ($latest['composition'] ?? null) : null;
        $rulings = $metadata['service_structure_ensemble_rulings'] ?? [];

        if (! is_array($latest) || ! is_string($latest['attempt_id'] ?? null)
            || $latest['attempt_id'] === '' || ! is_array($composition)
            || ! is_array($composition['structure'] ?? null) || ! is_array($rulings)) {
            return null;
        }

        $inputs = ['composition' => $composition, 'rulings' => $rulings];

        return [
            'attempt_id' => $latest['attempt_id'],
            'composition_rulings_sha256' => hash('sha256', json_encode(Arr::sortRecursive($canonical ? self::withoutFloatNoise($inputs) : $inputs), JSON_THROW_ON_ERROR)),
        ];
    }

    /**
     * @param  array<mixed>  $values
     * @return array<mixed>
     */
    private static function withoutFloatNoise(array $values): array
    {
        return array_map(static fn (mixed $value): mixed => match (true) {
            is_float($value) && is_finite($value) => (float) sprintf('%.11e', $value),
            is_array($value) => self::withoutFloatNoise($value),
            default => $value,
        }, $values);
    }

    /** @param list<array{start_time: float, end_time: float}>|null $spans */
    public function requiresReview(MediaProcessingLog $log, ?array $spans = null): bool
    {
        $bank = $log->processing_metadata?->raw['service_structure_ensemble'] ?? null;

        if (! is_array($bank) || $bank === []) {
            return false;
        }

        try {
            return $this->bankRequiresReview($log, $bank, $spans);
        } catch (Throwable) {
            return true;
        }
    }

    /**
     * @param  array<int, mixed>  $bank
     * @param  list<array{start_time: float, end_time: float}>|null  $spans
     */
    private function bankRequiresReview(MediaProcessingLog $log, array $bank, ?array $spans): bool
    {

        $latest = end($bank);

        if (! is_array($latest) || ! is_array($latest['composition'] ?? null)) {
            return true;
        }

        $composition = $latest['composition'];
        $songStarts = array_map(static fn ($song): float => $song->startTime,
            ServiceStructure::fromArray($composition['structure'] ?? null)->sectionsOfType(ServiceSectionType::Song));

        if (($composition['validation_passed'] ?? null) !== true
            || (($composition['degraded'] ?? null) !== false && ($composition['degraded_reviewed'] ?? null) !== true)
            || array_any($composition['disputes'] ?? [], static fn (array $question): bool => ($question['check'] ?? null) !== TranscriptCueBoundaries::CHECK && ($spans === null || OutputEdgeReview::concernsOutput($question, $spans, $songStarts)))) {
            return true;
        }

        $diskName = $latest['artifact_disk'] ?? null;
        $inputPath = $latest['input_path'] ?? null;
        $hash = $latest['input_hash'] ?? null;

        if (! is_string($diskName) || ! is_string($inputPath) || ! is_string($hash)) {
            return true;
        }

        $disk = Storage::disk($diskName);
        $input = $disk->get($inputPath);

        if (! is_string($input) || hash('sha256', $input) !== $hash) {
            return true;
        }

        $snapshot = json_decode($input, true);

        if (! is_array($snapshot) || ! $this->snapshotIsCurrent($log, $snapshot)) {
            return true;
        }

        $seenSlots = [];

        foreach ($latest['outcomes'] ?? [] as $slot) {
            if (! is_array($slot) || ! in_array($slot['status'] ?? null, ['valid', 'invalid', 'interrupted', 'unavailable'], true)
                || ! is_int($slot['slot'] ?? null) || ! in_array($slot['slot'], [0, 1, 2, 3], true)
                || in_array($slot['slot'], $seenSlots, true)
                || ! is_string($slot['path'] ?? null)
                || ! str_starts_with($slot['path'], ServiceArtifactDisk::DURABLE_PREFIX)
                || ! is_string($slot['sha256'] ?? null)
                || ($latest['slots'][$slot['slot']]['sha256'] ?? null) !== $slot['sha256']
                || ($latest['slots'][$slot['slot']]['path'] ?? null) !== $slot['path']
                || ($latest['slots'][$slot['slot']]['model'] ?? null) !== ($slot['model'] ?? null)) {
                return true;
            }

            $seenSlots[] = $slot['slot'];

            $rawSlot = $disk->get($slot['path']);

            if (! is_string($rawSlot) || hash('sha256', $rawSlot) !== $slot['sha256']) {
                return true;
            }

            $recorded = json_decode($rawSlot, true);

            if (! is_array($recorded) || ($recorded['status'] ?? null) !== $slot['status']
                || ($recorded['input_hash'] ?? null) !== $hash
                || ($recorded['artifact_disk'] ?? null) !== ServiceStructureEnsembleReplay::originDisk($latest)
                || ($recorded['model'] ?? null) !== ($slot['model'] ?? null)) {
                return true;
            }

            // A draw recorded invalid that the running rules validate is counted in a composition
            // that is not degraded (1299's slot 0, 2026-10-15): there is no lost draw to review.
            if ($slot['status'] !== 'valid' && ($composition['degraded'] ?? null) !== false
                && ($composition['degraded_reviewed'] ?? null) !== true) {
                return true;
            }
        }

        return count($seenSlots) !== 4;
    }

    /** @param  array<string, mixed>  $evidence */
    public function inputIsCurrent(MediaProcessingLog $log, array $evidence): bool
    {
        return $this->matchesInput($log, $evidence, false);
    }

    /**
     * Dispatch only. An email can add what the recording already says without
     * making the old plan current for answers, re-composition or extraction.
     *
     * @param  array<string, mixed>  $evidence
     */
    public function emailNeedsNoNewDetection(MediaProcessingLog $log, array $evidence): bool
    {
        return $this->matchesInput($log, $evidence, true);
    }

    /** @param  array<string, mixed>  $evidence */
    private function matchesInput(MediaProcessingLog $log, array $evidence, bool $allowRecordedAdditions): bool
    {
        try {
            $diskName = $evidence['artifact_disk'] ?? null;
            $path = $evidence['input_path'] ?? null;
            $hash = $evidence['input_hash'] ?? null;

            if (! is_string($diskName) || $diskName !== ServiceArtifactDisk::name()
                || ! is_string($path) || ! is_string($hash)) {
                return false;
            }

            $input = Storage::disk($diskName)->get($path);

            if (! is_string($input) || hash('sha256', $input) !== $hash) {
                return false;
            }

            $snapshot = json_decode($input, true);

            return $this->matchesSnapshot($log, $snapshot, $allowRecordedAdditions ? $evidence : null);
        } catch (Throwable) {
            return false;
        }
    }

    /** The same input identity check at dispatch, structure write and extraction. */
    public function snapshotIsCurrent(MediaProcessingLog $log, mixed $snapshot): bool
    {
        return $this->matchesSnapshot($log, $snapshot, null);
    }

    /** @param  array<string, mixed>|null  $emailEvidence */
    private function matchesSnapshot(MediaProcessingLog $log, mixed $snapshot, ?array $emailEvidence): bool
    {
        if (! is_array($snapshot) || ! is_array($snapshot['source'] ?? null)) {
            return false;
        }

        $source = $snapshot['source'];

        if (($source['church_service_id'] ?? null) !== $log->church_service_id
            || ($source['transcript_path'] ?? null) !== $log->serviceTranscriptPath()
            || ($source['audio_timeline_path'] ?? null) !== $log->audio_timeline_path
            || ($source['rms_log_path'] ?? null) !== $log->rms_log_path) {
            return false;
        }

        if (($snapshot['validation_context']['recording_omits_songs'] ?? null)
            !== ValidationContext::recordingOmitsSongs($log->processing_metadata)) {
            return false;
        }

        if (array_key_exists('family_slot_id', $snapshot)) {
            $service = $log->churchService()->first();
            $builder = app(ServiceStructureEnsembleInput::class);
            if ($snapshot['family_slot_id'] !== $builder->familySlotId($service, $builder->oosItems($service))) {
                return false;
            }
        }

        $plan = $this->currentOosItems($log);
        $banked = $snapshot['oos_items'] ?? null;
        if (! $this->oosItemsMatch($banked, $plan)
            && ($emailEvidence === null || (! $this->onlyRecordedAdditions($log, $emailEvidence, $banked, $plan)
                && ! $this->onlyJoinedToRecording($log, $banked, $plan)))) {
            return false;
        }

        foreach ([
            'transcript_path' => 'transcript_hash',
            'audio_timeline_path' => 'audio_timeline_hash',
            'rms_log_path' => 'rms_log_hash',
        ] as $pathKey => $hashKey) {
            $path = $source[$pathKey] ?? null;

            if ($path === null && ($source[$hashKey] ?? null) === null) {
                continue;
            }

            if (! is_string($path) || ! is_string($source[$hashKey] ?? null)) {
                return false;
            }

            $current = Storage::disk(ServiceArtifactDisk::for($path))->get($path);

            if (! is_string($current) || hash('sha256', $current) !== $source[$hashKey]) {
                return false;
            }
        }

        return true;
    }

    /**
     * Keep every old item, including its identity. The existing song links
     * anchor the additions in recording order. Unchanged slide attachments
     * need no recorded counterpart. Ambiguous or missing matches need a draw.
     *
     * @param  array<string, mixed>  $evidence
     * @param  list<array{id: int, position: int, type: string, title: ?string, song_id: ?int, projected_by_run: bool, retitled_by_run_from: ?string}>  $current
     */
    private function onlyRecordedAdditions(MediaProcessingLog $log, array $evidence, mixed $banked, array $current): bool
    {
        $composition = $evidence['composition'] ?? [];
        if (! is_array($banked) || count($current) <= count($banked)
            || $log->serviceTranscriptPath() === null
            || ValidationContext::recordingOmitsSongs($log->processing_metadata)
            || ($composition['validation_passed'] ?? null) !== true
            || ($composition['degraded'] ?? null) !== false
            || ($composition['disputes'] ?? null) !== []
            || ($composition['stale_rulings'] ?? []) !== []
            || ($composition['conflicting_rulings'] ?? []) !== []
            || $this->projectionRefusal($log) !== null) {
            return false;
        }

        $prior = array_column($banked, null, 'id');
        $retained = array_values(array_filter($current, fn (array $item): bool => isset($prior[$item['id']])));
        if (! $this->oosItemsMatch($banked, $retained)) {
            return false;
        }

        $sections = $log->serviceSections()->orderBy('section_order')->get();
        if ($sections->contains('needs_manual_review', true)) {
            return false;
        }

        $songs = $sections->where('section_type', ServiceSectionType::Song)->pluck('church_service_item_id')->all();
        $plannedSongs = collect($current)->where('type', ServiceSectionType::Song->value)->pluck('id')->all();
        if ($songs === [] && $sections->count() === 1
            && ($log->processing_metadata?->raw['historic_import']['corroboration_grade'] ?? null) === HistoricVideoCorroborationGrade::ShortPartial->value) {
            return $this->onlySpeechBeforeClip($sections->firstOrFail(), $composition['structure']['sections'] ?? [], $prior, $current);
        }
        if ($songs === [] || $songs !== $plannedSongs) {
            return false;
        }

        $last = -1;
        foreach ($current as $index => $item) {
            $old = $prior[$item['id']] ?? null;
            if ($old !== null && $old['type'] !== $item['type']) {
                return false;
            }
            if ($old !== null && $item['type'] === ServiceSectionType::Other->value) {
                continue;
            }

            if ($item['type'] === ServiceSectionType::Song->value) {
                if ($old === null || $item['song_id'] === null) {
                    return false;
                }
                $matches = $sections->where('section_type', ServiceSectionType::Song)->where('church_service_item_id', $item['id']);
            } else {
                if (blank($item['title']) || $item['song_id'] !== null) {
                    return false;
                }
                $matches = $sections->where('section_type', ServiceSectionType::from($item['type']))->whereStrict('title', $item['title']);
            }

            if ($old === null && $item['type'] === ServiceSectionType::BibleReading->value
                && ($current[$index + 1]['type'] ?? null) === ServiceSectionType::Sermon->value
                && count(array_keys(array_column($current, 'type'), ServiceSectionType::BibleReading->value, true)) === 1
                && ! $sections->contains('section_type', ServiceSectionType::BibleReading)
                && $this->settledInsideSermon($item['title'], $composition['structure']['sections'] ?? [], $sections->where('section_type', ServiceSectionType::Sermon)->all())) {
                continue;
            }

            $match = $matches->first();
            if ($match === null || $matches->count() !== 1 || $match->section_order <= $last) {
                return false;
            }
            $last = $match->section_order;
        }

        return true;
    }

    /**
     * Projection policy 10 joins a planned email item to the part of the service this run
     * recorded and gives it the recording's title. The joined item then holds only the plan
     * evidence the bundle already read and this run's own detection, so a draw would read
     * nothing new. A retained item may differ only in the letter case of its title. Every
     * replaced item must be soft-deleted and land on exactly one joined item of the same type,
     * and each joined item must be this run's projection, restate one of its assertions
     * exactly, and carry no other evidence. The 19 December email replay changed 25 of 30
     * paused plans of unchanged length in this way alone.
     *
     * @param  list<array{id: int, position: int, type: string, title: ?string, song_id: ?int, projected_by_run: bool, retitled_by_run_from: ?string}>  $current
     */
    private function onlyJoinedToRecording(MediaProcessingLog $log, mixed $banked, array $current): bool
    {
        if (! is_array($banked) || ! array_is_list($banked) || $log->church_service_id === null
            || collect($banked)->contains(static fn (mixed $item): bool => ! is_array($item) || ! is_int($item['id'] ?? null))) {
            return false;
        }

        $prior = array_column($banked, null, 'id');
        $currentById = array_column($current, null, 'id');
        $retained = array_values(array_map(static function (array $item) use ($prior): array {
            $before = $prior[$item['id']]['title'] ?? null;

            return is_string($item['title']) && is_string($before) && mb_strtolower($item['title']) === mb_strtolower($before)
                ? [...$item, 'title' => $before]
                : $item;
        }, array_intersect_key($currentById, $prior)));
        if (! $this->oosItemsMatch(array_values(array_intersect_key($prior, $currentById)), $retained)) {
            return false;
        }

        $removed = array_diff_key($prior, $currentById);
        $added = array_diff_key($currentById, $prior);
        if ($removed === [] && $added === []) {
            return true;
        }

        $items = ChurchServiceItem::withTrashed()
            ->where('church_service_id', $log->church_service_id)
            ->whereKey(array_keys($removed + $added))
            ->get()
            ->keyBy('id');
        $records = ChurchServiceItemEvidence::recordsFor($log->church_service_id);
        $ownRecording = fn (ChurchServiceSourceRecord $record): bool => $record->source === ChurchServiceSource::Livestream
            && str_starts_with($record->source_key, $log->processing_id.'|');

        $hosted = [];
        foreach ($removed as $id => $item) {
            $old = $items->get($id);
            $evidence = $old instanceof ChurchServiceItem && $old->trashed() ? ChurchServiceItemEvidence::of($old, $records) : null;
            if ($evidence === null || collect($evidence)->contains(static fn (array $one): bool => $one['record']->source === ChurchServiceSource::Livestream)) {
                return false;
            }

            $labels = array_column($evidence, 'label');
            $hosts = array_keys(array_filter($added, function (array $candidate) use ($items, $records, $labels): bool {
                $new = $items->get($candidate['id']);
                $theirs = $new instanceof ChurchServiceItem && ! $new->trashed() ? ChurchServiceItemEvidence::labels($new, $records) : null;

                return $theirs !== null && array_diff($labels, $theirs) === [];
            }));
            if (count($hosts) !== 1 || $added[$hosts[0]]['type'] !== $item['type']) {
                return false;
            }

            $hosted[$hosts[0]] = [...$hosted[$hosts[0]] ?? [], ...$labels];
        }

        foreach ($added as $id => $item) {
            $new = $items->get($id);
            if (! isset($hosted[$id]) || ! $new instanceof ChurchServiceItem || $new->livestream_processing_id !== $log->processing_id
                || ! is_array($new->metadata['livestream_projection'] ?? null)) {
                return false;
            }

            $restated = false;
            foreach (ChurchServiceItemEvidence::of($new, $records) ?? [] as $one) {
                if (in_array($one['label'], $hosted[$id], true)) {
                    continue;
                }
                if (! $ownRecording($one['record'])) {
                    return false;
                }

                $assertion = $one['record']->assertions->firstWhere('assertion_key', $one['key']);
                $restated = $restated || ($assertion instanceof ChurchServiceItemAssertion
                    && $assertion->section_type === $new->section_type
                    && $assertion->title === $new->title
                    && ($assertion->song_id === null ? null : (int) $assertion->song_id) === $new->song_id);
            }

            if (! $restated) {
                return false;
            }
        }

        return true;
    }

    /**
     * A graded sermon-only capture cannot settle speech planned before the
     * preceding song. Keep that speech planned and unverified. Never waive
     * an edit to the existing plan, the sermon itself or the adjacent slot.
     *
     * @param  list<array<string, mixed>>  $composition
     * @param  array<int, array<string, mixed>>  $prior
     * @param  list<array{id: int, position: int, type: string, title: ?string, song_id: ?int, projected_by_run: bool, retitled_by_run_from: ?string}>  $current
     */
    private function onlySpeechBeforeClip(ServiceSection $section, array $composition, array $prior, array $current): bool
    {
        $sermon = $section->church_service_item_id;
        if ($section->section_type !== ServiceSectionType::Sermon || $sermon === null
            || ($prior[$sermon]['type'] ?? null) !== 'sermon' || count($composition) !== 1
            || ($composition[0]['type'] ?? null) !== 'sermon' || ($composition[0]['oos_item_id'] ?? null) !== $sermon
            || $section->start_time > 1 || $section->end_time <= $section->start_time
            || abs($section->start_time - $composition[0]['start_time']) > 0.01
            || abs($section->end_time - $composition[0]['end_time']) > 0.01) {
            return false;
        }

        $retained = [];
        $lastAddition = -1;
        $anchor = -1;
        foreach ($current as $index => $item) {
            if (isset($prior[$item['id']])) {
                $retained[] = $item['id'];
                if ($item['type'] !== $prior[$item['id']]['type']) {
                    return false;
                }
                if ($item['id'] === $sermon && ($current[$index - 1]['type'] ?? null) === 'song') {
                    $anchor = $index - 1;
                }
            } else {
                if (! in_array($item['type'], ['short_talk', 'bible_reading'], true) || $item['song_id'] !== null || $item['projected_by_run']) {
                    return false;
                }
                $lastAddition = $index;
            }
        }

        return $retained === array_keys($prior) && $lastAddition >= 0 && $lastAddition < $anchor;
    }

    /**
     * A verse mentioned in preaching does not establish a reading. Require
     * the exact settlement that SilenceSnapService wrote for this interval.
     *
     * @param  array<int, array<string, mixed>>  $composition
     * @param  array<int, ServiceSection>  $sermons
     */
    private function settledInsideSermon(string $reading, array $composition, array $sermons): bool
    {
        $banked = array_filter($composition, static fn (array $section): bool => ($section['type'] ?? null) === 'sermon');
        if (count($sermons) !== 1 || count($banked) !== 1) {
            return false;
        }

        $section = reset($sermons);
        $sermon = reset($banked);
        $notes = $sermon['notes'] ?? [];
        $reference = $sermon['sermon_reference'] ?? null;
        if (! is_string($reference) || ! app(ScriptureReferenceResolver::class)->referenceContains($reference, $reading)
            || abs($section->start_time - $sermon['start_time']) > 0.01 || abs($section->end_time - $sermon['end_time']) > 0.01) {
            return false;
        }

        $interruptions = SilenceSnapService::mergedInterruptions($notes);
        if (count($interruptions) !== 1) {
            return false;
        }

        [$type, $start, $end] = $interruptions[0];

        return $type === 'bible_reading' && $section->start_time < $start && $start < $end && $end < $section->end_time
            && in_array(SilenceSnapService::settledByEvidenceNote($type, $start, $end, "{$reading} lies within the preached passage, {$reference}"), $notes, true);
    }

    /**
     * Projection inserts detected items, renumbers canonical positions and reorders them into the
     * order the recording follows, after the bundle is banked. The input stays current when the
     * source items have the same identities and content, in any order (operator, 2026-10-07).
     *
     * @param  list<array{id: int, position: int, type: string, title: ?string, song_id: ?int, projected_by_run: bool, retitled_by_run_from: ?string}>  $current
     */
    private function oosItemsMatch(mixed $banked, array $current): bool
    {
        if (! is_array($banked) || ! array_is_list($banked) || count($banked) !== count($current)) {
            return false;
        }

        $currentById = array_column($current, null, 'id');

        foreach ($banked as $item) {
            if (! is_array($item) || ! is_int($item['position'] ?? null) || ! is_int($item['id'] ?? null)
                || ! isset($currentById[$item['id']])) {
                return false;
            }

            $currentItem = $currentById[$item['id']];
            unset($item['position'], $currentItem['position'], $currentById[$item['id']]);

            // A type this run projected onto the item is the bundle's own output, not new evidence (890).
            if ($currentItem['projected_by_run']) {
                unset($item['type'], $currentItem['type']);
            }

            // So is a title this run wrote over a planned one that has not changed since (32823).
            if ($currentItem['retitled_by_run_from'] !== null && $currentItem['retitled_by_run_from'] === ($item['title'] ?? null)) {
                unset($item['title'], $currentItem['title']);
            }

            unset($currentItem['projected_by_run'], $currentItem['retitled_by_run_from']);

            // The link says which song it is; processing may rename a linked item after the bundle is banked (32791).
            if (is_int($item['song_id'] ?? null) && $item['song_id'] === $currentItem['song_id']) {
                unset($item['title'], $currentItem['title']);
            }

            if ($item !== $currentItem) {
                return false;
            }
        }

        return $currentById === [];
    }

    /**
     * Each item as the bundle read it, whether its section type was projected onto it by this
     * run's own structure write (its livestream projection names this run), and the planned title
     * that write replaced with the run's own.
     *
     * @return list<array{id: int, position: int, type: string, title: ?string, song_id: ?int, projected_by_run: bool, retitled_by_run_from: ?string}>
     */
    private function currentOosItems(MediaProcessingLog $log): array
    {
        if ($log->church_service_id === null) {
            return [];
        }

        $detected = $this->livestreamAssertions($log->church_service_id);

        return array_values($log->churchService()->first()?->items()
            ->orderBy('position')
            ->orderBy('id')
            ->get()
            ->filter(fn (ChurchServiceItem $item): bool => collect($item->provenanceSources())
                ->contains(fn (ChurchServiceItemSource $source): bool => ! $source->isDetected())
                && ! $this->restatesDetection($item, $detected))
            ->map(fn (ChurchServiceItem $item): array => [
                'id' => (int) $item->id,
                'position' => (int) $item->position,
                'type' => $item->semanticSectionType()->value,
                'title' => $item->title,
                'song_id' => $item->song_id === null ? null : (int) $item->song_id,
                'projected_by_run' => $item->section_type !== null
                    && $item->livestream_processing_id === $log->processing_id
                    && is_array($item->metadata['livestream_projection'] ?? null),
                'retitled_by_run_from' => $this->wroteTitle($log, $item, $detected) ? $item->source_title : null,
            ])
            ->all() ?? []);
    }

    /**
     * Whether the item's title is the one this run's own livestream assertion gave its section.
     *
     * @param  array<string, ChurchServiceItemAssertion>  $detected
     */
    private function wroteTitle(MediaProcessingLog $log, ChurchServiceItem $item, array $detected): bool
    {
        $sectionId = $item->metadata['livestream_service_section_id'] ?? null;
        $assertion = is_int($sectionId) && $item->livestream_processing_id === $log->processing_id
            ? $detected[strtolower($log->processing_id).':'.$sectionId] ?? null
            : null;

        return $assertion instanceof ChurchServiceItemAssertion && $assertion->title === $item->title;
    }

    /**
     * Register G19 (537, 2026-12-02): finalising a service to our own runs' structure gives each
     * item `manual` provenance, yet an item that still says exactly what one of our runs' livestream
     * assertions said is detected content, as the bundle read it. Only a manual assertion counts as
     * restating one; any other human source, or any edit to the content, stays new evidence.
     *
     * @param  array<string, ChurchServiceItemAssertion>  $detected
     */
    private function restatesDetection(ChurchServiceItem $item, array $detected): bool
    {
        $sources = $item->provenanceSources();
        $processingId = $item->metadata['livestream_processing_id'] ?? null;
        $sectionId = $item->metadata['livestream_service_section_id'] ?? null;

        if ($sources === [] || ! is_string($processingId) || ! is_int($sectionId)
            || collect($sources)->contains(fn (ChurchServiceItemSource $source): bool => ! $source->isDetected() && $source !== ChurchServiceItemSource::Manual)) {
            return false;
        }

        $assertion = $detected[strtolower($processingId).':'.$sectionId] ?? null;

        return $assertion instanceof ChurchServiceItemAssertion
            && $assertion->type === $item->type
            && $assertion->section_type === $item->section_type
            && $assertion->title === $item->title
            && ($assertion->song_id === null ? null : (int) $assertion->song_id) === $item->song_id;
    }

    /**
     * Every livestream assertion on the service, keyed by its run's processing id and section id.
     *
     * @return array<string, ChurchServiceItemAssertion>
     */
    private function livestreamAssertions(int $churchServiceId): array
    {
        $assertions = [];

        foreach (ChurchServiceSourceRecord::query()
            ->with('assertions')
            ->where('church_service_id', $churchServiceId)
            ->where('source', ChurchServiceSource::Livestream)
            ->get() as $record) {
            $processingId = strtolower(strtok((string) $record->source_key, '|') ?: '');

            foreach ($record->assertions as $assertion) {
                $assertions[$processingId.':'.$assertion->assertion_key] = $assertion;
            }
        }

        return $assertions;
    }
}
