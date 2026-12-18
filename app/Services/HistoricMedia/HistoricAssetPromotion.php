<?php

declare(strict_types=1);

namespace App\Services\HistoricMedia;

use App\Data\ServiceSectionMetadata;
use App\Enums\MediaOutputKind;
use App\Enums\SermonPublicationState;
use App\Enums\ServiceSectionPublicationStatus;
use App\Enums\ServiceSectionType;
use App\Models\MediaProcessingLog;
use App\Models\Sermon;
use App\Models\ServiceSection;
use App\Models\SongVideo;
use App\Services\ChurchService\SectionPublication\SongPublicationHandler;
use App\Services\Import\HistoricSermonPublicationService;
use App\Services\Media\RecordedVideoOutput;
use App\Services\Sermon\SermonPromotionAssets;
use App\Support\PublicationCandidate;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Promote a historic run's durable outputs from working staging to the private
 * quarantine disk (plan §Phase 5, items 2, 3 and 7).
 *
 * Until this existed the direct processing lane simply left everything on
 * staging. Nothing set `sermons.asset_disk`, so the column the whole quarantine
 * model reads was null, and the records were created in the default `published`
 * state pointing at paths on a removable working volume. The bundle-import lane
 * had the opposite behaviour all along — {@see HistoricMediaGraphPersister}
 * creates its sermons `Quarantined` with `asset_disk` set to the quarantine disk
 * — so this closes the gap rather than inventing a second convention.
 *
 * **Paths do not move; the disk identity does.** A promoted asset keeps the exact
 * relative path it was written to, and only `asset_disk` changes. That is the
 * same convention {@see HistoricSermonPublicationService}
 * uses in the other direction when it releases quarantine to production, so the
 * two halves of the custody chain agree about what a destination identity is.
 *
 * **Copy, verify, then delete.** New direct-pipeline bytes are streamed
 * create-only into quarantine and checked by exact size before the database is
 * touched; an existing destination is hashed against its staging source only
 * to classify an identical replay or a conflict. The live destination is
 * verified a second time after the record is bound to it. Only then is the
 * staging copy removed. The transient cost is one extra copy of the largest
 * single asset, never a second copy of the pass.
 *
 * Deletion trigger: Delete after IC8 closeout, alongside the historic-video
 * dispatcher and once every historic asset has been released or discarded.
 */
final class HistoricAssetPromotion
{
    public function __construct(
        private readonly SermonPromotionAssets $assets,
        private readonly HistoricProcessingResultAssetTransfer $transfer,
        private readonly HistoricStagingGuard $staging,
    ) {}

