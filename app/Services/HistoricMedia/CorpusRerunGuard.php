<?php

declare(strict_types=1);

namespace App\Services\HistoricMedia;

use App\Actions\HoldSectionForContentReview;
use App\Actions\RecomposeForCorpusRerun;
use App\Actions\RedetectForCorpusRerun;
use App\Actions\RetranscribeForCorpusRerun;
use App\Enums\ProcessingStatus;
use App\Jobs\PromoteHistoricAssets;
use App\Jobs\PublishApprovedServiceSection;
use App\Jobs\PrepareSectionPublicationCandidates;
use App\Models\MediaProcessingLog;
use App\Models\ServiceSection;
use App\Services\ChurchService\Structure\ServiceStructureEnsembleReplay;
use App\Support\CodeRevision;
use App\Support\RepositoryCommit;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * The batch guards every corpus re-run dispatch shares, whichever tier it is (plan §4.0).
 *
 * - the run is a member of the batch's snapshot, so the diff report has its before-state;
 * - the snapshot was taken on the code now running, so the evidence binds one code revision
 *   ({@see CodeRevision}; a commit that changes only documentation keeps it);
 * - the run was not already re-run on this code, by either tier, so a canary run is not run
 *   again by its batch and an interrupted batch resumes without repeating work. A transcription
 *   round (Tier A) is the exception: it detected nothing, so its run goes on to a detection
 *   round, and Tier A itself refuses a second transcription on the commit;
 * - the run is completed and not excluded (the eligible membership). Failed runs a round caused
 *   are let back in: one parked because its detection left a content hold with nowhere to land
 *   (canary 4, 1304 §3872), once the operator has released every hold it named; one held for
 *   ensemble or composition review, or parked for its content-held sermon; one failed
 *   because fewer than two draws validated (canary 15, 967 and 1005), which a new round draws
 *   again; and one failed after its detection finished (the follow-up round's promotion
 *   refusals, 2026-10-13);
 * - the run has a readable audio timeline, which detection refuses to run without;
 * - the run has not changed since the snapshot, so the diff reads the re-run's change alone.
 *   A finished transcription round dispatched against this snapshot may have changed the text
 *   to exactly what it recorded, so the round diff reads both rounds' change, as it did when
 *   Tier A also detected.
 *
 * Delete once the corpus re-run's batches are accepted, alongside its other instruments.
 */
final class CorpusRerunGuard
{
    public function __construct(
        private readonly HistoricRerunState $state,
        private readonly HistoricRerunDiff $diff,
        private readonly ServiceStructureEnsembleReplay $replay,
    ) {}

    public function refusal(MediaProcessingLog $run, HistoricRerunSnapshot $snapshot): ?string
    {
        $snapshotRefusal = $this->snapshotRefusal($run, $snapshot);

        if ($snapshotRefusal !== null) {
            return $snapshotRefusal;
        }

        foreach ($run->corpusRerunStamps() as $stamp) {
            if (! $snapshot->stampedOnItsCode($stamp)) {
                continue;
            }

            if (! RetranscribeForCorpusRerun::transcribedOnly($stamp)) {
                return sprintf('already re-run on this commit at %s', (string) ($stamp['dispatched_at'] ?? 'an unrecorded time'));
            }

            if (($stamp['transcribed_at'] ?? null) === null) {
                return 'run\'s re-transcription on this commit has not finished';
            }

            // As re-extraction refuses a round finished on older code: the text is that code's.
            if (! $snapshot->workersRanItsCode($stamp)) {
                return sprintf(
                    'run was re-transcribed by workers on %s, not %s; restart the workers and move the freeze to re-transcribe it',
                    is_string($stamp['worker_commit'] ?? null) ? $stamp['worker_commit'] : 'an unrecorded commit',
                    $snapshot->codeDescription(),
                );
            }
        }

        if ($run->status !== ProcessingStatus::Completed
            && ! $this->heldForEnsembleReviewByARound($run)
            && ! $this->failedForWantOfDrawsByARound($run)
            && ! $this->failedAfterItsDetectionFinishedByARound($run)
            && ! $this->failedFinishingItsRoundsCut($run)) {
            $stillHeld = $this->unplacedHoldsStillLive($run);

            if ($stillHeld === null) {
                return sprintf('run is %s, not completed', $run->status->value);
            }

            if ($stillHeld !== []) {
                return sprintf(
                    "run is parked: section %s's content hold had nowhere to land; confirm the section to release it",
                    implode(', ', $stillHeld),
                );
            }
        }

        if ($run->isExcluded()) {
            return 'run is excluded';
        }

        if (in_array($snapshot->runs[$run->id]['audio_timeline_sha256'] ?? 'none', ['none', 'unreadable'], true)) {
            return 'run has no readable audio timeline; classify it (historic-import:classify-audio) and take a new snapshot';
        }

        $after = $this->state->capture($run);

        if ($this->diff->compare($this->expectedBefore($run, $snapshot, $after), $after)['changes'] !== []) {
            return 'run has changed since the snapshot; take a new snapshot so the diff reads this re-run alone';
        }

        return null;
    }

