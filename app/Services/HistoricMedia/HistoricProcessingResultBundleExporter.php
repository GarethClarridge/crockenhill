<?php

declare(strict_types=1);

namespace App\Services\HistoricMedia;

use App\Data\HistoricStagingContext;
use App\Data\PortableChurchServiceSourceRevision;
use App\Enums\ChurchServiceCanonicalFinalization;
use App\Enums\ChurchServiceSource;
use App\Enums\MediaOutputKind;
use App\Models\ChurchService;
use App\Models\ChurchServiceSourceRecord;
use App\Models\MediaProcessingLog;
use App\Models\Sermon;
use App\Models\ServiceSection;
use App\Models\SongVideo;
use App\Services\ChurchService\ChurchServiceConvergenceBundleExporter;
use App\Services\ChurchService\ChurchServiceEvidenceSet;
use App\Support\CanonicalJson;
use App\Support\MediaAssetPath;
use App\Support\SeedSignature;
use App\Support\ServiceArtifactDisk;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

class HistoricProcessingResultBundleExporter
{
    public function __construct(
        private readonly HistoricProcessingResultInventory $inventory,
        private readonly HistoricProcessingResultReadinessService $readiness,
        private readonly HistoricProcessingResultBundle $bundles,
        private readonly HistoricProcessingResultBundleFiles $files,
        private readonly HistoricStagingGuard $stagingGuard,
        private readonly HistoricStagingContextRegistry $stagingContextRegistry,
        private readonly HistoricProcessingFingerprint $fingerprints,
        private readonly ChurchServiceEvidenceSet $evidenceSet,
        private readonly ChurchServiceConvergenceBundleExporter $convergenceExporter,
    ) {}

    /**
     * The fingerprint is read back from the runs themselves rather than passed
     * in: an export must reveal a changed pipeline, not relabel old output with
     * whatever the operator typed.
     *
     * @param  list<string>  $processingIds
     * @return array{path: string, bundle_hash: string, service_count: int}
     */
    public function export(
        array $processingIds,
        string $batchHash,
        string $outputPath,
    ): array {
        $processingIds = array_values(array_unique($processingIds));
        $found = MediaProcessingLog::query()->whereIn('processing_id', $processingIds)->count();

        if ($processingIds === [] || $found !== count($processingIds)) {
            throw new RuntimeException('Every selected historic processing run must exist exactly once.');
        }

        $stagingContext = $this->stagingContextFor($processingIds);

        if (! $stagingContext instanceof HistoricStagingContext) {
            throw new RuntimeException('Historic exports require every selected run to carry its approved staging context.');
        }

        if (! hash_equals($stagingContext->manifestHash, $batchHash)) {
            throw new RuntimeException('Historic export batch hash must match the manifest that authorised its staging context.');
        }

        $persistedFingerprint = $this->persistedProcessingFingerprint($processingIds);
        $this->fingerprints->assertPortable($persistedFingerprint);

        return $this->stagingContextRegistry->within(
            $stagingContext,
            fn (): array => $this->exportFromActiveStorage($processingIds, $batchHash, $persistedFingerprint, $outputPath),
        );
    }

    /**
     * @param  list<string>  $processingIds
     * @param  array<string, mixed>  $processingFingerprint
     * @return array{path: string, bundle_hash: string, service_count: int}
     */
    private function exportFromActiveStorage(
        array $processingIds,
        string $batchHash,
        array $processingFingerprint,
        string $outputPath,
    ): array {
        /**
         * Stream the batch rather than materialising every run and its eager-loaded
         * service graph at once. Each run's models fall out of scope as the cursor
         * advances, so peak memory tracks the largest single run, not the batch.
         *
         * @var array<string, array<string, mixed>> $built
         */
        $built = [];

        /**
         * Ids first, then the rows by key. Looking runs up by `processing_id` and ordering whole rows
         * by id made MySQL sort 100–425 KB of metadata per run, which ran out of the default 256 KB
         * sort buffer on 20 canary runs (stage C part 4, 12-02); a key range needs no sort.
         */
        $runIds = MediaProcessingLog::query()->whereIn('processing_id', $processingIds)->pluck('id')->all();

        MediaProcessingLog::query()
            ->with(['churchService.mergeProposals:id,church_service_id,status', 'churchService.reviewSessions', 'churchService.sourceRecords.assertions.sourceRecord'])
            ->whereKey($runIds)
            ->lazyById()
            ->each(function (MediaProcessingLog $run) use (&$built): void {
                $built[$run->processing_id] = $this->service($run);
            });

        $services = [];

        foreach ($processingIds as $processingId) {
            if (! isset($built[$processingId])) {
                throw new RuntimeException("Historic processing run {$processingId} could not be loaded.");
            }

            $services[] = $built[$processingId];
        }

        $bundle = $this->bundles->make($batchHash, $processingFingerprint, $services);

        return [
            'path' => $this->files->write($outputPath, $bundle),
            'bundle_hash' => $bundle['bundle_hash'],
            'service_count' => count($services),
        ];
    }