    /**
     * Promote every sermon and song video this run owns.
     *
     * @return array{
     *     sermons: int,
     *     song_videos: int,
     *     held_section_candidates: int,
     *     assets_promoted: int,
     *     assets_already_promoted: int,
     *     promoted_bytes: int,
     *     reclaimed_bytes: int,
     *     staging_bytes_before_reclaim: int
     * }
     */
    public function promoteRun(MediaProcessingLog $log): array
    {
        $this->staging->assertLocalProcessingIsIsolated();

        $totals = [
            'sermons' => 0,
            'song_videos' => 0,
            'held_section_candidates' => 0,
            'assets_promoted' => 0,
            'assets_already_promoted' => 0,
            'promoted_bytes' => 0,
            'reclaimed_bytes' => 0,
            /**
             * The pass's peak working bytes, sampled.
             *
             * Taken here because this is the high-water moment for a run: its
             * durable output has been written and nothing has been reclaimed
             * yet, while every other run still in flight is also holding its
             * own working copies. A continuous gauge would need a sampler
             * outside the pipeline; the maximum of these samples is what the
             * canary reports, and it is honest about being a sample.
             */
            'staging_bytes_before_reclaim' => $this->stagingBytes(),
        ];

        if ($log->historic_import_operation_id === null) {
            return $totals;
        }

        /**
         * Read once for the whole run, not per asset. A re-cut replaces the
         * sermon video and any section candidates cut from the same source, and
         * those promote after it — so spending the authority on the first asset
         * would strip it from the rest of its own run.
         */
        $replacementAuthorised = $log->permitsPromotionVideoReplacement();

        foreach ($this->sermonsForRun($log) as $sermon) {
            $result = $this->promoteSermon($sermon, $log, $replacementAuthorised);

            $totals['sermons']++;
            $totals['assets_promoted'] += $result['assets_promoted'];
            $totals['assets_already_promoted'] += $result['assets_already_promoted'];
            $totals['promoted_bytes'] += $result['promoted_bytes'];
            $totals['reclaimed_bytes'] += $result['reclaimed_bytes'];
        }

        foreach ($this->songVideosForRun($log) as $songVideo) {
            $result = $this->promoteSongVideo($songVideo, $log, $replacementAuthorised);

            $totals['song_videos']++;
            $totals['assets_promoted'] += $result['assets_promoted'];
            $totals['assets_already_promoted'] += $result['assets_already_promoted'];
            $totals['promoted_bytes'] += $result['promoted_bytes'];
            $totals['reclaimed_bytes'] += $result['reclaimed_bytes'];
        }

        foreach ($this->heldSectionCandidatesForRun($log) as $section) {
            $result = $this->promoteHeldSectionCandidate($section, $log);

            $totals['held_section_candidates']++;
            $totals['assets_promoted'] += $result['assets_promoted'];
            $totals['assets_already_promoted'] += $result['assets_already_promoted'];
            $totals['promoted_bytes'] += $result['promoted_bytes'];
            $totals['reclaimed_bytes'] += $result['reclaimed_bytes'];
        }

        /**
         * Spent only once every asset in the run is verified in place, so a
         * promotion that fails part-way can still be retried with the authority
         * it needs.
         */
        if ($replacementAuthorised) {
            $log->clearReExtraction();
        }

        return $totals;
    }

    /**
     * Promote only the song videos for a named run.
     *
     * The repair command uses this narrow entry point so repairing a stranded
     * song row cannot accidentally re-run the sermon side of the historic
     * custody transition.
     *
     * @return array{
     *     sermons: int,
     *     song_videos: int,
     *     held_section_candidates: int,
     *     assets_promoted: int,
     *     assets_already_promoted: int,
     *     promoted_bytes: int,
     *     reclaimed_bytes: int,
     *     staging_bytes_before_reclaim: int
     * }
     */
    public function promoteSongVideos(MediaProcessingLog $log): array
    {
        $this->staging->assertLocalProcessingIsIsolated();

        $totals = [
            'sermons' => 0,
            'song_videos' => 0,
            'held_section_candidates' => 0,
            'assets_promoted' => 0,
            'assets_already_promoted' => 0,
            'promoted_bytes' => 0,
            'reclaimed_bytes' => 0,
            'staging_bytes_before_reclaim' => $this->stagingBytes(),
        ];

        if ($log->historic_import_operation_id === null) {
            return $totals;
        }

        foreach ($this->songVideosForRun($log) as $songVideo) {
            $result = $this->promoteSongVideo($songVideo, $log);

            $totals['song_videos']++;
            $totals['assets_promoted'] += $result['assets_promoted'];
            $totals['assets_already_promoted'] += $result['assets_already_promoted'];
            $totals['promoted_bytes'] += $result['promoted_bytes'];
            $totals['reclaimed_bytes'] += $result['reclaimed_bytes'];
        }

        foreach ($this->heldSectionCandidatesForRun($log) as $section) {
            $result = $this->promoteHeldSectionCandidate($section, $log);

            $totals['held_section_candidates']++;
            $totals['assets_promoted'] += $result['assets_promoted'];
            $totals['assets_already_promoted'] += $result['assets_already_promoted'];
            $totals['promoted_bytes'] += $result['promoted_bytes'];
            $totals['reclaimed_bytes'] += $result['reclaimed_bytes'];
        }

        return $totals;
    }

