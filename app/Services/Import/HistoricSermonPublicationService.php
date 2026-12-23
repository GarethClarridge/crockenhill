<?php

declare(strict_types=1);

namespace App\Services\Import;

use App\Contracts\HistoricReleaseObjectStore;
use App\Data\HistoricReleaseObject;
use App\Enums\MediaOutputKind;
use App\Enums\SermonPublicationState;
use App\Models\HistoricImportOperation;
use App\Models\HistoricImportReleaseAsset;
use App\Models\HistoricImportReleaseAttempt;
use App\Models\Sermon;
use App\Models\SongUsageReport;
use App\Models\SongVideo;
use App\Services\Media\RecordedVideoOutput;
use App\Services\Public\SitemapService;
use App\Support\CanonicalJson;
use App\Support\Path;
use Illuminate\Database\QueryException;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Publish an authorised batch of quarantined historic records.
 *
 * HIR7 rebuilt this around a durable owner. The previous implementation decided
 * ownership of a final public path with `exists()` followed by `writeStream()`,
 * kept the paths it wrote in a process-local list, and deleted every path in
 * that list on any later failure. Neither half re-checked that the attempt still
 * exclusively owned the object, so two attempts could both observe the path as
 * absent, both write it, and the loser's compensation could delete the winner's
 * published asset.
 *
 * Three things changed.
 *
 * **A claim exists before any byte moves.** Destination ownership is a row with
 * a globally unique identity, taken in a short transaction that commits before a
 * source stream is opened. A second attempt for the same batch resolves the
 * attempt that already exists; a second attempt for someone else's destination
 * is refused by the database.
 *
 * **Writes go through a conditional create.** {@see HistoricReleaseObjectStore}
 * creates only if the destination is absent and reports honestly when it did
 * not. A pre-existing object with identical bytes is recorded as
 * `preexisting_verified` and is never cleanup-owned; different bytes fail
 * without overwriting.
 *
 * **Compensation never deletes by path.** HIR-D1 measured that Spaces has no
 * bucket versioning and silently ignores `IfMatch` on `DeleteObject`, so there
 * is no operation that deletes only what this attempt created. Objects this
 * attempt created and could not publish are therefore retained, recorded
 * `orphaned`, and reconciled by a human. Never trade a possible orphan for
 * deletion of a winner.
 *
 * Delete alongside the release ledger once the accepted public release and
 * rollback observation window have closed (G9/WP10).
 */
class HistoricSermonPublicationService
{
    /**
     * Which release implementation an exercise ran against.
     *
     * HIR5's object-recovery evidence names this, because evidence that a
     * destination race is survivable proves nothing if it was gathered against
     * the implementation whose compensation deleted by path. It is the declared
     * half of that check; the observed half is the ledger, which only this
     * implementation writes.
     */
    public const string ReleaseImplementation = 'hir7-claim-ledger-conditional-create-v1';

    /**
     * How long a claim owns its batch. Long enough that a real release cannot
     * outlive it, short enough that a dead attempt is recoverable the same day.
     */
    private const LeaseSeconds = 21_600;

    public function __construct(
        private readonly HistoricImportJournal $journal,
        private readonly HistoricReleaseObjectStore $objects,
        private readonly HistoricReleaseDestinationGuard $destinations,
        private readonly HistoricReleaseReviewHolds $reviewHolds,
        private readonly RetiredRunReplacement $replacements,
        private readonly HistoricSermonRedirects $redirects,
        private readonly SitemapService $sitemap,
    ) {}

    public function release(HistoricImportOperation $operation, Sermon $sermon): Sermon
    {
        return $this->releaseRecords($operation, [$sermon->id], [], [])['sermons'][0];
    }