    /**
     * A newly dispatched historic batch always records the context that selected
     * its private root. A mixed export would resolve a portion of the media from
     * the wrong root, so fail closed rather than falling back to global storage.
     *
     * The manifest is immutable for the life of a batch. Amending it produces a
     * new manifest hash, hence a new plan hash, a new batch root and a new
     * approved batch — runs from before and after an amendment are two batches
     * and export as two bundles. The message below says so, because the
     * alternative is an operator staring at a refusal mid-pass with no idea
     * which runs to split out.
     *
     * @param  list<string>  $processingIds
     */
    private function stagingContextFor(array $processingIds): ?HistoricStagingContext
    {
        $contexts = MediaProcessingLog::query()
            ->whereIn('processing_id', $processingIds)
            ->get(['processing_id', 'processing_metadata'])
            ->mapWithKeys(function (MediaProcessingLog $run): array {
                $metadata = $run->processing_metadata?->toArray() ?? [];
                $context = data_get($metadata, 'historic_import.staging_context');

                return [$run->processing_id => is_array($context) ? $context : []];
            })
            ->all();

        $withContext = array_filter($contexts, static fn (array $context): bool => $context !== []);

        if ($withContext === []) {
            return null;
        }

        if (count($withContext) !== count($processingIds)) {
            $missing = array_keys(array_diff_key($contexts, $withContext));

            throw new RuntimeException(
                'Historic exports cannot mix runs with and without an approved staging context. These runs carry none: '
                .implode(', ', $missing).'.'
            );
        }

        $planHashes = [];

        foreach ($withContext as $processingId => $context) {
            $planHash = is_string($context['plan_hash'] ?? null) ? $context['plan_hash'] : 'unknown';
            $planHashes[$planHash][] = $processingId;
        }

        if (count($planHashes) > 1) {
            throw new RuntimeException(
                'Historic exports must select runs from one approved staging context, and these runs span '
                .count($planHashes).' of them: '
                .implode('; ', array_map(
                    static fn (string $planHash, array $runs): string => substr($planHash, 0, 12).' => '.implode(', ', $runs),
                    array_keys($planHashes),
                    $planHashes,
                ))
                .'. An amended manifest is a new approved batch: export each plan hash as its own Bundle A.'
            );
        }

        return HistoricStagingContext::fromArray(array_values($withContext)[0]);
    }

    /**
     * Every selected run must retain the exact output-affecting configuration
     * captured at dispatch. Never rebuild this from today's config: an export
     * must reveal a changed pipeline rather than relabel old output as new.
     *
     * @param  list<string>  $processingIds
     * @return array<string, mixed>
     */
    private function persistedProcessingFingerprint(array $processingIds): array
    {
        $fingerprints = MediaProcessingLog::query()
            ->whereIn('processing_id', $processingIds)
            ->get(['processing_id', 'processing_metadata'])
            ->map(function (MediaProcessingLog $run): array {
                $metadata = $run->processing_metadata?->toArray() ?? [];
                $fingerprint = $metadata['processing_fingerprint'] ?? null;

                if (! is_array($fingerprint) || $fingerprint === []) {
                    throw new RuntimeException("Historic processing run {$run->processing_id} has no pinned processing fingerprint.");
                }

                return $this->fingerprints->normalize($fingerprint);
            })
            ->all();

        /** @var array<string, mixed> $first */
        $first = $fingerprints[0];

        foreach ($fingerprints as $fingerprint) {
            if (CanonicalJson::hash($fingerprint) !== CanonicalJson::hash($first)) {
                throw new RuntimeException('Historic exports must select runs with one pinned processing fingerprint.');
            }
        }

        return $first;
    }