    /**
     * @return array{
     *     assets_promoted: int,
     *     assets_already_promoted: int,
     *     promoted_bytes: int,
     *     reclaimed_bytes: int
     * }
     */
    private function promoteSermon(
        Sermon $sermon,
        MediaProcessingLog $log,
        bool $replacementAuthorised = false,
    ): array {
        $quarantineName = $this->transfer->targetDiskName();
        $staging = Storage::disk($this->staging->stagingDisk());
        $quarantine = Storage::disk($quarantineName);

        /**
         * Which of this record's references still have a working copy.
         *
         * Asked per asset rather than per record on purpose. A record already
         * bound to quarantine can still acquire fresh staging output — a retry
         * that resumes at extraction writes new bytes under the same paths — so
         * treating `asset_disk` as a promoted flag would silently strand them.
         */
        $pending = [];
        $alreadyPromoted = 0;

        foreach ($this->assets->referencesForSermon($sermon) as $reference) {
            $path = $reference['path'];

            if ($staging->exists($path)) {
                $pending[] = [
                    'kind' => $reference['kind'],
                    'path' => $path,
                    'size' => $staging->size($path),
                    'roles' => [$path],
                ];

                continue;
            }

            if ($quarantine->exists($path)) {
                $alreadyPromoted++;

                continue;
            }

            throw new RuntimeException(
                "Sermon {$sermon->getKey()} references {$reference['kind']} asset {$path}, which is on neither staging nor quarantine."
            );
        }

        if ($pending === []) {
            $this->bindToQuarantine($sermon, $log, $quarantineName);

            return [
                'assets_promoted' => 0,
                'assets_already_promoted' => $alreadyPromoted,
                'promoted_bytes' => 0,
                'reclaimed_bytes' => 0,
            ];
        }

        /**
         * Each asset is its own transfer role, keyed by its path. The role map
         * exists so one file can reach several logical destinations; here the
         * destination *is* the source path on the other disk, and a path is the
         * only identifier guaranteed unique across a sermon's thumbnail
         * candidates, which share their `kind`.
         *
         * A destination that already holds different bytes fails here rather
         * than being overwritten. That is a genuine conflict — the same path
         * reprocessed into different output — and belongs in front of an
         * operator, not under a silent overwrite.
         *
         * The one exception is an operator's deliberate re-cut, which is not
         * silent: `sermons:re-extract` asked for exactly this replacement and
         * {@see MediaProcessingLog::authoriseVideoReplacementOnPromotion()}
         * carries that request here. Without it a re-cut fails permanently with
         * its correct new video stranded in staging.
         */
        $destinations = [];

        foreach ($pending as $asset) {
            $destinations[$asset['path']] = $asset['path'];
        }

        if ($replacementAuthorised && $log->isCorpusRerunExtraction()) {
            // Fixed-path metadata is regenerated by the re-cut. Its media has its own generation.
            $media = array_values(array_filter($pending, static fn (array $asset): bool => in_array($asset['kind'], ['video', 'audio'], true)));
            $metadata = array_values(array_filter($pending, static fn (array $asset): bool => ! in_array($asset['kind'], ['video', 'audio'], true)));
            $this->transfer->copyPipelineAssetsToDestinations($media, $destinations);
            $this->transfer->copyPipelineAssetsToDestinations($metadata, $destinations, true);
        } else {
            $this->transfer->copyPipelineAssetsToDestinations($pending, $destinations, $replacementAuthorised);
        }

        $this->bindToQuarantine($sermon, $log, $quarantineName);

        /**
         * Verified again after the binding commits. The first verification proved
         * the copy landed; this one proves the record now points at bytes that
         * are still there, which is the condition for removing the working copy.
         */
        $this->transfer->verifyPipelineDestinations($pending, $destinations);

        return [
            'assets_promoted' => count($pending),
            'assets_already_promoted' => $alreadyPromoted,
            'promoted_bytes' => array_sum(array_column($pending, 'size')),
            'reclaimed_bytes' => $this->removeWorkingCopies($staging, $pending),
        ];
    }