    /**
     * Whether the run belongs to this snapshot and the snapshot was taken on the code now running.
     */
    public function snapshotRefusal(MediaProcessingLog $run, HistoricRerunSnapshot $snapshot): ?string
    {
        if (! $snapshot->holds($run->id)) {
            return 'run is not a member of this snapshot';
        }

        if (! $snapshot->isOnRunningCode()) {
            return sprintf('snapshot was taken on %s but other code is running (commit %s); take a new snapshot on the frozen code', $snapshot->codeDescription(), RepositoryCommit::current() ?? 'unknown');
        }

        return null;
    }

    /**
     * The detection round a recompose continues, if the run has one: its latest stamp, dispatched
     * against this snapshot on the running commit, whose media has not been cut, and the round
     * settled with its sections written (completed, or held for the ensemble's questions).
     *
     * Answers given after such a round reach its sections only by composing its draws again
     * ({@see RecomposeForCorpusRerun}); a second detection on the commit is refused.
     *
     * @return array<string, mixed>|null
     */
    public function roundToContinue(MediaProcessingLog $run, HistoricRerunSnapshot $snapshot): ?array
    {
        $stamps = $run->corpusRerunStamps();
        $latest = $stamps === [] ? null : $stamps[count($stamps) - 1];

        if ($latest === null
            || RetranscribeForCorpusRerun::transcribedOnly($latest)
            || ! $snapshot->stampedOnItsCode($latest)
            || ($latest['snapshot_file_sha256'] ?? null) !== $snapshot->fileSha256
            || ($latest['media'] ?? null) !== RedetectForCorpusRerun::MEDIA_DEFERRED) {
            return null;
        }

        $settled = ($run->status === ProcessingStatus::Completed && ($latest['media_recorded_at'] ?? null) !== null)
            || $this->heldForEnsembleReviewByARound($run);

        return $settled ? $latest : null;
    }

    /**
     * The finished transcription round dispatched against this snapshot, if the run has one.
     *
     * @return array<string, mixed>|null
     */
    public function transcriptionRoundOn(MediaProcessingLog $run, HistoricRerunSnapshot $snapshot): ?array
    {
        $stamps = $run->corpusRerunStamps();
        $latest = $stamps === [] ? null : $stamps[count($stamps) - 1];

        if ($latest === null
            || ! RetranscribeForCorpusRerun::transcribedOnly($latest)
            || ($latest['transcribed_at'] ?? null) === null
            || ($latest['snapshot_file_sha256'] ?? null) !== $snapshot->fileSha256) {
            return null;
        }

        return $latest;
    }

    /**
     * The snapshot's capture of the run, carried forward over a finished transcription round
     * dispatched against it: the text becomes the text the round recorded, and the step the run
     * ended on is its own. The round dispatched only because the run matched the snapshot then.
     *
     * @param  array<string, mixed>  $after
     * @return array<string, mixed>
     */
    private function expectedBefore(MediaProcessingLog $run, HistoricRerunSnapshot $snapshot, array $after): array
    {
        $before = $snapshot->runs[$run->id];
        $round = $this->transcriptionRoundOn($run, $snapshot);

        if ($round === null || ! is_string($round['transcript_sha256'] ?? null)) {
            return $before;
        }

        return [...$before, 'transcript_sha256' => $round['transcript_sha256'], 'current_step' => $after['current_step'] ?? null];
    }