    /**
     * Release an exact, enumerated batch of quarantined historic records.
     *
     * Song videos travel with the sermons deliberately. Their recorded disk is
     * the source of truth for both release and URL resolution; legacy rows with
     * no disk fall back to the historic quarantine disk. A row whose state flips
     * without its bytes moving would otherwise advertise a public URL for a
     * file that only exists on private storage.
     *
     * Date-only song usage reports travel with them too, but they own no bytes: the hymn lane
     * writes database evidence only, so releasing one is a state flip with no destination to
     * claim and nothing to stream.
     *
     * @param  list<int>  $sermonIds
     * @param  list<int>  $songVideoIds
     * @param  list<int>  $songUsageReportIds
     * @param  array<string, mixed>|null  $authorisation  the verified signed release authority
     * @return array{sermons: list<Sermon>, song_videos: list<SongVideo>, song_usage_reports: list<SongUsageReport>}
     */
    public function releaseRecords(
        HistoricImportOperation $operation,
        array $sermonIds,
        array $songVideoIds,
        array $songUsageReportIds = [],
        ?array $authorisation = null,
    ): array {
        $targetDiskName = (string) config('media-processing.storage.sermon_disk');
        $quarantineDiskName = (string) config('media-processing.storage.historic_quarantine_disk');
        $sermons = $this->operationSermons($operation, $sermonIds);
        $songVideos = $this->operationSongVideos($operation, $songVideoIds);
        $songUsageReports = $this->operationSongUsageReports($operation, $songUsageReportIds);
        $this->assertSignedClipMedia($songVideos, $authorisation);
        $batchKey = is_array($authorisation) && is_string($authorisation['batch_key'] ?? null) ? $authorisation['batch_key'] : '';
        /** @var list<array{from_sermon_id: int, to_sermon_id: int}> $redirects */
        $redirects = is_array($authorisation) && is_array($authorisation['sermon_redirects'] ?? null) ? $authorisation['sermon_redirects'] : [];
        $this->redirects->assertApplicable($operation, $batchKey, $redirects, $sermons);

        /**
         * Plan §4.2.1, asked once and up front. The object store refuses the
         * same write as its last line, but asking here means a refused release
         * leaves no claims behind to reconcile. The sitemap is asked for the same
         * reason: it is written after the commit, where a refusal reports a
         * failed release whose sermons are already public (IR9).
         */
        $this->destinations->assertWritable($targetDiskName);
        $this->sitemap->assertWritable();

        /**
         * Claim, then work. The transaction closes before the first stream is
         * opened, so no database transaction is ever held across object I/O.
         *
         * The claim comes before the quarantine check because a retry of a
         * completed batch has to be an exact no-op, and by then its records are
         * published rather than quarantined. The attempt is what says which of
         * those two situations this is.
         */
        $attempt = $this->claim(
            $operation,
            $authorisation,
            $this->memberSermonIds($sermonIds),
            $songVideos,
            $songUsageReports,
            $targetDiskName,
        );

        if ($attempt->state === HistoricImportReleaseAttempt::StateCompleted) {
            $released = $this->replacements->replace(
                $operation,
                $this->alreadyReleased($attempt, $sermons, $songVideos, $songUsageReports),
            );
            $this->redirects->apply($operation, $batchKey, $redirects);
            $this->sitemap->generate();

            return $released;
        }

        $this->assertQuarantined($sermons, $songVideos, $songUsageReports);
        $this->assertNotHeldForReview($sermons, $songVideos);
        $sermonPaths = [];

        foreach ($sermons as $sermon) {
            $this->assertDistinctDisks((string) $sermon->asset_disk, $targetDiskName);
            $sermonPaths[$sermon->id] = $this->assetPaths($sermon);
        }

        foreach ($songVideos as $songVideo) {
            $sourceDiskName = $this->songVideoDisk($songVideo, $quarantineDiskName);

            if ($sourceDiskName !== $quarantineDiskName) {
                throw new RuntimeException(
                    "Historic song video {$songVideo->id} is not bound to the private quarantine disk."
                );
            }

            $this->assertDistinctDisks($sourceDiskName, $targetDiskName);
        }

        $this->claimDestinationsOnce(
            $attempt,
            $sermons,
            $songVideos,
            $sermonPaths,
            $quarantineDiskName,
            $targetDiskName,
        );

        try {
            $this->publishObjects($attempt);
            $relocations = [];
            foreach ($sermons as $sermon) {
                if (! is_string($sermon->video_file_path) || $sermon->video_file_path === '') {
                    continue;
                }
                $section = $sermon->publishedServiceSection;
                $run = $section->processingLog ?? $sermon->livestreamProcessing ?? $sermon->latestProcessingLog;
                if ($run === null) {
                    continue;
                }
                $key = app(RecordedVideoOutput::class)->keyForSermonVideo($run, $sermon, $sermon->video_file_path);
                if ($key === null) {
                    continue;
                }
                $relocations[$sermon->id] = app(RecordedVideoOutput::class)->prepareRelocation(
                    $run, $key, (string) $sermon->asset_disk, $targetDiskName, $sermon->video_file_path,
                );
            }

            $released = DB::transaction(fn (): array => $this->commit(
                $operation,
                $attempt,
                $sermons,
                $songVideos,
                $songUsageReports,
                $sermonPaths,
                $quarantineDiskName,
                $targetDiskName,
                $relocations,
            ));
        } catch (Throwable $exception) {
            $this->compensate($attempt, $exception);

            throw $exception;
        }

        $released = $this->replacements->replace($operation, $released);
        // After the commit, as the fold is: a failure leaves the survivor published beside the
        // absorbed sermon, and the batch's retry applies what is left.
        $this->redirects->apply($operation, $batchKey, $redirects);
        // The served sitemap is a file refreshed daily; crawlers are given the release now (review finding 11).
        $this->sitemap->generate();

        return $released;
    }