    /**
     * @return array{
     *     assets_promoted: int,
     *     assets_already_promoted: int,
     *     promoted_bytes: int,
     *     reclaimed_bytes: int
     * }
     */
    private function promoteSongVideo(
        SongVideo $songVideo,
        MediaProcessingLog $log,
        bool $replacementAuthorised = false,
    ): array {
        $path = trim($songVideo->video_file_path);

        if ($path === '') {
            throw new RuntimeException("Song video {$songVideo->getKey()} has no asset path.");
        }

        $quarantineName = $this->transfer->targetDiskName();
        $staging = Storage::disk($this->staging->stagingDisk());
        $quarantine = Storage::disk($quarantineName);
        $pending = [];
        $alreadyPromoted = 0;
        $this->assertSongVideoCanBePromoted($songVideo, $log, $quarantineName);

        if ($staging->exists($path)) {
            $pending[] = [
                'kind' => 'song_video',
                'path' => $path,
                'size' => $staging->size($path),
                'roles' => [$path],
            ];
        } elseif ($quarantine->exists($path)) {
            if (
                $songVideo->publication_state !== SermonPublicationState::Quarantined
                || $songVideo->asset_disk !== $quarantineName
                || $songVideo->historic_import_operation_id !== $log->historic_import_operation_id
            ) {
                throw new RuntimeException(
                    "Song video {$songVideo->getKey()} has quarantine bytes without a verified staging source."
                );
            }

            $alreadyPromoted++;
        } else {
            throw new RuntimeException(
                "Song video {$songVideo->getKey()} references asset {$path}, which is on neither staging nor quarantine."
            );
        }

        $destinations = [$path => $path];

        if ($pending !== []) {
            $this->transfer->copyPipelineAssetsToDestinations(
                $pending,
                $destinations,
                ! $log->isCorpusRerunExtraction() && ($replacementAuthorised
                    || ($quarantine->exists($path) && $this->republicationAuthorisesReplacement($songVideo, $staging, $path))),
            );
        }

        $relocation = $this->sectionOutputRelocation($log, (int) $songVideo->service_section_id, $quarantineName, $path);
        $this->bindSongVideoToQuarantine($songVideo, $log, $quarantineName);
        app(RecordedVideoOutput::class)->commitRelocation($relocation);

        if ($pending !== []) {
            $this->transfer->verifyPipelineDestinations($pending, $destinations);
        }

        $reclaimed = $this->removeWorkingCopies($staging, $pending);
        $this->spendRepublicationAuthority($songVideo);

        return [
            'assets_promoted' => count($pending),
            'assets_already_promoted' => $alreadyPromoted,
            'promoted_bytes' => array_sum(array_column($pending, 'size')),
            'reclaimed_bytes' => $reclaimed,
        ];
    }

    /**
     * Whether the song's section authorises replacing its quarantine copy with exactly the bytes
     * now on staging.
     *
     * {@see SongPublicationHandler::publish()} records this when it republishes a re-cut over the
     * section's own song file, naming the bytes it published. It is the per-section counterpart
     * of the run-wide sermon re-extraction authority, which a clips-only `sections:recut` never
     * carries (run 1306). Any other bytes at the path stay the conflict this guard refuses.
     */
    private function republicationAuthorisesReplacement(
        SongVideo $songVideo,
        FilesystemAdapter $staging,
        string $path,
    ): bool {
        $authority = $this->republicationAuthority($songVideo);

        if (! is_array($authority)
            || ($authority['path'] ?? null) !== $path
            || ! is_int($authority['size'] ?? null)
            || ! is_string($authority['sha256'] ?? null)
            || $staging->size($path) !== $authority['size']) {
            return false;
        }

        $stream = $staging->readStream($path);

        if (! is_resource($stream)) {
            return false;
        }

        try {
            $context = hash_init('sha256');
            hash_update_stream($context, $stream);

            return hash_equals($authority['sha256'], hash_final($context));
        } finally {
            fclose($stream);
        }
    }

    /** @return array<string, mixed>|null */
    private function republicationAuthority(SongVideo $songVideo): ?array
    {
        $section = ServiceSection::query()->find($songVideo->service_section_id);
        $authority = $section?->metadata?->raw['song_video_extraction'][SongPublicationHandler::PROMOTION_REPLACEMENT] ?? null;

        return is_array($authority) ? $authority : null;
    }

