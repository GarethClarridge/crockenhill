<?php

declare(strict_types=1);

namespace App\Services\HistoricMedia;

use App\Actions\HoldSermonsSharingAudio;
use App\Actions\WithdrawRetiredRunEvidence;
use App\Enums\MediaType;
use App\Enums\ProcessingStatus;
use App\Enums\SermonPublicationState;
use App\Enums\SermonVideoQualityStatus;
use App\Enums\ServiceSectionPublicationStatus;
use App\Models\HistoricImportOperation;
use App\Models\MediaProcessingLog;
use App\Models\Sermon;
use App\Models\SermonProcessingStep;
use App\Models\ServiceSection;
use App\Services\Processing\ProcessingNotificationRouter;
use App\Services\Sermon\WeeklyPublicationGate;
use App\Support\ChurchServiceProcessingTimeline;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Retire a historic run whose result is superseded by a better source, so the
 * identity becomes dispatchable again and nothing left behind still asserts the
 * retired result.
 *
 * This is the counterpart to {@see HistoricRunExclusion}, and the distinction is
 * about the *recording*, not the run. An exclusion says "no run of this source
 * can ever succeed" and is terminal. A retirement says "this run's result is
 * withdrawn because the source it read has been replaced" — the identity is
 * expected to be processed again from the new source.
 *
 * Retirement uses the supersession the schema already carries
 * (`media_processing_logs.superseded_at`), which {@see ServiceSection::scopeVisible()}
 * and the review dashboard already honour, so a retired run's sections drop out
 * of every reader without a second mechanism. The sermon needs explicit work:
 * it has no supersession state, so its assets are relocated under
 * `superseded/{operation}/{sermon}/` on the same disk and its row is deleted,
 * leaving every existing sermon query correct with no change. Its livestream evidence is
 * withdrawn from its church service ({@see WithdrawRetiredRunEvidence}), so the service stops
 * projecting the retired result.
 *
 * A weekly livestream run (no operation) may be retired *into* an operation, so the
 * round re-imports its service from the manifest's source (plan §4.1a step 3b; the
 * 09-04 findings §15 found no command for it). Its item key is its identity, which is
 * the manifest's own key. Its published sermon is not withdrawn: it stays live,
 * recorded as awaiting replacement, until release swaps the re-import's cut into it
 * (R11, amended 10-31). An unpublished one is withdrawn as a historic run's is.
 *
 * A sermon older than the run that re-cut it is not the run's to delete either. Where the run kept
 * no note of how the sermon stood, it can't be restored, so it keeps its identity and loses the
 * run's cut ({@see self::withoutTheRunsCut()}). The next run of the service then fills it.
 *
 * Deletion trigger: Delete once the historic import operation is closed out and
 * no further source replacements can arrive.
 */
class HistoricRunRetirement
{
    /**
     * What a run writes about its own cut: the files, their measurements and the text drawn from their
     * words. The title, web address, reference, series and preacher stay with the sermon.
     */
    private const array CUT_COLUMNS = [
        'livestream_processing_id', 'asset_disk', 'audio_file_path', 'video_file_path', 'transcript_file_path',
        'video_quality_status', 'video_quality_reason', 'video_quality_assessed_at',
        'segment_start_time', 'segment_end_time', 'duration', 'audio_duration',
        'thumbnail_file_path', 'thumbnail_generated_at', 'thumbnail_metadata',
        'summary', 'points', 'meta_description',
    ];

    public function __construct(
        private readonly ProcessingNotificationRouter $notificationRouter,
        private readonly HistoricSermonWithdrawal $sermonWithdrawal,
        private readonly HoldSermonsSharingAudio $sharedAudio,
        private readonly WithdrawRetiredRunEvidence $withdrawEvidence,
    ) {}

