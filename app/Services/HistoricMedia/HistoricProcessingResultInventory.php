<?php

declare(strict_types=1);

namespace App\Services\HistoricMedia;

use App\Actions\MarkPlayedRecordingSongs;
use App\Enums\SermonSourceType;
use App\Models\ChurchService;
use App\Models\ChurchServiceItem;
use App\Models\LivestreamSegment;
use App\Models\MediaProcessingLog;
use App\Models\Sermon;
use App\Models\ServiceSection;
use App\Models\Song;
use App\Models\SongVideo;
use App\Support\CanonicalJson;
use App\Support\PlayedRecordingPartners;
use App\Support\PublicationCandidate;
use App\Support\ServiceArtifactDisk;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Str;
use RuntimeException;

class HistoricProcessingResultInventory
{
    /**
     * The run's sections by row id, as their export keys, while one build is running: metadata
     * names sections of its own run by id at any depth, and those become keys.
     *
     * @var array<int, string>
     */
    private array $sectionKeysById = [];

    public function __construct(
        private readonly HistoricProcessingMetadataSerializer $metadataSerializer,
        private readonly HistoricProcessingResultSectionKey $sectionKey,
    ) {}

    /**
     * @return array{
     *     processing_key: string,
     *     run: array<string, mixed>,
     *     steps: array<int, array<string, mixed>>,
     *     segments: array<int, array<string, mixed>>,
     *     sections: array<int, array<string, mixed>>,
     *     publications: array<int, array<string, mixed>>,
     *     song_videos: array<int, array<string, mixed>>,
     *     metadata: array<string, mixed>,
     *     logical_hash: string
     * }
     */
    public function build(MediaProcessingLog $processingLog): array
    {
        $processingLog->loadMissing([
            'processingSteps',
            'segments',
            'sermon.preacherProfile.aliases',
            'sermon.scriptureFilters',
            'sermon.scripturePassage',
            'serviceSections.publishedSermon.preacherProfile.aliases',
            'serviceSections.publishedSermon.scriptureFilters',
            'serviceSections.publishedSermon.scripturePassage',
        ]);

        $segments = $processingLog->segments->sortBy('segment_index')->values();
        $segmentKeys = $segments->mapWithKeys(
            fn (LivestreamSegment $segment): array => [$segment->id => $this->segmentKey($processingLog, $segment)],
        );
        $sections = $processingLog->serviceSections->sortBy('section_order')->values();
        $serviceItemIds = $sections
            ->flatMap(function (ServiceSection $section): array {
                return array_values(array_filter([
                    $section->church_service_item_id,
                    $section->matched_item_id,
                    $section->expected_item_id,
                ], static fn (mixed $id): bool => is_int($id)));
            })
            ->unique()
            ->values()
            ->all();
        $serviceItems = $serviceItemIds === []
            ? new Collection
            : ChurchServiceItem::query()
                ->with('song')
                ->whereKey($serviceItemIds)
                ->get()
                ->keyBy('id');
        $this->sectionKeysById = $sections
            ->mapWithKeys(fn (ServiceSection $section): array => [$section->id => $this->sectionKey($processingLog, $section, $serviceItems)])
            ->all();

        try {
            return $this->inventory($processingLog, $segments, $segmentKeys, $sections, $serviceItems);
        } finally {
            $this->sectionKeysById = [];
        }
    }

