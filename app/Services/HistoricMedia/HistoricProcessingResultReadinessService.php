<?php

declare(strict_types=1);

namespace App\Services\HistoricMedia;

use App\Data\HistoricProcessingResultReadiness;
use App\Data\ServiceSermonAbsence;
use App\Enums\MediaOutputKind;
use App\Enums\ProcessingStatus;
use App\Enums\SermonService;
use App\Enums\ServiceSectionPublicationStatus;
use App\Enums\ServiceSectionType;
use App\Jobs\AnalyzeSegments;
use App\Jobs\StoreSermonVideo;
use App\Models\HistoricImportNestedJob;
use App\Models\MediaProcessingLog;
use App\Models\Sermon;
use App\Models\ServiceSection;
use App\Models\SongVideo;
use App\Services\Media\Audio\ServiceArtifactStorage;
use App\Services\Processing\RequiredMediaOutputs;
use App\Services\Sermon\SermonExposurePolicy;
use Illuminate\Support\Facades\Bus;
use Throwable;

class HistoricProcessingResultReadinessService
{
    public function __construct(
        private readonly HistoricProcessingResultInventory $inventory,
    ) {}

    public function audit(MediaProcessingLog $processingLog, ?string $expectedLogicalHash = null): HistoricProcessingResultReadiness
    {
        $processingLog->loadMissing(['sermon', 'processingSteps', 'serviceSections.publishedSermon']);

        // An excluded run (a rehearsal, a private occasion) is never exported, so nothing else about it is asked.
        // R2: a silent run that keeps a confirmed sermon without a recording exports that record, and is
        // audited like any other; an unconfirmed silent source stays excluded.
        if ($processingLog->isExcluded() && ! $this->keepsConfirmedSilentSermon($processingLog)) {
            $reason = $processingLog->processing_metadata?->toArray()['exclusion']['reason'] ?? 'no reason recorded';

            return new HistoricProcessingResultReadiness(
                ready: false,
                reasons: ['Processing run is excluded ('.$reason.'); it is not exported.'],
                logicalHash: null,
            );
        }

        // A retired run's result is withdrawn the same way (937, a dead duplicate of 938): another run
        // carries its service, so its own unfinished work is owed by nobody. One still holding the
        // sermon a fuller recording adopted exports that sermon and is audited as usual.
        if ($processingLog->isRetired() && ! $processingLog->holdsAdoptedSermon()) {
            $supersededBy = $processingLog->superseded_by_processing_log_id === null
                ? 'superseded'
                : "superseded by run {$processingLog->superseded_by_processing_log_id}";

            return new HistoricProcessingResultReadiness(
                ready: false,
                reasons: ["Processing run is retired ({$supersededBy}); it is not exported."],
                logicalHash: null,
            );
        }

        $reasons = [];

        if ($processingLog->status !== ProcessingStatus::Completed) {
            $reasons[] = "Processing run is {$processingLog->status->value}, not completed.";
        }

        $this->auditHistoricQueueState($processingLog, $reasons);
        $this->auditNestedJobs($processingLog, $reasons);

        if ($processingLog->processingSteps->contains(
            fn ($step): bool => in_array($step->status, [
                ProcessingStatus::Pending,
                ProcessingStatus::Started,
                ProcessingStatus::Processing,
                ProcessingStatus::Failed,
                ProcessingStatus::Cancelled,
            ], true),
        )) {
            $reasons[] = 'Processing history contains active or failed work.';
        }

        $sermon = $processingLog->sermon;

        if ($sermon === null) {
            // A run that adopted a better recording's sermon publishes none; the holder's run does. Nor does a service
            // a person has confirmed held none: its songs may be all it has (#1505).
            if (! $processingLog->adoptedSermon() instanceof Sermon
                && ! $this->hasPublishedRecordedTalk($processingLog)
                && ! $this->confirmedToHaveHeldNoSermon($processingLog)) {
                $reasons[] = 'Main sermon publication is missing.';
            }
        } else {
            foreach ($this->requiredMainSermonAttributes($processingLog, $sermon) as $attribute) {
                if (blank($sermon->getAttribute($attribute))) {
                    $reasons[] = "Main sermon {$attribute} is missing.";
                }
            }
        }

        $this->auditScripturePassageOutcomes($processingLog, $reasons);

        $artifacts = $processingLog->processing_metadata?->toArray()['service_artifacts'] ?? [];

        if (! is_array($artifacts) || $artifacts === []) {
            $reasons[] = 'Durable service artifact manifest is missing.';
        } else {
            $this->auditArtifactFoldering($artifacts, $reasons);
        }

        foreach ($processingLog->serviceSections as $section) {
            $this->auditSection($section, $reasons);
        }

        $logicalHash = null;

        try {
            $logicalHash = $this->inventory->build($processingLog)['logical_hash'];
        } catch (Throwable $exception) {
            $reasons[] = $exception->getMessage();
        }

        if ($expectedLogicalHash !== null && $logicalHash !== $expectedLogicalHash) {
            $reasons[] = 'Durable processing output changed between readiness reads.';
        }

        return new HistoricProcessingResultReadiness(
            ready: $reasons === [],
            reasons: array_values(array_unique($reasons)),
            logicalHash: $logicalHash,
        );
    }