    /** @return array<string, mixed> */
    private function service(MediaProcessingLog $run): array
    {
        $firstRead = $this->readiness->audit($run);
        $freshRun = $run->fresh() ?? $run;
        $secondRead = $this->readiness->audit($freshRun, $firstRead->logicalHash);

        if (! $firstRead->ready || ! $secondRead->ready) {
            throw new RuntimeException(implode(' ', array_unique([...$firstRead->reasons, ...$secondRead->reasons])));
        }

        $service = $run->churchService;

        if ($service === null) {
            throw new RuntimeException("Processing run {$run->processing_id} has no finally reviewed church service.");
        }

        $preReviewHash = $service->canonical_finalization === ChurchServiceCanonicalFinalization::Automatic
            ? $this->convergenceExporter->automaticPreReviewHash($service)
            : $this->manualPreReviewHash($run, $service);

        $livestream = $service->sourceRecords
            ->where('source', ChurchServiceSource::Livestream)
            ->sortByDesc('captured_at')
            ->first();

        if (! $livestream instanceof ChurchServiceSourceRecord || ! $livestream->payload_complete) {
            throw new RuntimeException("Processing run {$run->processing_id} has no complete Livestream source revision.");
        }

        $mediaGraph = $this->inventory->build($run);
        SeedSignature::assertMediaGraphClean($mediaGraph, 'Historic result export');

        return [
            'date' => $service->date->toDateString(),
            'service' => $service->service->value,
            'source_manifest_hash' => CanonicalJson::hash(
                data_get($mediaGraph, 'metadata.historic_import.sources', []),
            ),
            'evidence_set_hash' => $this->evidenceSet->hash($service->sourceRecords),
            'pre_review_hash' => $preReviewHash,
            'media_graph' => $mediaGraph,
            'livestream_source_revision' => $this->sourceRevision($livestream, $run, $mediaGraph),
            'assets' => $this->assets($mediaGraph, $run),
        ];
    }

    private function manualPreReviewHash(MediaProcessingLog $run, ChurchService $service): string
    {
        if ($service->reviewed_canonical_revision === null) {
            throw new RuntimeException("Processing run {$run->processing_id} has no finally reviewed church service.");
        }

        $review = $service->reviewSessions
            ->whereNotNull('completed_at')
            ->sortByDesc('completed_at')
            ->first();

        if ($review === null || blank($review->base_canonical_hash)) {
            throw new RuntimeException("Processing run {$run->processing_id} has no completed canonical review base.");
        }

        return $review->base_canonical_hash;
    }