    /**
     * @param  \Illuminate\Support\Collection<int, LivestreamSegment>  $segments
     * @param  \Illuminate\Support\Collection<int, string>  $segmentKeys
     * @param  Collection<int, ServiceSection>  $sections
     * @param  Collection<int|string, ChurchServiceItem>  $serviceItems
     * @return array{
     *     processing_key: string,
     *     run: array<string, mixed>,
     *     steps: array<int, array<string, mixed>>,
     *     segments: array<int, array<string, mixed>>,
     *     sections: array<int, array<string, mixed>>,
     *     publications: array<int, array<string, mixed>>,
     *     song_videos: array<int, array<string, mixed>>,
     *     metadata: array<string, mixed>,
     *     logical_hash: string
     * }
     */
    private function inventory(
        MediaProcessingLog $processingLog,
        \Illuminate\Support\Collection $segments,
        \Illuminate\Support\Collection $segmentKeys,
        Collection $sections,
        Collection $serviceItems,
    ): array {
        /**
         * The publications read their Scripture settlement out of this, not out
         * of the raw model metadata, so the export and the destination that
         * receives it are looking at the same block. Reading the raw one would
         * let an outcome the serializer normalises away survive in the source
         * hash and vanish from the imported run's.
         */
        $metadata = $this->metadataSerializer->serialize($processingLog->processing_metadata?->toArray() ?? []);

        $inventory = [
            'processing_key' => $processingLog->processing_id,
            'run' => $this->run($processingLog),
            'steps' => $processingLog->processingSteps
                ->sortBy(fn ($step): string => "{$step->step}\0{$step->created_at->toISOString()}")
                ->map(fn ($step): array => [
                    'step' => $step->step,
                    'status' => $step->status->value,
                    'message' => $step->message,
                    'started_at' => $step->started_at?->toISOString(),
                    'completed_at' => $step->completed_at?->toISOString(),
                ])
                ->values()
                ->all(),
            'segments' => $segments->map(fn (LivestreamSegment $segment): array => [
                'segment_key' => $this->segmentKey($processingLog, $segment),
                'segment_index' => $segment->segment_index,
                'start_time' => $segment->start_time,
                'end_time' => $segment->end_time,
                'duration' => $segment->duration,
                'classification' => $segment->classification->value,
                'avg_rms' => $segment->avg_rms,
                'peak_rms' => $segment->peak_rms,
                'is_sermon_candidate' => $segment->is_sermon_candidate,
                'is_sermon_segment' => $segment->is_sermon_segment,
                'segment_order' => $segment->segment_order,
                'metadata' => $this->portableMetadata($segment->metadata),
            ])->all(),
            'sections' => $sections->map(
                fn (ServiceSection $section): array => $this->section(
                    $processingLog,
                    $section,
                    $segmentKeys->all(),
                    $serviceItems,
                ),
            )->all(),
            'publications' => $this->publications($processingLog, $sections, $serviceItems, $metadata),
            'song_videos' => $this->songVideos($processingLog, $sections, $serviceItems),
            'metadata' => $metadata,
        ];

        $inventory['logical_hash'] = $this->logicalHash($inventory);

        return $inventory;
    }

    /** @return array<string, mixed> */
    private function run(MediaProcessingLog $log): array
    {
        return [
            'processing_id' => $log->processing_id,
            'processing_type' => $log->processing_type->value,
            'processing_intent' => $log->processing_intent?->value,
            'status' => $log->status->value,
            'current_step' => $log->current_step,
            'error_message' => $log->error_message,
            'original_filename' => $log->original_filename,
            'file_hash' => $log->file_hash,
            'file_size' => $log->file_size,
            'duration' => $log->duration,
            'extracted_date' => $log->extracted_date?->toDateString(),
            'extracted_service' => $log->extracted_service?->value,
            'audio_file_path' => $log->audio_file_path,
            'video_file_path' => $log->video_file_path,
            'transcript_file_path' => $log->transcript_file_path,
            'rms_log_path' => $log->rms_log_path,
            'audio_timeline_path' => $log->audio_timeline_path,
            'sermon_start_time' => $log->sermon_start_time,
            'sermon_end_time' => $log->sermon_end_time,
            'threshold_method' => $log->threshold_method,
            'adaptive_threshold' => $log->adaptive_threshold,
            'rms_stats' => $log->rms_stats,
            'started_at' => $log->started_at?->toISOString(),
            'completed_at' => $log->completed_at?->toISOString(),
            'is_degraded_completion' => (bool) $log->is_degraded_completion,
        ];
    }