    /**
     * One republication, one replacement: the authority goes once the song's bytes are verified
     * in quarantine, so later bytes at the same path meet the create-only guard again.
     */
    private function spendRepublicationAuthority(SongVideo $songVideo): void
    {
        if ($this->republicationAuthority($songVideo) === null) {
            return;
        }

        DB::transaction(function () use ($songVideo): void {
            $section = ServiceSection::query()->whereKey($songVideo->service_section_id)->lockForUpdate()->first();
            $metadata = $section?->metadata?->toArray() ?? [];

            if (! $section instanceof ServiceSection || ! is_array($metadata['song_video_extraction'] ?? null)) {
                return;
            }

            unset($metadata['song_video_extraction'][SongPublicationHandler::PROMOTION_REPLACEMENT]);
            $section->metadata = ServiceSectionMetadata::fromArray($metadata);
            $section->save();
        });
    }

    private function assertSongVideoCanBePromoted(
        SongVideo $songVideo,
        MediaProcessingLog $log,
        string $quarantine,
    ): void {
        $staging = $this->staging->stagingDisk();

        if ($songVideo->historic_import_operation_id !== null
            && $songVideo->historic_import_operation_id !== $log->historic_import_operation_id) {
            throw new RuntimeException(
                "Song video {$songVideo->getKey()} is already owned by a different historic operation."
            );
        }

        if ($songVideo->asset_disk !== null && ! in_array($songVideo->asset_disk, [$staging, $quarantine], true)) {
            throw new RuntimeException(
                "Song video {$songVideo->getKey()} is already owned by disk {$songVideo->asset_disk}."
            );
        }

        if ($songVideo->publication_state === SermonPublicationState::Published
            && $songVideo->asset_disk !== null) {
            throw new RuntimeException(
                "Song video {$songVideo->getKey()} is published with an existing disk owner; refusing inconsistent custody."
            );
        }
    }

    /**
     * Bind the record to its promoted bytes and to the operation that produced
     * them, in one locked write.
     *
     * Sermons created by the current direct lane are already quarantined before
     * this job runs. The conditional state update remains for pre-M10 rows that
     * inherited the published default while their assets sat on staging.
     */
    private function bindToQuarantine(Sermon $sermon, MediaProcessingLog $log, string $quarantine): void
    {
        $videoPath = $sermon->video_file_path;
        $outputs = app(RecordedVideoOutput::class);
        $relocation = null;
        if (is_string($videoPath) && $videoPath !== '') {
            $key = $outputs->keyForSermonVideo($log, $sermon, $videoPath);
            $section = $key === 'sermon' ? null : $sermon->publishedServiceSection;
            // A talk cut again since it published records its new candidate, not the published file.
            $recordsNewerCandidate = $section !== null
                && $section->extracted_video_path !== $videoPath
                && $outputs->names($log, (string) $key, (string) $section->extracted_video_path);
            if ($key !== null && ! $recordsNewerCandidate) {
                $relocation = $outputs->prepareRelocation($log, $key, $this->staging->stagingDisk(), $quarantine, $videoPath);
            }
        }

        DB::transaction(function () use ($sermon, $log, $quarantine, $videoPath, $outputs, $relocation): void {
            $locked = Sermon::query()->whereKey($sermon->getKey())->lockForUpdate()->first();

            if (! $locked instanceof Sermon) {
                throw new RuntimeException("Sermon {$sermon->getKey()} disappeared while being promoted.");
            }

            if ($locked->video_file_path !== $videoPath) {
                throw new RuntimeException('Historic sermon video path changed before promotion binding.');
            }
            $outputs->commitRelocation($relocation);
            $this->moveTalkSectionWithItsSermon($locked, $quarantine);

            $updates = [
                'asset_disk' => $quarantine,
                'historic_import_operation_id' => $log->historic_import_operation_id,
            ];

            if ($locked->publication_state !== SermonPublicationState::Quarantined) {
                $updates['publication_state'] = SermonPublicationState::Quarantined;
            }

            if (
                $locked->publication_state === SermonPublicationState::Quarantined
                && $locked->asset_disk === $updates['asset_disk']
                && $locked->historic_import_operation_id === $updates['historic_import_operation_id']
            ) {
                return;
            }

            $locked->forceFill($updates)->save();
        });

        $sermon->refresh();
    }