    /**
     * What each clip is decides the player a page shows, so it must be signed. A version 1
     * authorisation (and a direct release) signs no kind and may release video clips only.
     *
     * @param  list<SongVideo>  $songVideos
     * @param  array<string, mixed>|null  $authorisation
     */
    private function assertSignedClipMedia(array $songVideos, ?array $authorisation): void
    {
        $signed = is_array($authorisation) && is_array($authorisation['song_video_media'] ?? null)
            ? collect($authorisation['song_video_media'])->keyBy('id')
            : null;

        foreach ($songVideos as $songVideo) {
            if ($signed === null) {
                if ($songVideo->media_kind !== MediaOutputKind::Video) {
                    throw new RuntimeException("Song clip {$songVideo->id} is {$songVideo->media_kind->value}, which this authorisation does not sign.");
                }

                continue;
            }

            $entry = $signed->get($songVideo->id);

            if (! is_array($entry)
                || $entry['media_kind'] !== $songVideo->media_kind->value
                || $entry['mime_type'] !== $songVideo->mime_type) {
                throw new RuntimeException("Song clip {$songVideo->id} is not the kind and MIME its authorisation signs.");
            }
        }
    }

    /**
     * The batch's sermons as named, which is what its attempt is bound to. Until a cut can be
     * folded into the sermon it replaces ({@see RetiredRunReplacement}) the loaded records were
     * exactly these ids in this order; after a fold the named cut no longer exists, and a retry
     * must still find the attempt that completed it.
     *
     * @param  list<int>  $sermonIds
     * @return list<int>
     */
    private function memberSermonIds(array $sermonIds): array
    {
        $ids = array_values(array_unique(array_map('intval', $sermonIds)));
        sort($ids);

        return $ids;
    }

    /**
     * The review holds that would refuse this batch, without releasing anything.
     *
     * The dry run exists so an operator learns a batch is unreleasable *before*
     * signing it, rather than by watching a live release throw. Membership is
     * resolved through the same accessors the release uses, so a dry run that
     * reports no holds is a statement about the exact records the release would
     * name and not about the ids as written.
     *
     * @param  list<int>  $sermonIds
     * @param  list<int>  $songVideoIds
     * @return list<string>
     */
    public function reviewHoldsFor(
        HistoricImportOperation $operation,
        array $sermonIds,
        array $songVideoIds,
    ): array {
        return $this->reviewHolds->assess(
            $this->operationSermons($operation, $sermonIds),
            $this->operationSongVideos($operation, $songVideoIds),
        );
    }

    /**
     * Take, or resolve, the one owner of this exact signed batch.
     *
     * A completed attempt is returned as-is so a retry is an exact no-op. A live
     * claim is refused rather than joined. An expired claim is taken over
     * through this same path, which is the explicit reconciliation the plan
     * asks for: the assets it already owns keep their recorded state, so an
     * object the dead attempt created is not written twice.
     *
     * @param  array<string, mixed>|null  $authorisation
     * @param  list<int>  $sermonIds
     * @param  list<SongVideo>  $songVideos
     * @param  list<SongUsageReport>  $songUsageReports
     */
    private function claim(
        HistoricImportOperation $operation,
        ?array $authorisation,
        array $sermonIds,
        array $songVideos,
        array $songUsageReports,
        string $targetDiskName,
    ): HistoricImportReleaseAttempt {
        // A version 1 authorisation is hashed as it was signed, without the empty version 2 fields
        // authorize() adds, so an attempt claimed before version 2 existed still resumes.
        $hashed = is_array($authorisation) && ($authorisation['version'] ?? 1) === 1
            ? array_diff_key($authorisation, ['song_video_media' => true, 'sermon_redirects' => true])
            : $authorisation;
        $authorisationHash = CanonicalJson::hash(
            $hashed ?? ['unauthorised_direct_release' => true],
        );
        $membershipHash = CanonicalJson::hash([
            'sermon_ids' => $sermonIds,
            'song_video_ids' => array_map(static fn (SongVideo $video): int => $video->id, $songVideos),
            'song_usage_report_ids' => array_map(
                static fn (SongUsageReport $report): int => $report->id,
                $songUsageReports,
            ),
            'target_disk' => $targetDiskName,
        ]);

        return DB::transaction(function () use (
            $operation,
            $authorisation,
            $authorisationHash,
            $membershipHash,
        ): HistoricImportReleaseAttempt {
            $existing = HistoricImportReleaseAttempt::query()
                ->where('historic_import_operation_id', $operation->id)
                ->where('authorisation_hash', $authorisationHash)
                ->where('membership_hash', $membershipHash)
                ->lockForUpdate()
                ->first();

            if ($existing instanceof HistoricImportReleaseAttempt) {
                return $this->resumeAttempt($existing);
            }

            return HistoricImportReleaseAttempt::query()->create([
                'attempt_id' => (string) Str::uuid(),
                'historic_import_operation_id' => $operation->id,
                'authorisation_id' => is_array($authorisation) ? ($authorisation['authorisation_id'] ?? null) : null,
                'batch_key' => is_array($authorisation) ? ($authorisation['batch_key'] ?? null) : null,
                'authorisation_hash' => $authorisationHash,
                'membership_hash' => $membershipHash,
                'state' => HistoricImportReleaseAttempt::StateClaimed,
                'lease_token' => (string) Str::uuid(),
                'lease_expires_at' => now()->addSeconds(self::LeaseSeconds),
                'started_at' => now(),
            ]);
        });
    }