    /**
     * @param  array<int, string>  $segmentKeys
     * @param  Collection<int|string, ChurchServiceItem>  $serviceItems
     * @return array<string, mixed>
     */
    private function section(
        MediaProcessingLog $log,
        ServiceSection $section,
        array $segmentKeys,
        Collection $serviceItems,
    ): array {
        $sourceSegmentKeys = [];

        foreach ($section->source_segment_ids as $segmentId) {
            if (! isset($segmentKeys[$segmentId])) {
                throw new RuntimeException("Section {$section->section_order} references a segment outside processing run {$log->processing_id}.");
            }

            $sourceSegmentKeys[] = $segmentKeys[$segmentId];
        }

        return [
            'section_key' => $this->sectionKey($log, $section, $serviceItems),
            'section_order' => $section->section_order,
            'section_type' => $section->section_type->value,
            'title' => $section->title,
            'summary' => $section->summary,
            'metadata' => $this->sectionMetadata($log, $section, $serviceItems),
            'start_time' => $section->start_time,
            'end_time' => $section->end_time,
            'duration' => $section->duration,
            'confidence' => $section->confidence,
            'status' => $section->status->value,
            'needs_manual_review' => $section->needs_manual_review,
            'source_segment_keys' => $sourceSegmentKeys,
            'service_item_identity' => $this->serviceItemIdentity($section->church_service_item_id, $serviceItems),
            'matched_item_identity' => $this->serviceItemIdentity($section->matched_item_id, $serviceItems),
            'expected_item_identity' => $this->serviceItemIdentity($section->expected_item_id, $serviceItems),
            'song_match_type' => $section->song_match_type?->value,
            'publication_status' => $section->publication_status->value,
            'extracted_video_path' => $section->extracted_video_path,
            'extracted_audio_path' => $section->extracted_audio_path,
            'output_media_kind' => $section->output_media_kind?->value,
            'extracted_at' => $section->extracted_at?->toISOString(),
            'published_at' => $section->published_at?->toISOString(),
            'unpublished_expires_at' => $section->unpublished_expires_at?->toISOString(),
            'published_publication_key' => $section->publishedSermon === null
                ? null
                : $this->sectionKey($log, $section, $serviceItems).':'.$section->publishedSermon->content_type->value,
        ];
    }

    /**
     * @param  Collection<int, ServiceSection>  $sections
     * @param  Collection<int|string, ChurchServiceItem>  $serviceItems
     * @param  array<string, mixed>  $metadata
     * @return array<int, array<string, mixed>>
     */
    private function publications(
        MediaProcessingLog $log,
        Collection $sections,
        Collection $serviceItems,
        array $metadata,
    ): array {
        $publications = [];
        $scriptureOutcomes = data_get($metadata, 'historic_import.scripture_passage_outcomes', []);
        $scriptureOutcomes = is_array($scriptureOutcomes) ? $scriptureOutcomes : [];

        $primarySermon = $log->sermon;

        if ($primarySermon !== null) {
            $publications[] = $this->publication(
                "{$log->processing_id}:main:{$primarySermon->content_type->value}",
                null,
                $primarySermon,
                $scriptureOutcomes[$primarySermon->slug] ?? null,
            );
        }

        foreach ($sections as $section) {
            $sermon = $section->publishedSermon;

            if ($sermon === null) {
                continue;
            }

            $publications[] = $this->publication(
                $this->sectionKey($log, $section, $serviceItems).':'.$sermon->content_type->value,
                $this->sectionKey($log, $section, $serviceItems),
                $sermon,
                $scriptureOutcomes[$sermon->slug] ?? null,
            );
        }

        return $publications;
    }