    /**
     * Resolve the runs named by these processing IDs and report what retiring
     * them would do, without writing anything or moving a byte.
     *
     * @param  list<string>  $processingIds
     * @return list<array{
     *     run: MediaProcessingLog,
     *     item_key: string,
     *     lane: string,
     *     status_now: string,
     *     sermon: ?Sermon,
     *     keeps_sermon: bool,
     *     sermon_before_run: ?array<string, mixed>,
     *     sermon_older_than_run: bool,
     *     assets: list<array{role:string, disk:string, path:string, bytes:int}>,
     *     sections: int,
     *     published_sections: list<int>,
     *     already_retired: bool,
     *     already_superseded: bool
     * }>
     */
    public function inspect(HistoricImportOperation $operation, array $processingIds): array
    {
        $entries = [];

        foreach ($processingIds as $processingId) {
            $run = MediaProcessingLog::query()
                ->where('processing_id', $processingId)
                ->first();

            if (! $run instanceof MediaProcessingLog) {
                throw new RuntimeException("No processing run exists for [{$processingId}].");
            }

            $weekly = $run->historic_import_operation_id === null;
            $weeklyItemKey = $weekly ? $this->weeklyItemKey($run) : null;

            if (! $weekly && $run->historic_import_operation_id !== $operation->id) {
                throw new RuntimeException("Run [{$processingId}] does not belong to operation [{$operation->operation_id}].");
            }

            $metadataOperationId = data_get($run->processing_metadata?->toArray(), 'historic_import.operation_id');

            if ($metadataOperationId !== null && $metadataOperationId !== $operation->operation_id) {
                throw new RuntimeException("Run [{$processingId}] records a different owning operation than the one named.");
            }

            // Retiring live work is a race: the jobs still hold the run and will
            // keep writing to rows this method is about to withdraw. Stop the
            // run first, then retire it.
            if (in_array($run->status, [
                ProcessingStatus::Pending,
                ProcessingStatus::Started,
                ProcessingStatus::Processing,
            ], true)) {
                throw new RuntimeException(
                    "Run [{$processingId}] is still in flight ({$run->status->value}); stop it before retiring it."
                );
            }

            $sermon = $this->sermonFor($run);
            $keepsSermon = $weekly && $sermon?->publication_state === SermonPublicationState::Published;
            $beforeRun = $sermon instanceof Sermon && ! $keepsSermon && $run->retirementRecord() === null
                ? $this->sermonBeforeRun($run, $sermon)
                : null;
            $olderThanRun = $beforeRun !== null && $this->boundRowRecord($run, $sermon) === null;
            $this->guardBoundRowsOutsideTheMainSermon($run);

            $entries[] = [
                'run' => $run,
                'item_key' => $weeklyItemKey
                    ?? (string) (data_get($run->processing_metadata?->toArray(), 'historic_import.manifest_item_key') ?? '(unknown)'),
                'lane' => $weekly ? 'weekly' : 'historic',
                'status_now' => $run->status->value,
                'sermon' => $sermon,
                'keeps_sermon' => $keepsSermon,
                'sermon_before_run' => $beforeRun,
                'sermon_older_than_run' => $olderThanRun,
                'assets' => match (true) {
                    ! $sermon instanceof Sermon, $keepsSermon => [],
                    $beforeRun !== null => $this->runsOwnAssets($sermon, $beforeRun),
                    default => $this->sermonWithdrawal->assetsFor($sermon),
                },
                'sections' => ServiceSection::query()->where('media_processing_log_id', $run->id)->count(),
                'published_sections' => array_values(array_map('intval', ServiceSection::query()
                    ->where('media_processing_log_id', $run->id)
                    ->where('publication_status', ServiceSectionPublicationStatus::Published)
                    ->orderBy('id')
                    ->pluck('id')
                    ->all())),
                // A run superseded by another path — the projector reconciling
                // duplicate runs against one service — is withdrawn but carries no
                // operator disposition. It is not yet retired; it still needs one.
                'already_retired' => $run->retirementRecord() !== null,
                'already_superseded' => $run->superseded_at !== null,
            ];
        }

        if ($entries === []) {
            throw new RuntimeException('No processing run was named.');
        }

        return $entries;
    }