    /**
     * Claim every destination this batch needs, once.
     *
     * A resumed attempt already owns its claims, and re-taking them would fail
     * against its own global uniqueness. This runs in its own short transaction
     * so a partial claim never survives: either the attempt owns the whole batch
     * or it owns none of it.
     *
     * @param  list<Sermon>  $sermons
     * @param  list<SongVideo>  $songVideos
     * @param  array<int, list<string>>  $sermonPaths
     */
    private function claimDestinationsOnce(
        HistoricImportReleaseAttempt $attempt,
        array $sermons,
        array $songVideos,
        array $sermonPaths,
        string $quarantineDiskName,
        string $targetDiskName,
    ): void {
        if ($attempt->assets()->exists()) {
            return;
        }

        DB::transaction(fn () => $this->claimDestinations(
            $attempt,
            $sermons,
            $songVideos,
            $sermonPaths,
            $quarantineDiskName,
            $targetDiskName,
        ));
    }

    private function resumeAttempt(HistoricImportReleaseAttempt $attempt): HistoricImportReleaseAttempt
    {
        if ($attempt->state === HistoricImportReleaseAttempt::StateCompleted) {
            return $attempt;
        }

        if ($attempt->state === HistoricImportReleaseAttempt::StateOrphaned) {
            throw new RuntimeException(
                "Release attempt {$attempt->attempt_id} left objects it could not take back. Reconcile the orphaned "
                .'release assets before attempting this batch again.'
            );
        }

        if ($attempt->state === HistoricImportReleaseAttempt::StateClaimed
            && $attempt->lease_expires_at->isFuture()) {
            throw new RuntimeException(
                "Release attempt {$attempt->attempt_id} holds a live claim on this batch until "
                .$attempt->lease_expires_at->toIso8601String().'. A second releaser never takes an owned batch.'
            );
        }

        $attempt->forceFill([
            'state' => HistoricImportReleaseAttempt::StateClaimed,
            'lease_token' => (string) Str::uuid(),
            'lease_expires_at' => now()->addSeconds(self::LeaseSeconds),
            'failure_summary' => null,
            'failed_at' => null,
        ])->save();

        return $attempt;
    }

    /**
     * @param  list<Sermon>  $sermons
     * @param  list<SongVideo>  $songVideos
     * @param  array<int, list<string>>  $sermonPaths
     */
    private function claimDestinations(
        HistoricImportReleaseAttempt $attempt,
        array $sermons,
        array $songVideos,
        array $sermonPaths,
        string $quarantineDiskName,
        string $targetDiskName,
    ): void {
        $claims = [];

        foreach ($sermons as $sermon) {
            foreach ($sermonPaths[$sermon->id] as $path) {
                $claims[] = [
                    'record_type' => HistoricImportReleaseAsset::TypeSermon,
                    'record_id' => $sermon->id,
                    'source_disk' => (string) $sermon->asset_disk,
                    'path' => $path,
                ];
            }
        }

        foreach ($songVideos as $songVideo) {
            $claims[] = [
                'record_type' => HistoricImportReleaseAsset::TypeSongVideo,
                'record_id' => $songVideo->id,
                'source_disk' => $this->songVideoDisk($songVideo, $quarantineDiskName),
                'path' => (string) $songVideo->video_file_path,
            ];
        }

        /**
         * A stable order across sermon and song-video membership. Two attempts
         * whose batches overlap take their claims in the same sequence, so they
         * cannot deadlock holding half of each other's rows.
         */
        usort($claims, static fn (array $a, array $b): int => [$a['record_type'], $a['record_id'], $a['path']]
            <=> [$b['record_type'], $b['record_id'], $b['path']]);

        foreach ($claims as $claim) {
            $this->claimDestination(
                $attempt,
                $claim['record_type'],
                $claim['record_id'],
                $claim['source_disk'],
                $claim['path'],
                $targetDiskName,
            );
        }
    }