    /** @return array<string, mixed> */
    private function publication(string $key, ?string $sectionKey, Sermon $sermon, mixed $scriptureOutcome): array
    {
        $preacher = $sermon->preacherProfile;

        return [
            'publication_key' => $key,
            'section_key' => $sectionKey,
            'content_type' => $sermon->content_type->value,
            'date' => $sermon->date->toDateString(),
            'service' => $sermon->service?->value,
            'slug' => $sermon->slug,
            'filetype' => $sermon->filetype,
            'title' => $sermon->title,
            'reference' => $sermon->reference,
            'series' => $sermon->series,
            'summary' => $sermon->summary,
            'meta_description' => $sermon->getAttribute('meta_description'),
            'points' => $sermon->points,
            'show_summary' => $sermon->show_summary,
            'show_points' => $sermon->show_points,
            'partial_recording' => $sermon->partial_recording,
            'recording_metadata' => $sermon->recording_metadata,
            'recording_availability' => $sermon->recording_availability?->value,
            'duration' => $sermon->duration,
            'audio_duration' => $sermon->audio_duration,
            'segment_start_time' => $sermon->segment_start_time,
            'segment_end_time' => $sermon->segment_end_time,
            'preacher_source' => $sermon->preacher_source?->value,
            'preacher_confidence' => $sermon->preacher_confidence,
            'needs_preacher_review' => $sermon->needs_preacher_review,
            'source_type' => $sermon->source_type instanceof SermonSourceType
                ? $sermon->source_type->value
                : SermonSourceType::Manual->value,
            'video_quality_status' => $sermon->videoQualityStatus()->value,
            'video_quality_reason' => $sermon->video_quality_reason,
            'video_visibility_override' => $sermon->videoVisibilityOverride()->value,
            'video_quality_assessed_at' => $sermon->video_quality_assessed_at?->toISOString(),
            'thumbnail_generated_at' => $sermon->thumbnail_generated_at?->toISOString(),
            'thumbnail_metadata' => $this->thumbnailMetadata($sermon->thumbnail_metadata?->toArray()),
            'preacher_display_name' => $sermon->preacher,
            'preacher' => $preacher === null ? null : [
                'name' => $preacher->name,
                'slug' => $preacher->slug,
                'aliases' => $preacher->aliases->pluck('alias')->sort()->values()->all(),
            ],
            'scripture_filters' => $sermon->scriptureFilters
                ->map(fn ($filter): array => [
                    'bible_book' => $filter->bible_book,
                    'bible_chapter' => $filter->bible_chapter,
                ])
                ->values()
                ->all(),
            'scripture_passage' => $sermon->scripturePassage === null ? null : [
                'bible_id' => $sermon->scripturePassage->bible_id,
                'normalized_reference' => $sermon->scripturePassage->normalized_reference,
            ],
            'scripture_passage_outcome' => $this->scriptureOutcome($sermon, $scriptureOutcome),
            'audio_file_path' => $sermon->audio_file_path,
            'video_file_path' => $sermon->video_file_path,
            'transcript_file_path' => $sermon->transcript_file_path,
            'thumbnail_file_path' => $sermon->thumbnail_file_path,
        ];
    }

    /**
     * How this publication settled its Scripture Passage.
     *
     * HIR3 made the field required, so the export always states a settlement
     * rather than leaving the reader to infer one from a null. There are only
     * three things the exporter can honestly say:
     *
     * - the passage is linked;
     * - the run recorded a terminal outcome for it, which travels verbatim and
     *   is validated by HistoricScripturePassageRequirements like any other; or
     * - the source carries no Scripture reference at all, which is the same
     *   observation HistoricProcessingResultReadinessService skips over.
     *
     * A publication with a reference but no passage and no recorded outcome is
     * genuinely unsettled. Emitting that plainly refuses the bundle at the
     * single canonical read, before any row is written; inventing an approved
     * absence here would be exactly the silent approval HIR3 exists to remove.
     *
     * @return array<string, mixed>
     */
    private function scriptureOutcome(Sermon $sermon, mixed $recorded): array
    {
        if ($sermon->scripturePassage !== null) {
            return ['status' => 'linked'];
        }

        if (is_array($recorded)) {
            return $recorded;
        }

        if (blank($sermon->reference)) {
            return ['status' => 'approved_absent', 'reason' => 'source_has_no_passage'];
        }

        return ['status' => 'unsettled'];
    }

    /**
     * @param  Collection<int, ServiceSection>  $sections
     * @param  Collection<int|string, ChurchServiceItem>  $serviceItems
     * @return array<int, array<string, mixed>>
     */
    private function songVideos(MediaProcessingLog $log, Collection $sections, Collection $serviceItems): array
    {
        $sectionKeys = $sections->mapWithKeys(
            fn (ServiceSection $section): array => [$section->id => $this->sectionKey($log, $section, $serviceItems)],
        );

        return array_values(SongVideo::query()
            ->with([
                'song:id,canonical_key',
                'churchService:id,date,service',
            ])
            ->whereIn('service_section_id', $sectionKeys->keys())
            ->orderBy('service_section_id')
            ->get()
            ->map(fn (SongVideo $video): array => [
                'section_key' => $sectionKeys->get($video->service_section_id),
                'song_canonical_key' => $video->song->canonical_key,
                'church_service_identity' => $this->churchServiceIdentity($video->churchService),
                'video_file_path' => $video->video_file_path,
                'media_kind' => $video->media_kind->value,
                'mime_type' => $video->mime_type,
                'duration' => $video->duration,
                'recorded_date' => $video->recorded_date?->toDateString(),
                'is_featured' => $video->is_featured,
                'quiet_recording' => $video->quiet_recording,
            ])
            ->all());
    }