    /**
     * Retire each inspected run: relocate its sermon's assets, delete the sermon
     * row, mark the run superseded and record the inventory that says what was
     * withdrawn. The retirement *record* is what makes a run retired, not the
     * supersession: a run some other path already superseded still carries no
     * operator disposition, and the Phase 8 exit gate wants one. Re-running is a
     * no-op only once that record exists.
     *
     * Assets move before the database changes and are moved back if the
     * transaction fails, because the sermon row is the only thing naming where
     * they came from — losing it while the files sit at their new paths would
     * leave orphans nothing can identify.
     *
     * @param  list<array{
     *     run: MediaProcessingLog,
     *     item_key: string,
     *     lane: string,
     *     status_now: string,
     *     sermon: ?Sermon,
     *     keeps_sermon: bool,
     *     sermon_before_run: ?array<string, mixed>,
     *     sermon_older_than_run: bool,
     *     assets: list<array{role:string, disk:string, path:string, bytes:int}>,
     *     sections: int,
     *     published_sections: list<int>,
     *     already_retired: bool,
     *     already_superseded: bool
     * }>  $entries
     * @return array{retired: int, already_retired: int, sermons_deleted: int, sermons_kept: int, sermons_restored: int, assets_relocated: int, evidence_withdrawn: int}
     */
    public function apply(HistoricImportOperation $operation, array $entries, string $note): array
    {
        if (trim($note) === '') {
            throw new RuntimeException('A retirement must carry the operator note that justifies it.');
        }

        $retired = 0;
        $alreadyRetired = 0;
        $sermonsDeleted = 0;
        $sermonsKept = 0;
        $sermonsRestored = 0;
        $assetsRelocated = 0;
        $evidenceWithdrawn = 0;

        foreach ($entries as $entry) {
            $run = $entry['run'];

            if ($run->retirementRecord() !== null) {
                $alreadyRetired++;
                // A run retired before retirement withdrew its evidence catches up here (1130).
                $evidenceWithdrawn += $this->withdrawEvidence->execute($run);

                continue;
            }

            $sermon = $entry['sermon'];
            $beforeRun = $entry['sermon_before_run'];
            $restored = $beforeRun !== null ? $sermon : null;
            $withdrawn = $entry['keeps_sermon'] || $restored instanceof Sermon ? null : $sermon;
            $moved = [];

            if ($withdrawn instanceof Sermon) {
                $this->sermonWithdrawal->guardWithdrawable($sermon);
                $moved = $this->sermonWithdrawal->relocate($sermon, $operation, $entry['assets']);
            }

            if ($restored instanceof Sermon) {
                $moved = $this->sermonWithdrawal->relocate($restored, $operation, $entry['assets'], $run->processing_id);
            }

            try {
                DB::transaction(function () use ($run, $operation, $sermon, $withdrawn, $restored, $beforeRun, $entry, $note, $moved, &$evidenceWithdrawn): void {
                    $run->putRetirement([
                        'recorded_by' => 'operator',
                        'note' => $note,
                        'lane' => $entry['lane'],
                        'operation_id' => $operation->operation_id,
                        'manifest_item_key' => $entry['item_key'],
                        'status_when_retired' => $entry['status_now'],
                        'superseded_before_retirement' => $entry['already_superseded'],
                        'step_when_retired' => $run->current_step,
                        'sections_withdrawn' => $entry['sections'],
                        'sermon' => $sermon instanceof Sermon ? [
                            'id' => $sermon->id,
                            'slug' => $sermon->slug,
                            'title' => $sermon->title,
                            'duration' => $sermon->duration,
                            'asset_disk' => $sermon->asset_disk,
                            'publication_state' => $sermon->publication_state->value,
                            'awaiting_replacement' => $entry['keeps_sermon'],
                            'restored_to_state_before_run' => $restored instanceof Sermon && ! $entry['sermon_older_than_run'],
                            ...($restored instanceof Sermon && $entry['sermon_older_than_run'] ? [
                                'kept_for_next_run' => true,
                                'cleared' => array_filter(
                                    array_intersect_key($restored->getRawOriginal(), $beforeRun),
                                    static fn (mixed $value): bool => $value !== null,
                                ),
                            ] : []),
                        ] : null,
                        'published_sections' => $entry['published_sections'],
                        'assets' => $moved,
                    ]);

                    $withdrawn?->delete();

                    if ($restored instanceof Sermon) {
                        $discardedCut = clone $restored;
                        $restored->setRawAttributes([...$restored->getAttributes(), ...$beforeRun]);
                        $restored->save();
                        $this->sharedAudio->forgetDiscardedFingerprint($discardedCut, $restored);
                    }

                    // A run another path already superseded keeps the moment it
                    // was withdrawn; only the operator's disposition is new.
                    $run->forceFill(['superseded_at' => $run->superseded_at ?? now()])->save();
                    $evidenceWithdrawn += $this->withdrawEvidence->execute($run);

                    $this->notificationRouter->suppressIfHistoric(
                        $run->fresh() ?? $run,
                        'retired_superseded_source',
                        'warning',
                        [
                            'reason' => $note,
                            'manifest_item_key' => $entry['item_key'],
                            'operation_id' => $operation->operation_id,
                            'sermon_id' => $sermon?->id,
                        ],
                    );
                });
            } catch (Throwable $exception) {
                $this->sermonWithdrawal->rollBack($moved);

                throw $exception;
            }

            if ($withdrawn instanceof Sermon) {
                $this->sermonWithdrawal->writeInventory($operation, $run, $withdrawn, $moved, 'retirement.json', [
                    'retired_at' => now()->toIso8601String(),
                ]);
            }

            if ($restored instanceof Sermon) {
                $this->sermonWithdrawal->writeInventory($operation, $run, $restored, $moved, 'retirement.json', [
                    'retired_at' => now()->toIso8601String(),
                    'row_restored_to_state_before_run' => ! $entry['sermon_older_than_run'],
                ], $run->processing_id, $moved[0]['disk'] ?? null);
            }

            $retired++;
            $assetsRelocated += count($moved);

            if ($withdrawn instanceof Sermon) {
                $sermonsDeleted++;
            } elseif ($restored instanceof Sermon) {
                $sermonsRestored++;
            } elseif ($sermon instanceof Sermon) {
                $sermonsKept++;
            }
        }

        return [
            'retired' => $retired,
            'already_retired' => $alreadyRetired,
            'sermons_deleted' => $sermonsDeleted,
            'sermons_kept' => $sermonsKept,
            'sermons_restored' => $sermonsRestored,
            'assets_relocated' => $assetsRelocated,
            'evidence_withdrawn' => $evidenceWithdrawn,
        ];
    }