    private function claimDestination(
        HistoricImportReleaseAttempt $attempt,
        string $recordType,
        int $recordId,
        string $sourceDisk,
        string $path,
        string $targetDisk,
    ): void {
        if (Path::isUnsafe($path)) {
            throw new RuntimeException("Quarantined sermon asset is missing or unsafe: {$path}.");
        }

        $identity = HistoricImportReleaseAsset::identityFor($targetDisk, $path);

        try {
            HistoricImportReleaseAsset::query()->create([
                'historic_import_release_attempt_id' => $attempt->id,
                'record_type' => $recordType,
                'record_id' => $recordId,
                'source_disk' => $sourceDisk,
                'source_path' => $path,
                'destination_disk' => $targetDisk,
                'destination_path' => $path,
                'destination_identity' => $identity,
                'state' => HistoricImportReleaseAsset::StateClaimed,
            ]);
        } catch (QueryException $exception) {
            $owner = HistoricImportReleaseAsset::query()
                ->where('destination_identity', $identity)
                ->first();

            if (! $owner instanceof HistoricImportReleaseAsset) {
                throw $exception;
            }

            throw new RuntimeException(
                "Public destination {$targetDisk}:{$path} is already owned by release attempt "
                .($owner->attempt->attempt_id ?? 'unknown').'. One destination has one owner.',
                previous: $exception,
            );
        }
    }

    /**
     * Stream every claimed asset through the conditional create and verify it.
     *
     * Ordering matters and is the same as it was: hash the source, then look at
     * the destination, then open the source stream. A test that pins the race
     * to a particular read is pinning this sequence.
     */
    private function publishObjects(HistoricImportReleaseAttempt $attempt): void
    {
        $assets = $attempt->assets()->orderBy('id')->get();

        foreach ($assets as $asset) {
            if (in_array($asset->state, [
                HistoricImportReleaseAsset::StateCreatedVerified,
                HistoricImportReleaseAsset::StatePreexistingVerified,
                HistoricImportReleaseAsset::StatePublished,
            ], true)) {
                continue;
            }

            $this->publishObject($asset);
        }
    }

    private function publishObject(HistoricImportReleaseAsset $asset): void
    {
        $source = Storage::disk($asset->source_disk);

        if (! $source->exists($asset->source_path)) {
            throw new RuntimeException("Quarantined sermon asset is missing or unsafe: {$asset->source_path}.");
        }

        $sourceHash = $this->hash($source, $asset->source_path);
        $sourceSize = (int) $source->size($asset->source_path);

        $existing = $this->objects->inspect($asset->destination_disk, $asset->destination_path);

        if ($existing instanceof HistoricReleaseObject) {
            $this->recordPreexisting($asset, $existing, $sourceSize, $sourceHash);

            return;
        }

        $stream = $source->readStream($asset->source_path);

        if (! is_resource($stream)) {
            throw new RuntimeException("Quarantined sermon asset cannot be read: {$asset->source_path}.");
        }

        try {
            $object = $this->objects->createIfAbsent($asset->destination_disk, $asset->destination_path, $stream);
        } finally {
            fclose($stream);
        }

        if (! $object->createdByThisAttempt) {
            /**
             * A foreign writer landed between the inspection and the create. The
             * conditional create refused rather than overwriting, so the bytes
             * there are theirs — acceptable only if they are the same bytes, and
             * never this attempt's to clean up either way.
             */
            $this->recordPreexisting($asset, $object, $sourceSize, $sourceHash);

            return;
        }

        /**
         * State before verification, not after. If the process dies here the
         * ledger already says this attempt created the object, which is what
         * makes it a retained orphan rather than an unattributed one.
         */
        $asset->forceFill([
            'state' => HistoricImportReleaseAsset::StateCreatedVerified,
            'create_result' => 'created',
            'size' => $object->size,
            'sha256' => $object->sha256,
            'provider_receipt' => $object->receipt,
            'provider_version_id' => $object->versionId,
        ])->save();

        $verified = $this->objects->verify(
            $asset->destination_disk,
            $asset->destination_path,
            $sourceSize,
            $sourceHash,
        );

        $asset->forceFill([
            'size' => $verified->size,
            'sha256' => $verified->sha256,
            'provider_receipt' => $verified->receipt,
            'verified_at' => now(),
        ])->save();
    }

    private function recordPreexisting(
        HistoricImportReleaseAsset $asset,
        HistoricReleaseObject $object,
        int $sourceSize,
        string $sourceHash,
    ): void {
        if (! $object->matches($sourceSize, $sourceHash)) {
            $asset->forceFill([
                'state' => HistoricImportReleaseAsset::StateAbandoned,
                'create_result' => 'preexisting',
                'size' => $object->size,
                'sha256' => $object->sha256,
            ])->save();

            throw new RuntimeException(
                "Public sermon asset path contains different bytes: {$asset->destination_path}.",
            );
        }

        $asset->forceFill([
            'state' => HistoricImportReleaseAsset::StatePreexistingVerified,
            'create_result' => 'preexisting',
            'size' => $object->size,
            'sha256' => $object->sha256,
            'provider_receipt' => $object->receipt,
            'provider_version_id' => $object->versionId,
            'verified_at' => now(),
        ])->save();
    }