    /**
     * A run a corpus re-run round held for a question the next round re-derives: the ensemble's
     * questions (canary 10 re-ran canary 9's held runs; the earlier bundles stay banked, so the
     * questions survive) or the sermon's composition (run 1250, parked by canary 11's extraction;
     * composition is recomputed under current rules, and a risk that remains parks it again), or its
     * content-held sermon (the full pass parked 37: a new round decodes the edges and parks it at the
     * held sermon again, and `sermons:re-extract --held-section` cuts it with the hold kept). A hold
     * from routine processing is not the round's to override.
     */
    private function heldForEnsembleReviewByARound(MediaProcessingLog $run): bool
    {
        if ($run->status !== ProcessingStatus::Failed || $run->corpusRerunStamps() === []) {
            return false;
        }

        $metadata = $run->processing_metadata?->toArray() ?? [];
        $reason = data_get($metadata, 'manual_review.reason_code');

        return in_array($reason, ['service_structure_ensemble_review', 'sermon_composition_review', 'sermon_section_content_held'], true)
            || ($reason === 'llm_structure_validation_failed'
                && ($this->failedWithQuestionsOpen($metadata) || $this->validatesUnderRunningRules($run, $metadata)));
    }

    /**
     * Whether a failed validation belongs to the run's questions: they are still open, or answering
     * them has since made the structure valid.
     *
     * A disputed section is not written until it is answered: in the canary 15 repair pass run
     * 1005's sermon went unwritten while its edges were questions, and the structure failed coverage.
     * Applying the answers records a composition with none open, so that the run can still be
     * recomposed is read from the answers having made it valid. With no questions and no answers
     * that fixed it, a failed validation is a wrong structure and stays out.
     *
     * @param  array<string, mixed>  $metadata
     */
    private function failedWithQuestionsOpen(array $metadata): bool
    {
        $attempts = data_get($metadata, 'service_structure_ensemble', []);
        $latest = is_array($attempts) && $attempts !== [] ? end($attempts) : null;

        return (array) data_get($latest, 'composition.disputes', []) !== []
            || (data_get($latest, 'composition.validation_passed') === true
                && (array) data_get($latest, 'composition.applied_rulings', []) !== []);
    }