    /**
     * @param  Collection<int|string, ChurchServiceItem>  $serviceItems
     */
    private function serviceItemIdentity(?int $itemId, Collection $serviceItems): ?string
    {
        if ($itemId === null) {
            return null;
        }

        $identity = $serviceItems->get($itemId)?->canonical_identity;

        return is_string($identity) ? $identity : null;
    }

    private function churchServiceIdentity(?ChurchService $service): ?string
    {
        if ($service === null) {
            return null;
        }

        return $service->date->toDateString().'|'.$service->service->value;
    }

    /**
     * @param  Collection<int|string, ChurchServiceItem>  $serviceItems
     * @return array<string, mixed>|null
     */
    private function sectionMetadata(MediaProcessingLog $log, ServiceSection $section, Collection $serviceItems): ?array
    {
        if ($section->getRawOriginal('metadata') === null) {
            return null;
        }

        $metadata = $section->metadata?->toArray();

        if ($metadata === null) {
            return null;
        }

        $metadata = $this->withoutLocalSectionState($metadata);
        if (isset($metadata[MarkPlayedRecordingSongs::METADATA_KEY])) {
            $keys = array_values(array_unique([
                ...$section->playedRecordingPartnerKeys(),
                ...array_keys(PlayedRecordingPartners::byLocalIds($section->legacyPlayedRecordingPartnerIds())),
            ]));
            sort($keys);

            if ($keys === []) {
                unset($metadata[MarkPlayedRecordingSongs::METADATA_KEY]);
            } else {
                $metadata[MarkPlayedRecordingSongs::METADATA_KEY] = ['partner_keys' => $keys];
            }
        }

        $boundaryInputs = [];

        foreach ($metadata as $key => $value) {
            if (str_ends_with($key, '_boundary') && is_array($value) && is_array($value['inputs'] ?? null)) {
                $boundaryInputs[$key] = $this->portableBoundaryInputs($value['inputs'], $serviceItems);
                unset($metadata[$key]['inputs']);
            }
        }

        $portable = $this->portableMetadata($metadata, $serviceItems);

        foreach ($boundaryInputs as $key => $inputs) {
            $portable[$key]['inputs'] = $inputs;
        }

        return $portable;
    }

    /**
     * Section metadata the round writes that is local history or a local locator (2026-10-15,
     * when it failed every completed historic run). A sync's `superseded` signatures record the
     * section it replaced, with local item ids: history, dropped. A content hold travels, since
     * holds follow content, but the item it was on is a local id its span and transcript hash
     * already locate.
     *
     * @param  array<string, mixed>  $metadata
     * @return array<string, mixed>
     */
    private function withoutLocalSectionState(array $metadata): array
    {
        unset($metadata['superseded']);

        if (is_array($metadata['content_holds'] ?? null)) {
            $metadata['content_holds'] = array_map(static function (mixed $hold): mixed {
                if (is_array($hold)) {
                    unset($hold['church_service_item_id']);
                }

                return $hold;
            }, $metadata['content_holds']);
        }

        return $metadata;
    }

    /**
     * The files a boundary decision read: service artifacts, which the run's own metadata
     * carries as portable relative paths, so they are allowed here on the same terms.
     *
     * @param  array<mixed>  $inputs
     * @param  Collection<int|string, ChurchServiceItem>  $serviceItems
     * @return array<mixed>
     */
    private function portableBoundaryInputs(array $inputs, Collection $serviceItems): array
    {
        $portable = [];

        foreach ($inputs as $name => $input) {
            if (! is_array($input)) {
                $portable[$name] = $input;

                continue;
            }

            $path = $input['path'] ?? null;
            unset($input['path']);
            $input = $this->portableMetadataValue($input, $serviceItems, false);

            if ($path !== null) {
                if (! is_string($path) || ! str_starts_with($path, ServiceArtifactDisk::DURABLE_PREFIX) || str_contains($path, '..')) {
                    throw new RuntimeException('Historic durable metadata contains a boundary input outside the service artifacts.');
                }

                $input['path'] = $path;
            }

            $portable[$name] = $input;
        }

        return $portable;
    }