    /**
     * A weekly run is retired into a round only as a livestream with a service identity:
     * the identity is the manifest item the round re-imports, keyed as the manifest keys it.
     */
    private function weeklyItemKey(MediaProcessingLog $run): string
    {
        if ($run->processing_type !== MediaType::Livestream) {
            throw new RuntimeException("Run [{$run->processing_id}] is not a livestream run; only a livestream service can be re-imported.");
        }

        if ($run->extracted_date === null || $run->extracted_service === null) {
            throw new RuntimeException("Run [{$run->processing_id}] has no date and service, so no manifest item can re-import it.");
        }

        return $run->extracted_date->toDateString().'-'.$run->extracted_service->value;
    }

    /**
     * The incumbent's pre-run state, or null for a sermon the run demonstrably created.
     *
     * @return array<string, mixed>|null
     */
    private function sermonBeforeRun(MediaProcessingLog $run, Sermon $sermon): ?array
    {
        $metadata = $run->processing_metadata?->toArray() ?? [];
        $recorded = $this->boundRowRecord($run, $sermon);

        if ($recorded === null && ! in_array($sermon->id, $this->boundSermonIds($run), true)) {
            $weeklyGateRun = $sermon->recording_metadata[WeeklyPublicationGate::KEY]['processing_id'] ?? null;
            if (in_array($sermon->id, (array) ($metadata['created_sermon_ids'] ?? []), true)
                || ($run->historic_import_operation_id === null && $weeklyGateRun === $run->processing_id)
                || $this->eventsProveCreation($run, $sermon)) {
                return null;
            }

            if ($this->replacedAnOlderSermon($run, $sermon)) {
                return $this->withoutTheRunsCut();
            }

            throw new RuntimeException("Run [{$run->processing_id}] has no evidence that it created sermon [{$sermon->id}]; the sermon will not be deleted.");
        }

        if (! is_array($recorded) || ! is_array($recorded['attributes'] ?? null) || $recorded['attributes'] === []) {
            throw new RuntimeException(
                "Run [{$run->processing_id}] re-cut the bound sermon [{$sermon->id}] but has no record of how it stood before the run; it cannot be restored and will not be deleted."
            );
        }

        if ($sermon->publication_state === SermonPublicationState::Published && $sermon->historic_import_operation_id !== null) {
            throw new RuntimeException(
                "Sermon [{$sermon->id}]'s re-cut from run [{$run->processing_id}] was released; retirement does not undo a release."
            );
        }

        return $recorded['attributes'];
    }