    /**
     * A published talk's section names the same files as its sermon, so it changes disk with them.
     * A section holding a newer cut names other files and keeps its own disk.
     */
    private function moveTalkSectionWithItsSermon(Sermon $sermon, string $quarantine): void
    {
        $section = ServiceSection::query()->where('published_sermon_id', $sermon->getKey())->lockForUpdate()->first();

        if ($section instanceof ServiceSection
            && $section->asset_disk === $this->staging->stagingDisk()
            && $section->extracted_audio_path === $sermon->audio_file_path
            && $section->extracted_video_path === $sermon->video_file_path) {
            $section->forceFill(['asset_disk' => $quarantine])->save();
        }
    }

    /**
     * Whether a published talk was cut again since it published: its section names a candidate that
     * is not the sermon's file. Talks record no published candidate id, as songs do.
     */
    /**
     * A prepared talk still waiting on a detail (its speaker or type) never enters approval, but its
     * candidate is the file that publishes once the detail is settled (961 §827, 2026-12-06).
     */
    private function isTalkHeldBackFromApproval(ServiceSection $section): bool
    {
        $path = $section->extracted_video_path ?? $section->extracted_audio_path;

        return $section->publication_status === ServiceSectionPublicationStatus::NotApplicable
            && $section->section_type === ServiceSectionType::ShortTalk
            && is_string($path)
            && str_starts_with($path, 'section-publications/');
    }

    private function holdsNewerTalkCandidate(ServiceSection $section): bool
    {
        $sermon = $section->published_sermon_id === null ? null : Sermon::query()->find($section->published_sermon_id);
        $path = $section->extracted_video_path ?? $section->extracted_audio_path;

        return $sermon instanceof Sermon
            && is_string($path)
            && str_starts_with($path, 'section-publications/')
            && ! in_array($path, [$sermon->video_file_path, $sermon->audio_file_path], true);
    }

    /**
     * Delete only the exact paths just verified at their destination, and only
     * from the staging disk.
     *
     * There is no path-pattern sweep here on purpose: the set deleted is the set
     * proven present in quarantine moments earlier, so cleanup cannot reach a
     * source-drive file, a quarantine asset or a public one.
     *
     * @param  list<array{kind: string, path: string, size: int, roles: list<string>}>  $promoted
     */
    /**
     * Candidates a reviewer must still decide on, whose bytes are nonetheless
     * durable output of this run.
     *
     * A held candidate has no `SongVideo` row -- that row is created at
     * publication -- so enumerating song videos alone leaves these assets on the
     * working volume with nothing recording where they live. They are not
     * publishable, but they are not scratch either: the reviewer needs them, and
     * until they are promoted they can be neither attributed during a custody
     * census nor reclaimed. Promotion moves the bytes and records the disk; it
     * never touches `publication_status`, so the approval gate is untouched.
     *
     * @return Collection<int, ServiceSection>
     */
    private function heldSectionCandidatesForRun(MediaProcessingLog $log): Collection
    {
        return ServiceSection::query()
            ->where('media_processing_log_id', $log->id)
            ->whereIn('publication_status', [
                ServiceSectionPublicationStatus::PendingApproval->value,
                ServiceSectionPublicationStatus::Published->value,
                ServiceSectionPublicationStatus::NotApplicable->value,
            ])
            ->where(function (Builder $query): void {
                $query->whereNotNull('extracted_video_path')
                    ->orWhereNotNull('extracted_audio_path');
            })
            ->orderBy('id')
            ->get()
            // A published section is here only for a replacement held for review: its published song
            // promotes through its own record.
            ->filter(fn (ServiceSection $section): bool => $section->publication_status === ServiceSectionPublicationStatus::PendingApproval
                || $this->isTalkHeldBackFromApproval($section)
                || PublicationCandidate::isUnpublishedReplacement($section)
                || $this->holdsNewerTalkCandidate($section))
            ->values();
    }