    /**
     * @param  array<string, mixed>|null  $metadata
     * @return array<string, mixed>|null
     */
    private function thumbnailMetadata(?array $metadata): ?array
    {
        if ($metadata === null) {
            return null;
        }

        return $this->portableMetadata($metadata, allowAssetPaths: true);
    }

    /**
     * Metadata is part of the durable graph, but its JSON values can contain
     * local foreign keys from review-time data. Keep the known portable form
     * and fail closed for any other ID/path-shaped field.
     *
     * @param  Collection<int|string, ChurchServiceItem>|null  $serviceItems
     * @return array<string, mixed>|null
     */
    private function portableMetadata(
        mixed $metadata,
        ?Collection $serviceItems = null,
        bool $allowAssetPaths = false,
    ): ?array {
        if ($metadata === null) {
            return null;
        }

        if (! is_array($metadata)) {
            throw new RuntimeException('Historic durable metadata must be an object or null.');
        }

        return $this->portableMetadataValue($metadata, $serviceItems, $allowAssetPaths);
    }

    /**
     * @param  Collection<int|string, ChurchServiceItem>|null  $serviceItems
     * @param  array<string, mixed>  $metadata
     * @return array<string, mixed>
     */
    private function portableMetadataValue(
        array $metadata,
        ?Collection $serviceItems,
        bool $allowAssetPaths,
    ): array {
        $portable = [];

        foreach ($metadata as $key => $value) {
            if (str_ends_with($key, '_user_id')) {
                continue;
            }

            /**
             * The speaker model records which local `speaker_profiles` row it
             * matched. The decision itself travels as `preacher_slug`, the
             * confidence and margin, so the profile row identity carries no
             * meaning at the destination and is dropped.
             */
            if ($key === 'matched_profile_id') {
                continue;
            }

            /**
             * What a talk-type proposal read: local run, item, outline-section and service rows and
             * the artifact path of the transcript. Its `input_hash` travels and stands for it.
             */
            if ($key === 'input_provenance') {
                continue;
            }

            /**
             * Boundary evidence's record of the local artifact files it read: each entry a path and its
             * status. Its `inputs_fingerprint` stands for them and travels. Any other `inputs` is not
             * this record and goes through the checks below.
             */
            if ($key === 'inputs' && $this->isLocalInputFileRecord($value)) {
                continue;
            }

            /** A talk-type rule's name, or null when no rule decided: a label, not a row. */
            if ($key === 'rule_id' && ($value === null || (is_string($value) && ! is_numeric($value)))) {
                $portable[$key] = $value;

                continue;
            }

            /**
             * The size and sha256 of each file a publication candidate was cut to, keyed by the
             * file's role. Promotion checks the imported bytes against them, so they travel; each
             * entry is exactly a size and a hash, or the export fails.
             */
            if ($key === PublicationCandidate::DIGESTS_KEY) {
                $portable[$key] = $this->portableDigests($value);

                continue;
            }

            if ($key === 'preacher_id') {
                $preacherName = $metadata['preacher_name'] ?? null;

                if ($value !== null && (! is_numeric($value) || ! is_string($preacherName) || trim($preacherName) === '')) {
                    throw new RuntimeException('Historic durable metadata contains an unresolved preacher identity.');
                }

                if (is_string($preacherName) && trim($preacherName) !== '') {
                    $portable['preacher_slug'] = str($preacherName)->slug()->toString();
                }

                continue;
            }

            if ($key === 'song_id') {
                $songKey = $this->songCanonicalKey(is_numeric($value) ? (int) $value : null, $serviceItems);

                if ($value !== null && $songKey === null) {
                    throw new RuntimeException('Historic durable metadata contains an unresolved song identity.');
                }

                if ($songKey !== null) {
                    $portable['song_canonical_key'] = $songKey;
                }

                continue;
            }

            if ($key === 'base_church_service_item_id') {
                $itemId = is_numeric($value) ? (int) $value : null;
                $identity = $itemId === null
                    ? null
                    : $serviceItems?->get($itemId)?->canonical_identity;
                $identity ??= $itemId === null
                    ? null
                    : ChurchServiceItem::query()->whereKey($itemId)->value('canonical_identity');

                if ($value !== null && (! is_string($identity) || $identity === '')) {
                    throw new RuntimeException('Historic durable metadata contains an unresolved service item identity.');
                }

                if ($identity !== null) {
                    $portable['base_church_service_item_identity'] = $identity;
                }

                continue;
            }

            /**
             * References the round's decisions record (2026-10-15): a section of this run by
             * its export key (the persister maps it back), a song by its canonical key, as
             * `song_id` above. Anything else of that shape still fails below.
             */
            if (preg_match('/(^|_)section_id$/', $key) === 1) {
                $portable[substr($key, 0, -2).'key'] = $this->sectionReference($value);

                continue;
            }

            if (preg_match('/(^|_)section_ids$/', $key) === 1 && is_array($value)) {
                $portable[substr($key, 0, -3).'keys'] = array_map(fn (mixed $id): ?string => $this->sectionReference($id), array_values($value));

                continue;
            }

            if ($key === 'following_sections' && is_array($value) && array_is_list($value)) {
                $portable[$key] = array_map(function (mixed $following) use ($serviceItems, $allowAssetPaths): mixed {
                    if (! is_array($following) || ! array_key_exists('id', $following)) {
                        return $following;
                    }

                    $sectionKey = $this->sectionReference($following['id']);
                    unset($following['id']);

                    return ['section_key' => $sectionKey, ...$this->portableMetadataValue($following, $serviceItems, $allowAssetPaths)];
                }, $value);

                continue;
            }

            if (str_ends_with($key, '_song_id')) {
                $songKey = $this->songCanonicalKey(is_numeric($value) ? (int) $value : null, $serviceItems);

                if ($value !== null && $songKey === null) {
                    throw new RuntimeException("Historic durable metadata contains an unresolved song identity in {$key}.");
                }

                $portable[substr($key, 0, -2).'canonical_key'] = $songKey;

                continue;
            }

            /** A publication candidate's UUID is minted, not a local row, so it travels like `processing_id`. */
            if ($key === 'candidate_id' && is_string($value) && Str::isUuid($value)) {
                $portable[$key] = $value;

                continue;
            }

            /** A null identity names nothing local. */
            if ($value === null && HistoricProcessingResultFieldClassifier::isIdentityKey($key)) {
                $portable[$key] = null;

                continue;
            }

            if (
                HistoricProcessingResultFieldClassifier::isPathKey($key)
                && (! $allowAssetPaths || ! in_array($key, [
                    'plain_thumbnail_path',
                    'card_thumbnail_path',
                    'overlay_thumbnail_path',
                    'plain_path',
                    'card_path',
                    'overlay_path',
                ], true))
            ) {
                throw new RuntimeException("Historic durable metadata contains an unclassified path field: {$key}.");
            }

            if (HistoricProcessingResultFieldClassifier::isIdentityKey($key) && ! $this->isKnownPortableIdentityKey($key, $allowAssetPaths)) {
                throw new RuntimeException("Historic durable metadata contains an unclassified identity field: {$key}.");
            }

            if (is_array($value)) {
                $portable[$key] = array_is_list($value)
                    ? array_map(
                        fn (mixed $item): mixed => is_array($item)
                            ? $this->portableMetadataValue($item, $serviceItems, $allowAssetPaths)
                            : $item,
                        $value,
                    )
                    : $this->portableMetadataValue($value, $serviceItems, $allowAssetPaths);

                continue;
            }

            $portable[$key] = $value;
        }

        return $portable;
    }