    private function boundRowRecord(MediaProcessingLog $run, Sermon $sermon): mixed
    {
        return collect((array) data_get($run->processing_metadata?->toArray(), 'bound_rows_before_run', []))
            ->first(static fn (mixed $row): bool => is_array($row) && ($row['sermon_id'] ?? null) === $sermon->id);
    }

    /**
     * Runs from before 30 November 2026 re-cut a sermon that was already there without noting how it
     * stood. The sermon was there first if it is older than the run, and everything {@see self::CUT_COLUMNS}
     * names is the run's if the sermon names only this run. A sermon with notes about its recording is
     * refused: nothing says whether they describe this cut or were there before it.
     */
    private function replacedAnOlderSermon(MediaProcessingLog $run, Sermon $sermon): bool
    {
        return $run->historic_import_operation_id !== null
            && $run->extracted_date !== null
            && $run->extracted_service !== null
            && $run->created_at !== null
            && $sermon->created_at !== null
            && $sermon->created_at->lt($run->created_at)
            && $sermon->livestream_processing_id === $run->processing_id
            && $sermon->historic_import_operation_id === $run->historic_import_operation_id
            && $sermon->publication_state === SermonPublicationState::Quarantined
            && $sermon->date->toDateString() === $run->extracted_date->toDateString()
            && $sermon->service === $run->extracted_service
            && blank($sermon->recording_metadata)
            && ! $sermon->partial_recording
            && ! ServiceSection::query()->where('published_sermon_id', $sermon->id)->exists()
            && ! MediaProcessingLog::query()->whereKeyNot($run->id)->notSuperseded()->where('sermon_id', $sermon->id)->exists();
    }

    /**
     * The sermon with no recording and nothing drawn from one, still withheld. With no disk named, the
     * next run may put its files there, and an empty summary and points are filled from its words.
     *
     * @return array<string, mixed>
     */
    private function withoutTheRunsCut(): array
    {
        return [...array_fill_keys(self::CUT_COLUMNS, null), 'video_quality_status' => SermonVideoQualityStatus::Unassessed->value];
    }