    /**
     * @return array{
     *     assets_promoted: int,
     *     assets_already_promoted: int,
     *     promoted_bytes: int,
     *     reclaimed_bytes: int
     * }
     */
    private function promoteHeldSectionCandidate(
        ServiceSection $section,
        MediaProcessingLog $log,
    ): array {
        $quarantineName = $this->transfer->targetDiskName();
        $staging = Storage::disk($this->staging->stagingDisk());
        $quarantine = Storage::disk($quarantineName);
        $stagingName = $this->staging->stagingDisk();

        if (filled($section->asset_disk)
            && ! in_array($section->asset_disk, [$stagingName, $quarantineName], true)) {
            throw new RuntimeException(
                "Service section {$section->getKey()} candidate media is already owned by disk {$section->asset_disk}."
            );
        }

        $pending = [];
        $destinations = [];
        $alreadyPromoted = 0;

        foreach ([$section->extracted_video_path, $section->extracted_audio_path] as $path) {
            if (! is_string($path) || trim($path) === '') {
                continue;
            }

            $path = trim($path);

            if ($staging->exists($path)) {
                $pending[] = [
                    'kind' => 'section_candidate',
                    'path' => $path,
                    'size' => $staging->size($path),
                    'roles' => [$path],
                ];
                $destinations[$path] = $path;

                continue;
            }

            if ($quarantine->exists($path)) {
                if ($section->asset_disk !== $quarantineName) {
                    throw new RuntimeException(
                        "Service section {$section->getKey()} has quarantine bytes without a verified staging source."
                    );
                }

                $alreadyPromoted++;

                continue;
            }

            throw new RuntimeException(
                "Service section {$section->getKey()} references candidate asset {$path}, which is on neither staging nor quarantine."
            );
        }

        /**
         * Corpus re-cuts get a fresh generation path, preserving the prior quarantined candidate
         * and refusing conflicting bytes even if promotion is retried. Ordinary review re-cuts
         * retain the section's stable candidate path and their existing replacement authority.
         */
        if ($pending !== []) {
            $this->transfer->copyPipelineAssetsToDestinations($pending, $destinations, ! $log->isCorpusRerunExtraction());
        }

        $relocation = $this->sectionOutputRelocation($log, $section->id, $quarantineName, (string) $section->extracted_video_path);
        $this->bindSectionCandidateToQuarantine($section, $quarantineName, $stagingName);
        app(RecordedVideoOutput::class)->commitRelocation($relocation);

        if ($pending !== []) {
            $this->transfer->verifyPipelineDestinations($pending, $destinations);
        }

        return [
            'assets_promoted' => count($pending),
            'assets_already_promoted' => $alreadyPromoted,
            'promoted_bytes' => array_sum(array_column($pending, 'size')),
            'reclaimed_bytes' => $this->removeWorkingCopies($staging, $pending),
        ];
    }

    /**
     * Move a section's recorded video identity with the file it describes. A record naming some
     * other file belongs to another cut and stays as it is.
     *
     * @return array{run_id: int, key: string, output: array<string, mixed>, target_disk: string, target_path: string}|null
     */
    private function sectionOutputRelocation(MediaProcessingLog $log, int $sectionId, string $quarantine, string $path): ?array
    {
        $outputs = app(RecordedVideoOutput::class);
        $key = 'section_'.$sectionId;

        if ($path === '' || ! $outputs->names($log, $key, $path)) {
            return null;
        }

        return $outputs->prepareRelocation($log, $key, $this->staging->stagingDisk(), $quarantine, $path);
    }

    /**
     * Record the disk now holding the candidate media.
     *
     * Only `asset_disk` moves. `publication_status` stays `PendingApproval`
     * because promotion is a custody transition, not a review decision.
     */
    private function bindSectionCandidateToQuarantine(
        ServiceSection $section,
        string $quarantine,
        string $staging,
    ): void {
        DB::transaction(function () use ($section, $quarantine, $staging): void {
            $locked = ServiceSection::query()->whereKey($section->getKey())->lockForUpdate()->first();

            if (! $locked instanceof ServiceSection) {
                throw new RuntimeException("Service section {$section->getKey()} disappeared while being promoted.");
            }

            if (filled($locked->asset_disk) && ! in_array($locked->asset_disk, [$staging, $quarantine], true)) {
                throw new RuntimeException(
                    "Service section {$locked->getKey()} candidate media is already owned by disk {$locked->asset_disk}."
                );
            }

            if ($locked->asset_disk === $quarantine) {
                return;
            }

            $locked->forceFill(['asset_disk' => $quarantine])->save();
        });

        $section->refresh();
    }