    /**
     * Whether the run's banked draws, with its answers, compose into a valid structure under the
     * rules now running.
     *
     * The stored failure is the verdict of the rules it was composed under. 942 and 974 failed on
     * `duplicate_oos_item` for a shared `other` item that a later rule made a flag (2026-10-14);
     * recomposing is the round's way onto a new commit's rules, and a structure that still fails
     * is refused again by the recomposition itself.
     *
     * @param  array<string, mixed>  $metadata
     */
    private function validatesUnderRunningRules(MediaProcessingLog $run, array $metadata): bool
    {
        $attempts = data_get($metadata, 'service_structure_ensemble', []);
        $latest = is_array($attempts) && $attempts !== [] ? end($attempts) : null;

        if (! is_array($latest)) {
            return false;
        }

        try {
            $rulings = array_values((array) data_get($metadata, 'service_structure_ensemble_rulings', []));

            return ($this->replay->replay($latest, $rulings, $run)['validation_passed'] ?? null) === true;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Whether a round's detection failed the run because fewer than two of its draws validated.
     *
     * That is lost evidence, not a judgement on the structure: a transient provider error took
     * every draw of 1005 in canary 15, and a transcript cut short by a detaching drive left 967's
     * draws nothing valid to describe. A re-run draws again. A structure that drew and failed
     * validation for its content stays out, as does a failure from routine processing.
     */
    private function failedForWantOfDrawsByARound(MediaProcessingLog $run): bool
    {
        $metadata = $run->processing_metadata?->toArray() ?? [];
        $attempts = data_get($metadata, 'service_structure_ensemble', []);
        $latest = is_array($attempts) && $attempts !== [] ? end($attempts) : null;

        return $run->status === ProcessingStatus::Failed
            && $run->corpusRerunStamps() !== []
            && data_get($metadata, 'manual_review.reason_code') === 'llm_structure_validation_failed'
            && in_array('insufficient_ensemble_votes', (array) data_get($latest, 'composition.failure_codes', []), true);
    }

    /**
     * Whether a detection round failed the run after recording the media it deferred.
     *
     * Its detection finished, so the failure was in the custody tail, which detection rounds no
     * longer run: the follow-up round's recomposition of 946 and 14 others promoted song videos an
     * earlier cut had left in staging, and was refused against the older quarantined copies
     * (2026-10-13). Only the round's own cut may replace those, and a failed run cannot be cut.
     * A run that failed earlier, or after a round that cut its media, stays out.
     */
    private function failedAfterItsDetectionFinishedByARound(MediaProcessingLog $run): bool
    {
        $stamps = $run->corpusRerunStamps();
        $latest = $stamps === [] ? null : $stamps[count($stamps) - 1];

        return $run->status === ProcessingStatus::Failed
            && ($latest['media'] ?? null) === RedetectForCorpusRerun::MEDIA_DEFERRED
            && ($latest['media_recorded_at'] ?? null) !== null;
    }

    /** The jobs that finish a round's cut after its media is recorded, ending in its promotion. */
    private const array CUT_TAIL_JOBS = [
        PrepareSectionPublicationCandidates::class,
        PublishApprovedServiceSection::class,
        PromoteHistoricAssets::class,
    ];

    /**
     * Whether a round cut the run's media and then failed before that cut was promoted.
     *
     * A run cut by its round normally had that cut promoted by the same round, so a later failure
     * leaves it out. Canary 991 (2026-12-05) failed in promotion itself, on a stale record of a
     * talk's file; 981 failed preparing its candidates on a clip read short, and 1313/1314 publishing
     * a talk whose title was taken as its filetype (12-07). Their cuts were never promoted, and only
     * a fresh cut can settle their custody. The evidence is failed jobs of the cut's own tail naming
     * the run, after the latest round recorded its media; any other failed job, or none, keeps the
     * run out.
     */
    private function failedFinishingItsRoundsCut(MediaProcessingLog $run): bool
    {
        $stamps = $run->corpusRerunStamps();
        $latest = $stamps === [] ? null : $stamps[count($stamps) - 1];
        $recordedAt = $latest['media_recorded_at'] ?? null;

        if ($run->status !== ProcessingStatus::Failed
            || ($latest['media'] ?? null) !== 'extracted'
            || ! is_string($recordedAt)) {
            return false;
        }

        $failedJobs = DB::table('failed_jobs')
            ->where('failed_at', '>=', CarbonImmutable::parse($recordedAt)->utc()->format('Y-m-d H:i:s'))
            ->orderBy('id')
            ->get(['payload']);
        $names = [];

        foreach ($failedJobs as $job) {
            $payload = json_decode((string) $job->payload, true);

            if (in_array($run->id, QueuedRunJobs::runsNamedBy($payload), true)) {
                $names[] = is_array($payload) ? ($payload['displayName'] ?? null) : null;
            }
        }

        return $names !== [] && array_diff($names, self::CUT_TAIL_JOBS) === [];
    }

    /**
     * For a run a corpus re-run round parked on an unplaced content hold, the sections it named
     * that are still held; null for any other run that is not completed.
     *
     * @return list<int>|null
     */
    private function unplacedHoldsStillLive(MediaProcessingLog $run): ?array
    {
        $metadata = $run->processing_metadata?->toArray() ?? [];

        if ($run->status !== ProcessingStatus::Failed
            || $run->corpusRerunStamps() === []
            || data_get($metadata, 'manual_review.reason_code') !== 'unplaced_content_hold'
            || data_get($metadata, 'service_structure_proposal.refused_reason') !== 'unplaced_content_hold') {
            return null;
        }

        $sectionIds = array_values(array_filter((array) data_get($metadata, 'service_structure_proposal.unplaced_content_hold_section_ids', []), 'is_int'));

        return array_values(ServiceSection::query()
            ->whereKey($sectionIds)
            ->orderBy('id')
            ->get()
            ->filter(static function (ServiceSection $section): bool {
                $flags = $section->metadata?->toArray()['review_flags'] ?? [];

                return HoldSectionForContentReview::isHeld(is_array($flags) ? array_values(array_filter($flags, 'is_string')) : []);
            })
            ->map(static fn (ServiceSection $section): int => (int) $section->id)
            ->all());
    }
}