    private function isLocalInputFileRecord(mixed $inputs): bool
    {
        if (! is_array($inputs) || $inputs === [] || array_is_list($inputs)) {
            return false;
        }

        foreach ($inputs as $input) {
            if (! is_array($input) || ! array_key_exists('path', $input) || ! array_key_exists('status', $input)) {
                return false;
            }
        }

        return true;
    }

    /** @return array<string, array{size: int, sha256: string}> */
    private function portableDigests(mixed $digests): array
    {
        if (! is_array($digests)) {
            throw new RuntimeException('Historic durable metadata has a candidate digest record that is not a map.');
        }

        foreach ($digests as $role => $digest) {
            if (! is_string($role)
                || ! HistoricProcessingResultFieldClassifier::isPathKey($role)
                || ! is_array($digest)
                || array_keys($digest) !== ['size', 'sha256'] && array_keys($digest) !== ['sha256', 'size']
                || ! is_int($digest['size'])
                || ! is_string($digest['sha256'])
                || preg_match('/\A[0-9a-f]{64}\z/', $digest['sha256']) !== 1) {
                throw new RuntimeException('Historic durable metadata has a candidate digest that is not a role with a size and sha256.');
            }
        }

        /** @var array<string, array{size: int, sha256: string}> $digests */
        return $digests;
    }