    private function confirmedToHaveHeldNoSermon(MediaProcessingLog $run): bool
    {
        return $run->assertedSermonAbsence() instanceof ServiceSermonAbsence && ! $run->assertsUnconfirmedSermonAbsence();
    }

    private function hasPublishedRecordedTalk(MediaProcessingLog $run): bool
    {
        return $run->serviceSections->contains(function (ServiceSection $section): bool {
            $talk = $section->publishedSermon;

            return $section->section_type === ServiceSectionType::ShortTalk
                && $section->publication_status === ServiceSectionPublicationStatus::Published
                && ! $section->needs_manual_review
                && $talk instanceof Sermon
                && ! $talk->content_type->isSermon()
                && $section->publicationTalkType() === $talk->content_type
                && (filled($talk->audio_file_path) || filled($talk->video_file_path));
        });
    }

    /**
     * Whether a run excluded for exact silence still carries the confirmed sermon it recorded
     * without a recording ({@see AnalyzeSegments::keepConfirmedSermonRecord()}).
     */
    private function keepsConfirmedSilentSermon(MediaProcessingLog $processingLog): bool
    {
        return $processingLog->isExcludedSilentAudio()
            && $processingLog->sermon instanceof Sermon
            && $processingLog->sermon->hasNoRecording();
    }

    /**
     * The main sermon's required outputs, from the kind it was cut as.
     *
     * Every cut has its MP3 and transcript. A video cut also has its video and, unless it
     * waits for release (ruling P2: GenerateThumbnail skips a sermon whose video may not be
     * shown, so its absence is the deferral, not missing work), its frame thumbnail. A sermon
     * cut as audio has no frame to grab and takes the presentation fallback.
     *
     * @return list<string>
     */
    private function requiredMainSermonAttributes(MediaProcessingLog $processingLog, Sermon $sermon): array
    {
        // R2: a confirmed sermon kept without a usable recording owes no media at all.
        if ($sermon->hasNoRecording()) {
            return [];
        }

        $outputs = app(RequiredMediaOutputs::class);

        if (! $outputs->mainOutputKind($processingLog)->hasVideo()) {
            return ['audio_file_path', 'transcript_file_path'];
        }

        $thumbnailDeferred = $sermon->hasVideo() && ! app(SermonExposurePolicy::class)->shouldGenerateVideoThumbnail($sermon);

        return $thumbnailDeferred
            ? ['video_file_path', 'audio_file_path', 'transcript_file_path']
            : ['video_file_path', 'audio_file_path', 'transcript_file_path', 'thumbnail_file_path'];
    }

    /**
     * Artifacts written under the unresolved-date fallback are durable but not findable.
     *
     * {@see ServiceArtifactStorage::basePath()} folders every artifact under the run's
     * `extracted_date`, falling back to {@see ServiceArtifactStorage::UNRESOLVED_DATE}
     * when the log cannot supply one. The fallback rightly keeps a write from failing
     * for a one-off replay driven by a synthetic processing id, but across a bounded
     * corpus pass it collapses every identity into one flat folder whose only
     * identifying signal is the processing id. Failing the first identity of a pass is
     * cheap; discovering it once a whole round has landed is not.
     *
     * Only the date is checked. `other` is a legitimate {@see SermonService}
     * case, so the service segment cannot distinguish a real value from the fallback.
     *
     * @param  array<int|string, mixed>  $artifacts
     * @param  list<string>  $reasons
     */
    private function auditArtifactFoldering(array $artifacts, array &$reasons): void
    {
        $fallbackSegment = '/'.ServiceArtifactStorage::UNRESOLVED_DATE.'/';

        foreach ($artifacts as $artifact) {
            if (! is_array($artifact)) {
                continue;
            }

            $path = $artifact['path'] ?? null;

            if (is_string($path) && str_contains($path, $fallbackSegment)) {
                $reasons[] = 'Durable service artifacts are stored under the unresolved-date fallback.';

                return;
            }
        }
    }