    /**
     * @param  array<string, mixed>  $mediaGraph
     * @return array<string, mixed>
     */
    private function sourceRevision(
        ChurchServiceSourceRecord $record,
        MediaProcessingLog $run,
        array $mediaGraph,
    ): array {
        return PortableChurchServiceSourceRevision::seal(ChurchServiceSource::Livestream, [
            'source_key' => $record->source_key,
            'revision_hash' => $record->revision_hash,
            'input_hash' => $record->input_hash,
            'batch_hash' => $record->batch_hash,
            'processing_fingerprint' => $record->processing_fingerprint,
            'service_content' => $record->service_content,
            'payload_complete' => $record->payload_complete,
            'captured_at' => $record->captured_at?->toISOString(),
            'assertions' => $record->assertions->sortBy('assertion_key')->map(function ($assertion) use ($run, $mediaGraph): array {
                $metadata = $assertion->metadata ?? [];
                $localSectionId = $metadata['livestream_service_section_id'] ?? null;
                $processingKey = $metadata['livestream_processing_id'] ?? null;
                unset($metadata['livestream_service_section_id'], $metadata['oos_item_id'], $metadata['livestream_processing_id']);
                if (is_string($processingKey)) {
                    $metadata['livestream_processing_key'] = $processingKey;
                }

                if (is_numeric($localSectionId)) {
                    $section = $run->serviceSections->firstWhere('id', (int) $localSectionId);

                    if ($section === null) {
                        throw new RuntimeException("Livestream assertion {$assertion->assertion_key} references a section outside its run.");
                    }

                    $portableSection = null;

                    foreach ($mediaGraph['sections'] as $candidate) {
                        if (is_array($candidate) && ($candidate['section_order'] ?? null) === $section->section_order) {
                            $portableSection = $candidate;
                            break;
                        }
                    }

                    if (! is_array($portableSection)) {
                        throw new RuntimeException("Livestream assertion {$assertion->assertion_key} has no portable section identity.");
                    }

                    $metadata['livestream_service_section_key'] = $portableSection['section_key'];
                }

                /**
                 * The segments an assertion came from, by local row id; they travel as the graph's segment
                 * keys (stage C part 4, 12-02). A segment outside the run fails the export.
                 */
                if (is_array($metadata['livestream_projection']['source_segment_ids'] ?? null)) {
                    $metadata['livestream_projection']['source_segment_keys'] = array_map(function (mixed $segmentId) use ($assertion, $run): string {
                        $segment = $run->segments->firstWhere('id', is_numeric($segmentId) ? (int) $segmentId : null);

                        if ($segment === null) {
                            throw new RuntimeException("Livestream assertion {$assertion->assertion_key} references a segment outside its run.");
                        }

                        return "{$run->processing_id}:segment:{$segment->segment_index}";
                    }, array_values($metadata['livestream_projection']['source_segment_ids']));
                    unset($metadata['livestream_projection']['source_segment_ids']);
                }

                return [
                    'assertion_key' => $assertion->assertion_key,
                    'source_position' => $assertion->source_position,
                    'evidence_kind' => $assertion->evidence_kind->value,
                    'type' => $assertion->type,
                    'section_type' => $assertion->section_type?->value,
                    'title' => $assertion->title,
                    'source_title' => $assertion->source_title,
                    'normalized_title' => $assertion->normalized_title,
                    'song_canonical_key' => $assertion->song_canonical_key,
                    'scripture_reference' => $assertion->scripture_reference,
                    'normalized_scripture_key' => $assertion->normalized_scripture_key,
                    'start_seconds' => $assertion->start_seconds,
                    'end_seconds' => $assertion->end_seconds,
                    'confidence' => $assertion->confidence === null ? null : (float) $assertion->confidence,
                    'metadata' => $metadata === [] ? null : $metadata,
                ];
            })->values()->all(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $graph
     * @return list<array{path: string, size: int, sha256: string, kind: string, roles: list<string>}>
     */
    private function assets(array $graph, MediaProcessingLog $run): array
    {
        $quarantined = $this->quarantinedPaths($run);
        $quarantineDisk = (string) config('media-processing.storage.historic_quarantine_disk');
        $mediaDisk = static fn (string $path): string => isset($quarantined[$path]) ? $quarantineDisk : MediaAssetPath::disk();
        $references = [];
        $roleSources = [];

        $addReference = function (string $role, string $path, string $disk, string $kind) use (&$references, &$roleSources): void {
            $this->guardAssetPath($path);
            $source = "{$disk}\0{$path}";

            if (isset($roleSources[$role]) && $roleSources[$role] !== $source) {
                throw new RuntimeException("Historic asset role {$role} resolves to more than one source.");
            }

            $roleSources[$role] = $source;
            $referenceKey = $source;

            if (isset($references[$referenceKey])) {
                $references[$referenceKey]['roles'][$role] = true;
                $references[$referenceKey]['kind'] = $this->mergeAssetKinds($references[$referenceKey]['kind'], $kind);

                return;
            }

            $references[$referenceKey] = [
                'path' => $path,
                'disk' => $disk,
                'kind' => $kind,
                'roles' => [$role => true],
            ];
        };

        foreach (HistoricProcessingResultAssetRole::RUN_FIELDS as $field) {
            $path = data_get($graph, "run.{$field}");

            if (is_string($path) && $path !== '') {
                $addReference(
                    HistoricProcessingResultAssetRole::run($field),
                    $path,
                    in_array($field, ['rms_log_path', 'audio_timeline_path'], true) ? ServiceArtifactDisk::for($path) : $mediaDisk($path),
                    $this->assetKind($field),
                );
            }
        }

        foreach (data_get($graph, 'metadata.service_artifacts', []) as $artifact) {
            if (is_array($artifact) && is_string($artifact['path'] ?? null)) {
                $addReference(
                    HistoricProcessingResultAssetRole::serviceArtifact($artifact),
                    $artifact['path'],
                    ServiceArtifactDisk::for($artifact['path']),
                    HistoricProcessingResultAssetRole::serviceArtifactKind($artifact['kind'] ?? null),
                );
            }
        }

        foreach (data_get($graph, 'publications', []) as $publication) {
            if (! is_array($publication) || ! is_string($publication['publication_key'] ?? null)) {
                continue;
            }

            $publicationKey = $publication['publication_key'];

            foreach (HistoricProcessingResultAssetRole::PUBLICATION_FIELDS as $field) {
                $path = $publication[$field] ?? null;

                if (is_string($path) && $path !== '') {
                    $addReference(
                        HistoricProcessingResultAssetRole::publicationField($publicationKey, $field),
                        $path,
                        $mediaDisk($path),
                        $this->assetKind($field),
                    );
                }
            }

            $thumbnailMetadata = $publication['thumbnail_metadata'] ?? null;

            if (is_array($thumbnailMetadata)) {
                foreach (HistoricProcessingResultAssetRole::THUMBNAIL_METADATA_FIELDS as $field) {
                    $path = $thumbnailMetadata[$field] ?? null;

                    if (is_string($path) && $path !== '') {
                        $addReference(
                            HistoricProcessingResultAssetRole::publicationThumbnailMetadata($publicationKey, $field),
                            $path,
                            $mediaDisk($path),
                            'thumbnail',
                        );
                    }
                }

                foreach (array_values($thumbnailMetadata['thumbnail_candidates'] ?? []) as $candidateIndex => $candidate) {
                    if (! is_array($candidate)) {
                        continue;
                    }

                    foreach (HistoricProcessingResultAssetRole::THUMBNAIL_CANDIDATE_FIELDS as $field) {
                        $path = $candidate[$field] ?? null;

                        if (is_string($path) && $path !== '') {
                            $addReference(
                                HistoricProcessingResultAssetRole::publicationThumbnailCandidate(
                                    $publicationKey,
                                    $candidateIndex,
                                    $field,
                                ),
                                $path,
                                $mediaDisk($path),
                                'thumbnail',
                            );
                        }
                    }
                }
            }
        }

        foreach (data_get($graph, 'sections', []) as $section) {
            if (! is_array($section) || ! is_string($section['section_key'] ?? null)) {
                continue;
            }

            foreach (HistoricProcessingResultAssetRole::SECTION_FIELDS as $field) {
                $path = $section[$field] ?? null;

                if (is_string($path) && $path !== '') {
                    $addReference(
                        HistoricProcessingResultAssetRole::section($section['section_key'], $field),
                        $path,
                        $mediaDisk($path),
                        $this->assetKind($field),
                    );
                }
            }
        }

        foreach (data_get($graph, 'song_videos', []) as $songVideo) {
            if (! is_array($songVideo) || ! is_string($songVideo['section_key'] ?? null)) {
                continue;
            }

            $path = $songVideo[HistoricProcessingResultAssetRole::SONG_VIDEO_FIELD] ?? null;

            if (is_string($path) && $path !== '') {
                $addReference(
                    HistoricProcessingResultAssetRole::songVideo($songVideo['section_key']),
                    $path,
                    $mediaDisk($path),
                    ($songVideo['media_kind'] ?? null) === MediaOutputKind::Audio->value ? 'audio' : 'video',
                );
            }
        }

        $this->stagingGuard->assertExportSourcesAreStaged(
            array_values(array_unique(array_column($references, 'disk'))),
            allowQuarantine: $quarantined !== [],
        );

        uasort($references, fn (array $left, array $right): int => [$left['path'], $left['disk']] <=> [$right['path'], $right['disk']]);
        $content = [];

        foreach ($references as $reference) {
            $storage = Storage::disk($reference['disk']);

            if (! $storage->exists($reference['path'])) {
                throw new RuntimeException("Staged asset is missing: {$reference['path']}.");
            }

            $size = $storage->size($reference['path']);
            $sha256 = $this->hash($storage, $reference['path']);
            $contentKey = "{$size}:{$sha256}";
            $roles = array_keys($reference['roles']);

            if (isset($content[$contentKey])) {
                $content[$contentKey]['roles'] = array_values(array_unique([
                    ...$content[$contentKey]['roles'],
                    ...$roles,
                ]));
                sort($content[$contentKey]['roles']);
                $content[$contentKey]['kind'] = $this->mergeAssetKinds(
                    $content[$contentKey]['kind'],
                    $reference['kind'],
                );

                continue;
            }

            sort($roles);
            $content[$contentKey] = [
                'path' => $reference['path'],
                'size' => $size,
                'sha256' => $sha256,
                'kind' => $reference['kind'],
                'roles' => $roles,
            ];
        }

        return array_values($content);
    }

    private function assetKind(string $field): string
    {
        return match (true) {
            $field === 'audio_timeline_path' => 'artifact',
            str_contains($field, 'audio') => 'audio',
            str_contains($field, 'video') => 'video',
            str_contains($field, 'transcript') => 'transcript',
            str_contains($field, 'thumbnail') => 'thumbnail',
            default => 'artifact',
        };
    }

    private function mergeAssetKinds(string $left, string $right): string
    {
        return $left === $right ? $left : 'mixed';
    }

    private function guardAssetPath(string $path): void
    {
        if (
            $path === ''
            || str_starts_with($path, '/')
            || str_contains($path, '../')
            || str_contains($path, '\\')
        ) {
            throw new RuntimeException("Unsafe historic asset path: {$path}.");
        }
    }

    private function hash(FilesystemAdapter $disk, string $path): string
    {
        $stream = $disk->readStream($path);

        if (! is_resource($stream)) {
            throw new RuntimeException("Staged asset could not be opened: {$path}.");
        }

        $context = hash_init('sha256');

        try {
            hash_update_stream($context, $stream);

            return hash_final($context);
        } finally {
            fclose($stream);
        }
    }

    /**
     * The paths this run's own rows record on the historic quarantine disk. Promotion moves a run's
     * sermon, section and song files there and records it on each row (`asset_disk`), so after
     * promotion nothing is left in staging; the export reads exactly these paths from quarantine and
     * every other path from staging, so quarantine is never a second place to look (stage C part 4).
     *
     * @return array<string, true>
     */
    private function quarantinedPaths(MediaProcessingLog $run): array
    {
        $disk = config('media-processing.storage.historic_quarantine_disk');

        if (! is_string($disk) || $disk === '') {
            return [];
        }

        $sectionIds = ServiceSection::query()->where('media_processing_log_id', $run->id)->pluck('id');
        $sermonIds = ServiceSection::query()->whereKey($sectionIds)->whereNotNull('published_sermon_id')->pluck('published_sermon_id')
            ->push($run->sermon_id)->filter()->unique();
        $paths = [];
        $collect = static function (mixed $value) use (&$collect, &$paths): void {
            if (is_string($value) && $value !== '') {
                $paths[$value] = true;
            } elseif (is_array($value)) {
                array_walk($value, $collect);
            }
        };

        foreach (Sermon::query()->whereKey($sermonIds)->where('asset_disk', $disk)->get() as $sermon) {
            foreach (HistoricProcessingResultAssetRole::PUBLICATION_FIELDS as $field) {
                $collect($sermon->getAttribute($field));
            }

            $collect($sermon->thumbnail_metadata?->toArray());
        }

        foreach (ServiceSection::query()->whereKey($sectionIds)->where('asset_disk', $disk)->get() as $section) {
            foreach (HistoricProcessingResultAssetRole::SECTION_FIELDS as $field) {
                $collect($section->getAttribute($field));
            }
        }

        foreach (SongVideo::query()->whereIn('service_section_id', $sectionIds)->where('asset_disk', $disk)->get() as $songVideo) {
            $collect($songVideo->getAttribute(HistoricProcessingResultAssetRole::SONG_VIDEO_FIELD));
        }

        return $paths;
    }
}