    /**
     * Durable state first, then compensation.
     *
     * Compensation here can only ever be "retain and record". Exact-version
     * deletion does not exist on either store, and deleting by path would delete
     * whatever is at the path — which, in the race this package exists to close,
     * is the winner's published bytes.
     */
    private function compensate(HistoricImportReleaseAttempt $attempt, Throwable $exception): void
    {
        $created = $attempt->assets()
            ->where('create_result', 'created')
            ->whereNull('published_at')
            ->get();

        foreach ($created as $asset) {
            $asset->forceFill([
                'state' => HistoricImportReleaseAsset::StateOrphaned,
                'compensated_at' => now(),
            ])->save();
        }

        $attempt->assets()
            ->where('state', HistoricImportReleaseAsset::StateClaimed)
            ->update([
                'state' => HistoricImportReleaseAsset::StateAbandoned,
                'compensated_at' => now(),
                'updated_at' => now(),
            ]);

        $attempt->forceFill([
            'state' => $created->isEmpty()
                ? HistoricImportReleaseAttempt::StateFailed
                : HistoricImportReleaseAttempt::StateOrphaned,
            'failure_summary' => Str::limit($exception->getMessage(), 480),
            'failed_at' => now(),
            'lease_expires_at' => now(),
        ])->save();
    }

    /**
     * A completed attempt asked to run again: an exact no-op.
     *
     * Nothing is written and no object is touched. What is checked is that the
     * records the completed attempt names really are published — a completed
     * attempt over quarantined records would mean the ledger and the database
     * disagree, and continuing on that basis would republish bytes under a
     * completed owner.
     *
     * @param  list<Sermon>  $sermons
     * @param  list<SongVideo>  $songVideos
     * @param  list<SongUsageReport>  $songUsageReports
     * @return array{sermons: list<Sermon>, song_videos: list<SongVideo>, song_usage_reports: list<SongUsageReport>}
     */
    private function alreadyReleased(
        HistoricImportReleaseAttempt $attempt,
        array $sermons,
        array $songVideos,
        array $songUsageReports,
    ): array {
        foreach ($sermons as $sermon) {
            if ($sermon->publication_state !== SermonPublicationState::Published) {
                throw new RuntimeException(
                    "Release attempt {$attempt->attempt_id} completed, but sermon {$sermon->id} is not published. "
                    .'Reconcile the release ledger against the records before releasing anything else.'
                );
            }
        }

        foreach ($songVideos as $songVideo) {
            if ($songVideo->publication_state !== SermonPublicationState::Published) {
                throw new RuntimeException(
                    "Release attempt {$attempt->attempt_id} completed, but song video {$songVideo->id} is not "
                    .'published. Reconcile the release ledger against the records before releasing anything else.'
                );
            }
        }

        foreach ($songUsageReports as $report) {
            if ($report->publication_state !== SermonPublicationState::Published) {
                throw new RuntimeException(
                    "Release attempt {$attempt->attempt_id} completed, but song usage report {$report->id} is not "
                    .'published. Reconcile the release ledger against the records before releasing anything else.'
                );
            }
        }

        return ['sermons' => $sermons, 'song_videos' => $songVideos, 'song_usage_reports' => $songUsageReports];
    }