    /** @param list<string> $reasons */
    private function auditScripturePassageOutcomes(MediaProcessingLog $processingLog, array &$reasons): void
    {
        $metadata = $processingLog->processing_metadata?->toArray() ?? [];
        $historicImport = $metadata['historic_import'] ?? null;

        if (! is_array($historicImport) || ! is_string($historicImport['job_key'] ?? null)) {
            return;
        }

        $outcomes = is_array($historicImport['scripture_passage_outcomes'] ?? null)
            ? $historicImport['scripture_passage_outcomes']
            : [];
        $sermons = collect([$processingLog->sermon])
            ->merge($processingLog->serviceSections->pluck('publishedSermon'))
            ->filter()
            ->unique('id');

        foreach ($sermons as $publication) {
            if (blank($publication->reference) || $publication->scripture_passage_id !== null) {
                continue;
            }

            $outcome = $outcomes[$publication->slug] ?? null;
            $reason = is_array($outcome) ? ($outcome['reason'] ?? null) : null;

            if (! is_array($outcome)
                || ($outcome['status'] ?? null) !== 'approved_absent'
                || ! in_array($reason, ['api_disabled', 'budget_exhausted', 'not_found', 'source_has_no_passage'], true)) {
                $reasons[] = "Publication {$publication->slug} has unsettled Scripture Passage enrichment.";
            }
        }
    }

    /** @param list<string> $reasons */
    private function auditSection(ServiceSection $section, array &$reasons): void
    {
        if (in_array($section->publication_status, [
            ServiceSectionPublicationStatus::PendingApproval,
            ServiceSectionPublicationStatus::Approved,
        ], true)) {
            $reasons[] = "Section {$section->section_order} has an unsettled publication decision.";
        }

        if (
            in_array($section->section_type, [ServiceSectionType::Sermon, ServiceSectionType::ShortTalk], true)
            && $section->publication_status === ServiceSectionPublicationStatus::Published
            && $section->published_sermon_id === null
        ) {
            $reasons[] = "Section {$section->section_order} is published without its sermon record.";
        }

        if (
            $section->section_type === ServiceSectionType::Song
            && $section->publication_status === ServiceSectionPublicationStatus::Published
            && ! SongVideo::query()
                ->where('service_section_id', $section->id)
                ->where('media_kind', $section->outputMediaKind()->value)
                ->exists()
        ) {
            $reasons[] = $section->outputMediaKind() === MediaOutputKind::Audio
                ? "Song section {$section->section_order} is published without its audio clip."
                : "Song section {$section->section_order} is published without a song video.";
        }
    }

    /** @param list<string> $reasons */
    private function auditHistoricQueueState(MediaProcessingLog $processingLog, array &$reasons): void
    {
        $metadata = $processingLog->processing_metadata?->toArray() ?? [];
        $historicImport = $metadata['historic_import'] ?? null;

        if (! is_array($historicImport) || ! is_string($historicImport['job_key'] ?? null)) {
            return;
        }

        $queue = $historicImport['queue'] ?? null;

        if (! is_array($queue)) {
            $reasons[] = 'Historic queue dispatch identity is missing.';

            return;
        }

        /**
         * This proves the chain was dispatched, not that it finished — the step
         * checks above are what prove completion. Both are needed: a run whose
         * chain was never dispatched has no failed steps to find.
         */
        if (! is_string($queue['main_chain_id'] ?? null) || ! is_string($queue['main_chain_dispatched_at'] ?? null)) {
            $reasons[] = 'Historic main processing chain was never dispatched.';
        }

        $fanOutBatchId = $queue['fan_out_batch_id'] ?? null;

        if (! is_string($fanOutBatchId) || $fanOutBatchId === '') {
            return;
        }

        $batch = Bus::findBatch($fanOutBatchId);

        if ($batch === null) {
            $reasons[] = 'Historic fan-out batch record is unavailable.';

            return;
        }

        if (! $batch->finished()) {
            $reasons[] = 'Historic fan-out work has not settled.';
        }

        if ($batch->cancelled()) {
            $reasons[] = 'Historic fan-out batch was cancelled.';
        }

        if ($batch->hasFailures()) {
            $reasons[] = 'Historic fan-out batch has failed jobs.';
        }
    }

    /** @param list<string> $reasons */
    private function auditNestedJobs(MediaProcessingLog $processingLog, array &$reasons): void
    {
        if ($processingLog->historic_import_operation_id === null) {
            return;
        }

        $unsettled = HistoricImportNestedJob::query()
            ->where('historic_import_operation_id', $processingLog->historic_import_operation_id)
            ->where('media_processing_log_id', $processingLog->id)
            ->where('state', '!=', 'completed')
            ->get(['job_key', 'job_type', 'state']);

        $storage = $unsettled
            ->filter(static fn (HistoricImportNestedJob $job): bool => $job->job_type === StoreSermonVideo::class)
            ->map(static fn (HistoricImportNestedJob $job): string => $job->job_key.' (state: '.$job->state.')')
            ->all();
        $publication = $unsettled
            ->reject(static fn (HistoricImportNestedJob $job): bool => $job->job_type === StoreSermonVideo::class)
            ->map(static fn (HistoricImportNestedJob $job): string => $job->job_key.' (state: '.$job->state.')')
            ->all();

        if ($storage !== []) {
            $reasons[] = 'Historic sermon video storage is not terminal-complete: '.implode(', ', $storage).'.';
        }

        if ($publication !== []) {
            $reasons[] = 'Historic nested publication work is not terminal-complete: '.implode(', ', $publication).'.';
        }
    }
}