    /**
     * Runs from before 2 December 2026 kept no `created_sermon_ids`. The run still created the row if
     * the row appeared after the run began cutting its sermon and names only that run, and no earlier
     * run of the service existed to have made it. An earlier run that failed with no sermon and was
     * withdrawn before the cut began can't have made it. Anything less is not proof, so the row stays.
     */
    private function eventsProveCreation(MediaProcessingLog $run, Sermon $sermon): bool
    {
        if ($run->historic_import_operation_id === null
            || $run->extracted_date === null
            || $run->extracted_service === null
            || $sermon->created_at === null
            || $sermon->livestream_processing_id !== $run->processing_id
            || $sermon->historic_import_operation_id !== $run->historic_import_operation_id) {
            return false;
        }

        $cutBegan = SermonProcessingStep::query()
            ->where('processing_id', $run->processing_id)
            ->where('step', ChurchServiceProcessingTimeline::EXTRACT_SERMON)
            ->min('created_at');

        if ($cutBegan === null || $sermon->created_at->lt($cutBegan)) {
            return false;
        }

        return ! MediaProcessingLog::query()
            ->whereKeyNot($run->id)
            ->where(static fn (Builder $other): Builder => $other
                ->where('sermon_id', $sermon->id)
                ->orWhere(static fn (Builder $rival): Builder => $rival
                    ->whereDate('extracted_date', $run->extracted_date)
                    ->where('extracted_service', $run->extracted_service)
                    ->where('created_at', '<=', $sermon->created_at)
                    ->whereNot(static fn (Builder $spent): Builder => $spent
                        ->where('status', ProcessingStatus::Failed)
                        ->whereNull('sermon_id')
                        ->whereNotNull('superseded_at')
                        ->where('superseded_at', '<', $cutBegan))))
            ->exists();
    }

    /**
     * Retirement restores only the row the run's sermon names. A section of this run that
     * published another bound row (a linked talk) would be left half re-cut, so it is refused.
     */
    private function guardBoundRowsOutsideTheMainSermon(MediaProcessingLog $run): void
    {
        $snapshots = (array) data_get($run->processing_metadata?->toArray(), 'bound_rows_before_run', []);
        $incumbents = [...$this->boundSermonIds($run), ...array_column($snapshots, 'sermon_id')];
        $others = array_values(array_diff($incumbents, [$run->sermon_id]));

        if ($others === []) {
            return;
        }

        $published = ServiceSection::query()
            ->where('media_processing_log_id', $run->id)
            ->whereIn('published_sermon_id', $others)
            ->pluck('published_sermon_id')
            ->all();

        if ($published !== []) {
            throw new RuntimeException(
                "Run [{$run->processing_id}] published bound sermon(s) [".implode(', ', $published).'] beside its main sermon; retirement restores only the main sermon row.'
            );
        }
    }

    /** @return list<int> */
    private function boundSermonIds(MediaProcessingLog $run): array
    {
        $binding = data_get($run->processing_metadata?->toArray(), 'sermon_binding');

        if (! is_array($binding)) {
            return [];
        }

        return array_values(array_filter([
            $binding['main_sermon_id'] ?? null,
            ...(array) ($binding['absorbed_sermon_ids'] ?? []),
            ...(array) ($binding['linked_section_sermon_ids'] ?? []),
        ], 'is_int'));
    }

    /**
     * The files the run put on the row: every stored asset except one the row already named, on
     * the same disk, before the run. The incumbent's own recording stays exactly where it is.
     *
     * @param  array<string, mixed>  $beforeRun
     * @return list<array{role:string, disk:string, path:string, bytes:int}>
     */
    private function runsOwnAssets(Sermon $sermon, array $beforeRun): array
    {
        return array_values(array_filter(
            $this->sermonWithdrawal->assetsFor($sermon),
            static fn (array $asset): bool => ! (
                $asset['disk'] === ($beforeRun['asset_disk'] ?? null)
                && in_array($asset['path'], array_intersect_key($beforeRun, array_flip(HistoricSermonWithdrawal::ASSET_COLUMNS)), true)
            ),
        ));
    }

    private function sermonFor(MediaProcessingLog $run): ?Sermon
    {
        if ($run->sermon_id === null) {
            return null;
        }

        return Sermon::query()->find($run->sermon_id);
    }
}