    private function sectionReference(mixed $id): ?string
    {
        if ($id === null) {
            return null;
        }

        $sectionKey = is_numeric($id) ? ($this->sectionKeysById[(int) $id] ?? null) : null;

        if ($sectionKey === null) {
            throw new RuntimeException('Historic durable metadata names a section outside the run.');
        }

        return $sectionKey;
    }

    /** @param Collection<int|string, ChurchServiceItem>|null $serviceItems */
    private function songCanonicalKey(?int $songId, ?Collection $serviceItems): ?string
    {
        if ($songId === null) {
            return null;
        }

        if ($serviceItems !== null) {
            foreach ($serviceItems as $item) {
                if ($item->song_id === $songId && is_string($item->song?->canonical_key)) {
                    return $item->song->canonical_key;
                }
            }
        }

        $canonicalKey = Song::query()->whereKey($songId)->value('canonical_key');

        return is_string($canonicalKey) ? $canonicalKey : null;
    }

    private function isKnownPortableIdentityKey(string $key, bool $allowAssetPaths): bool
    {
        /**
         * `processing_id` is a UUID the bundle carries as `processing_key` and
         * the persister recreates verbatim, so it is not a local row identity.
         * `portableHashValue` already exempts it; the durable-metadata guard did
         * not, which failed every run whose section metadata records the
         * publication-candidate extraction that produced it.
         */
        if ($key === 'processing_id') {
            return true;
        }

        return $allowAssetPaths && in_array($key, [
            'selected_thumbnail_candidate_id',
            'id',
        ], true);
    }

    /**
     * @param  array<string, mixed>  $inventory
     */
    public function logicalHash(array $inventory): string
    {
        return CanonicalJson::hash($this->portableHashProjection($inventory));
    }

    /**
     * @param  array<string, mixed>  $inventory
     * @return array<string, mixed>
     */
    private function portableHashProjection(array $inventory): array
    {
        $projection = $this->portableHashValue($inventory);
        unset($projection['logical_hash']);

        return $projection;
    }

    private function portableHashValue(mixed $value, string $path = ''): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        $portable = [];

        foreach ($value as $nestedKey => $nestedValue) {
            if ($nestedKey === 'historic_promotion') {
                continue;
            }

            if (is_string($nestedKey) && HistoricProcessingResultFieldClassifier::isPathKey($nestedKey)) {
                $portable[$nestedKey] = null;

                continue;
            }

            if (
                is_string($nestedKey)
                && HistoricProcessingResultFieldClassifier::isIdentityKey($nestedKey)
                && $nestedKey !== 'processing_id'
                && ! (
                    $nestedKey === 'selected_thumbnail_candidate_id'
                    || ($nestedKey === 'id' && str_contains($path, 'thumbnail_candidates'))
                )
            ) {
                continue;
            }

            $nestedPath = $path === '' ? (string) $nestedKey : "{$path}.{$nestedKey}";
            $portable[$nestedKey] = $this->portableHashValue($nestedValue, $nestedPath);
        }

        return array_is_list($value) ? array_values($portable) : $portable;
    }

    private function segmentKey(MediaProcessingLog $log, LivestreamSegment $segment): string
    {
        return "{$log->processing_id}:segment:{$segment->segment_index}";
    }

    /** @param Collection<int|string, ChurchServiceItem> $serviceItems */
    private function sectionKey(MediaProcessingLog $log, ServiceSection $section, Collection $serviceItems): string
    {
        return $this->sectionKey->for(
            $log->processing_id,
            $section,
            $this->serviceItemIdentity($section->church_service_item_id, $serviceItems),
        );
    }
}