    /**
     * @param  list<Sermon>  $sermons
     * @param  list<SongVideo>  $songVideos
     * @param  list<SongUsageReport>  $songUsageReports
     * @param  array<int, list<string>>  $sermonPaths
     * @param  array<int, array{run_id: int, key: string, output: array<string, mixed>, target_disk: string, target_path: string}|null>  $relocations
     * @return array{sermons: list<Sermon>, song_videos: list<SongVideo>, song_usage_reports: list<SongUsageReport>}
     */
    private function commit(
        HistoricImportOperation $operation,
        HistoricImportReleaseAttempt $attempt,
        array $sermons,
        array $songVideos,
        array $songUsageReports,
        array $sermonPaths,
        string $quarantineDiskName,
        string $targetDiskName,
        array $relocations,
    ): array {
        $releasedSermons = [];
        $releasedSongVideos = [];
        $releasedSongUsageReports = [];

        foreach ($sermons as $sermon) {
            $sourceDiskName = (string) $sermon->asset_disk;
            $locked = Sermon::query()->whereKey($sermon->id)->lockForUpdate()->firstOrFail();

            if ($locked->historic_import_operation_id !== $operation->id
                || $locked->publication_state !== SermonPublicationState::Quarantined
                || $locked->asset_disk !== $sourceDiskName
                || $locked->video_file_path !== $sermon->video_file_path) {
                throw new RuntimeException('Historic sermon release binding changed before commit.');
            }

            app(RecordedVideoOutput::class)->commitRelocation($relocations[$sermon->id] ?? null);

            $locked->forceFill([
                'publication_state' => SermonPublicationState::Published,
                'asset_disk' => $targetDiskName,
            ])->save();

            $this->journal->append($operation, 'sermon_released', [
                'sermon_id' => $locked->id,
                'attempt_id' => $attempt->attempt_id,
                'source_disk' => $sourceDiskName,
                'target_disk' => $targetDiskName,
                'asset_paths' => $sermonPaths[$sermon->id],
            ]);

            $releasedSermons[] = $locked->fresh() ?? $locked;
        }

        foreach ($songVideos as $songVideo) {
            $sourceDiskName = $this->songVideoDisk($songVideo, $quarantineDiskName);
            $locked = SongVideo::query()->whereKey($songVideo->id)->lockForUpdate()->firstOrFail();

            if ($locked->historic_import_operation_id !== $operation->id
                || $locked->publication_state !== SermonPublicationState::Quarantined
                || $this->songVideoDisk($locked, $quarantineDiskName) !== $sourceDiskName) {
                throw new RuntimeException('Historic song video release binding changed before commit.');
            }

            $locked->forceFill([
                'publication_state' => SermonPublicationState::Published,
                'asset_disk' => $targetDiskName,
            ])->save();

            $this->journal->append($operation, 'song_video_released', [
                'song_video_id' => $locked->id,
                'attempt_id' => $attempt->attempt_id,
                'source_disk' => $sourceDiskName,
                'target_disk' => $targetDiskName,
                'asset_paths' => [$locked->video_file_path],
            ]);

            $releasedSongVideos[] = $locked->fresh() ?? $locked;
        }

        foreach ($songUsageReports as $report) {
            $locked = SongUsageReport::query()->whereKey($report->id)->lockForUpdate()->firstOrFail();

            if ($locked->historic_import_operation_id !== $operation->id
                || $locked->publication_state !== SermonPublicationState::Quarantined) {
                throw new RuntimeException('Historic song usage report release binding changed before commit.');
            }

            $locked->forceFill(['publication_state' => SermonPublicationState::Published])->save();

            $this->journal->append($operation, 'song_usage_report_released', [
                'song_usage_report_id' => $locked->id,
                'attempt_id' => $attempt->attempt_id,
                'source_fingerprint' => $locked->source_fingerprint,
            ]);

            $releasedSongUsageReports[] = $locked->fresh() ?? $locked;
        }

        $attempt->assets()->update([
            'state' => HistoricImportReleaseAsset::StatePublished,
            'published_at' => now(),
            'updated_at' => now(),
        ]);
        $attempt->forceFill([
            'state' => HistoricImportReleaseAttempt::StateCompleted,
            'completed_at' => now(),
        ])->save();

        return [
            'sermons' => $releasedSermons,
            'song_videos' => $releasedSongVideos,
            'song_usage_reports' => $releasedSongUsageReports,
        ];
    }

    /**
     * Exact membership, resolved before a single byte is copied: every id must
     * exist and belong to this operation.
     *
     * The quarantine check is separate, and runs after the attempt is resolved,
     * because a retry of a completed batch names records that are published by
     * now. Folding the two together would make an exact no-op impossible to
     * express.
     *
     * @param  list<int>  $sermonIds
     * @return list<Sermon>
     */
    private function operationSermons(HistoricImportOperation $operation, array $sermonIds): array
    {
        if ($sermonIds === []) {
            return [];
        }

        $sermons = Sermon::query()
            ->whereKey($sermonIds)
            ->where('historic_import_operation_id', $operation->id)
            ->orderBy('id')
            ->get();

        foreach (array_diff(array_unique($sermonIds), $sermons->modelKeys()) as $missingId) {
            $folded = $this->replacements->foldedInto($operation, (int) $missingId);

            if ($folded instanceof Sermon && $folded->historic_import_operation_id === $operation->id) {
                $sermons->push($folded);
            }
        }

        if ($sermons->count() !== count(array_unique($sermonIds))) {
            throw new RuntimeException(
                'Release membership is not exact: every named sermon must be a quarantined record of this operation.',
            );
        }

        return array_values($sermons->all());
    }

    /**
     * @param  list<int>  $songVideoIds
     * @return list<SongVideo>
     */
    private function operationSongVideos(HistoricImportOperation $operation, array $songVideoIds): array
    {
        if ($songVideoIds === []) {
            return [];
        }

        $songVideos = SongVideo::query()
            ->whereKey($songVideoIds)
            ->where('historic_import_operation_id', $operation->id)
            ->orderBy('id')
            ->get();

        if ($songVideos->count() !== count(array_unique($songVideoIds))) {
            throw new RuntimeException(
                'Release membership is not exact: every named song video must be a quarantined record of this operation.',
            );
        }

        return array_values($songVideos->all());
    }