    /**
     * Delete only the exact paths just verified at their destination, and only
     * from the staging disk.
     *
     * There is no path-pattern sweep here on purpose: the set deleted is the set
     * proven present in quarantine moments earlier, so cleanup cannot reach a
     * source-drive file, a quarantine asset or a public one.
     *
     * @param  list<array{kind: string, path: string, size: int, roles: list<string>}>  $promoted
     */
    private function removeWorkingCopies(FilesystemAdapter $staging, array $promoted): int
    {
        $reclaimed = 0;

        foreach ($promoted as $asset) {
            if (! $staging->exists($asset['path'])) {
                continue;
            }

            if (! $staging->delete($asset['path'])) {
                throw new RuntimeException("Promoted historic asset {$asset['path']} could not be removed from staging.");
            }

            $reclaimed += $asset['size'];
        }

        return $reclaimed;
    }

    /**
     * Total bytes currently held on the working staging disk.
     *
     * A metadata-only walk: sizes come from the filesystem's own records, so no
     * asset content is read.
     */
    private function stagingBytes(): int
    {
        $staging = Storage::disk($this->staging->stagingDisk());
        $bytes = 0;

        foreach ($staging->allFiles() as $path) {
            $bytes += $staging->size($path);
        }

        return $bytes;
    }

    /**
     * @return Collection<int, Sermon>
     */
    private function sermonsForRun(MediaProcessingLog $log): Collection
    {
        return Sermon::query()
            ->where(function ($query) use ($log): void {
                $query->where('livestream_processing_id', $log->processing_id);

                if ($log->sermon_id !== null) {
                    $query->orWhere('id', $log->sermon_id);
                }
            })
            ->orderBy('id')
            ->get();
    }

    /**
     * @return Collection<int, SongVideo>
     */
    private function songVideosForRun(MediaProcessingLog $log): Collection
    {
        return SongVideo::query()
            ->whereHas('serviceSection', function (Builder $query) use ($log): void {
                $query->where('media_processing_log_id', $log->id);
            })
            ->orderBy('id')
            ->get();
    }

    private function bindSongVideoToQuarantine(
        SongVideo $songVideo,
        MediaProcessingLog $log,
        string $quarantine,
    ): void {
        $staging = $this->staging->stagingDisk();

        DB::transaction(function () use ($songVideo, $log, $quarantine, $staging): void {
            $locked = SongVideo::query()->whereKey($songVideo->getKey())->lockForUpdate()->first();

            if (! $locked instanceof SongVideo) {
                throw new RuntimeException("Song video {$songVideo->getKey()} disappeared while being promoted.");
            }

            if ($locked->historic_import_operation_id !== null
                && $locked->historic_import_operation_id !== $log->historic_import_operation_id) {
                throw new RuntimeException("Song video {$locked->getKey()} is already owned by a different historic operation.");
            }

            if ($locked->asset_disk !== null && ! in_array($locked->asset_disk, [$staging, $quarantine], true)) {
                throw new RuntimeException(
                    "Song video {$locked->getKey()} is already owned by disk {$locked->asset_disk}."
                );
            }

            $updates = [
                'publication_state' => SermonPublicationState::Quarantined,
                'asset_disk' => $quarantine,
                'historic_import_operation_id' => $log->historic_import_operation_id,
            ];

            $locked->forceFill($updates)->save();

            $section = ServiceSection::query()->whereKey($locked->service_section_id)->lockForUpdate()->first();

            // A section's own newer cut owns its media; the song keeps its own record.
            if ($section instanceof ServiceSection && ! PublicationCandidate::holdsCutOtherThan($section, (string) $locked->video_file_path)) {
                if (filled($section->asset_disk) && ! in_array($section->asset_disk, [$staging, $quarantine], true)) {
                    throw new RuntimeException("Service section {$section->getKey()} is already owned by disk {$section->asset_disk}.");
                }

                // The clip's one file is the section's video, or for a service recorded as sound, its MP3.
                $clipColumn = $section->outputMediaKind() === MediaOutputKind::Audio ? 'extracted_audio_path' : 'extracted_video_path';
                $section->forceFill(['asset_disk' => $quarantine, $clipColumn => $locked->video_file_path])->save();
            }
        });

        $songVideo->refresh();
    }
}