    /**
     * @param  list<int>  $songUsageReportIds
     * @return list<SongUsageReport>
     */
    private function operationSongUsageReports(HistoricImportOperation $operation, array $songUsageReportIds): array
    {
        if ($songUsageReportIds === []) {
            return [];
        }

        $reports = SongUsageReport::query()
            ->whereKey($songUsageReportIds)
            ->where('historic_import_operation_id', $operation->id)
            ->orderBy('id')
            ->get();

        if ($reports->count() !== count(array_unique($songUsageReportIds))) {
            throw new RuntimeException(
                'Release membership is not exact: every named song usage report must be a quarantined record of this operation.',
            );
        }

        return array_values($reports->all());
    }

    /**
     * @param  list<Sermon>  $sermons
     * @param  list<SongVideo>  $songVideos
     * @param  list<SongUsageReport>  $songUsageReports
     */
    private function assertQuarantined(array $sermons, array $songVideos, array $songUsageReports): void
    {
        foreach ($sermons as $sermon) {
            if ($sermon->publication_state !== SermonPublicationState::Quarantined) {
                throw new RuntimeException(
                    'Release membership is not exact: every named sermon must be a quarantined record of this operation.',
                );
            }
        }

        foreach ($songVideos as $songVideo) {
            if ($songVideo->publication_state !== SermonPublicationState::Quarantined) {
                throw new RuntimeException(
                    'Release membership is not exact: every named song video must be a quarantined record of this operation.',
                );
            }
        }

        foreach ($songUsageReports as $report) {
            if ($report->publication_state !== SermonPublicationState::Quarantined) {
                throw new RuntimeException(
                    'Release membership is not exact: every named song usage report must be a quarantined record of this operation.',
                );
            }
        }
    }

    /**
     * Refuse a batch whose content is still under review.
     *
     * P8-Q16 gap 3. This sits beside {@see assertQuarantined()} and after the
     * completed-attempt return on purpose. A review hold is a statement about
     * *new* publication, so re-running an already-completed batch stays the
     * exact no-op HIR7 requires even if a section acquired a hold afterwards;
     * only a release that would actually make something public is refused.
     *
     * Like its sibling it is asked after the claim, so a refusal leaves a claim
     * to reconcile. That is the behaviour a non-quarantined record already
     * produces, and matching it is worth more here than saving one claim: the
     * check reads sections the claim does not lock, so asking earlier would not
     * make the answer any fresher.
     *
     * @param  list<Sermon>  $sermons
     * @param  list<SongVideo>  $songVideos
     */
    private function assertNotHeldForReview(array $sermons, array $songVideos): void
    {
        $holds = $this->reviewHolds->assess($sermons, $songVideos);

        if ($holds === []) {
            return;
        }

        throw new RuntimeException(
            'Release is refused: the batch names records that are held for manual review. '
            .implode(' ', $holds)
        );
    }

    private function assertDistinctDisks(string $sourceDiskName, string $targetDiskName): void
    {
        if ($sourceDiskName === '' || $targetDiskName === '' || $sourceDiskName === $targetDiskName) {
            throw new RuntimeException('Historic release requires distinct private and public media disks.');
        }
    }

    private function songVideoDisk(SongVideo $songVideo, string $fallback): string
    {
        return filled($songVideo->asset_disk) ? (string) $songVideo->asset_disk : $fallback;
    }

    /**
     * @return list<string>
     */
    private function assetPaths(Sermon $sermon): array
    {
        $paths = [];

        foreach (['audio_file_path', 'video_file_path', 'transcript_file_path', 'thumbnail_file_path'] as $field) {
            $value = $sermon->getAttribute($field);

            if (is_string($value) && $value !== '') {
                $paths[] = $value;
            }
        }

        $this->collectMetadataPaths($sermon->thumbnail_metadata?->toArray() ?? [], $paths);

        return array_values(array_unique($paths));
    }

    /**
     * @param  array<string|int, mixed>  $values
     * @param  list<string>  $paths
     */
    private function collectMetadataPaths(array $values, array &$paths): void
    {
        foreach ($values as $key => $value) {
            if (is_array($value)) {
                $this->collectMetadataPaths($value, $paths);

                continue;
            }

            if (is_string($key) && str_ends_with($key, '_path') && is_string($value) && $value !== '') {
                $paths[] = $value;
            }
        }
    }

    private function hash(FilesystemAdapter $disk, string $path): string
    {
        $stream = $disk->readStream($path);

        if (! is_resource($stream)) {
            throw new RuntimeException("Sermon asset cannot be hashed: {$path}.");
        }

        $hash = hash_init('sha256');

        try {
            hash_update_stream($hash, $stream);

            return hash_final($hash);
        } finally {
            fclose($stream);
        }
    }
}
