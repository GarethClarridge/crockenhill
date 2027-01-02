<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Actions\FlagPublishedReferenceContradictsSermon;
use App\Actions\HoldSermonFiledUnderAPassageNotHeard;
use App\Actions\HoldSermonsSharingAudio;
use App\Actions\QueueScriptureEnrichment;
use App\Contracts\SermonAnalysisInterface;
use App\Data\SermonAnalysis;
use App\Enums\SermonReferenceProvenance;
use App\Enums\SermonTitleProvenance;
use App\Models\MediaProcessingLog;
use App\Models\Sermon;
use App\Services\Media\Audio\TranscriptStorageService;
use App\Services\Public\SermonRepository;
use App\Services\Sermon\SermonAnalysisService;
use App\Services\Sermon\SermonSeriesCorroboration;
use App\Services\Sermon\SermonSlugGenerator;
use App\Support\OpenAiTransientFailure;
use App\Support\PlaceholderSermonTitle;
use App\Support\SermonTitleCase;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class ProcessTranscriptWithAI extends ProcessingJob implements ShouldQueue
{
    use InteractsWithQueue, Queueable, SerializesModels;

    /**
     * The number of times the job may be attempted.
     */
    public int $tries = 3;

    /**
     * The maximum number of seconds the job can run.
     */
    public int $timeout = 600; // 10 minutes for AI analysis

    /**
     * Create a new job instance.
     */
    public function __construct(
        private MediaProcessingLog $processingLog,
    ) {}

    /**
     * Execute the job.
     */
    public function handle(
        SermonAnalysisInterface $analysisService,
        SermonRepository $sermonRepository,
        QueueScriptureEnrichment $queueScriptureEnrichment,
        FlagPublishedReferenceContradictsSermon $flagPublishedReferenceContradictsSermon,
        SermonSlugGenerator $sermonSlugGenerator,
        TranscriptStorageService $transcriptStorageService,
        HoldSermonsSharingAudio $holdSermonsSharingAudio,
        HoldSermonFiledUnderAPassageNotHeard $holdSermonFiledUnderAPassageNotHeard,
        SermonSeriesCorroboration $sermonSeriesCorroboration,
    ): void {
        try {
            Log::info('Starting AI transcript processing', [
                'processing_id' => $this->processingLog->processing_id,
            ]);

            if ($this->refreshAndCheckCancellation($this->processingLog, $this->job ?? null, $this->attempts())) {
                Log::info('AI processing job cancelled or log missing', ['processing_id' => $this->processingLog->processing_id]);

                return;
            }

            // Log step start and update processing log
            $this->logStepStart('analyzing', 'Starting AI analysis');
            $this->updateProcessingRunStep($this->processingLog, 'analyzing_transcript');

            // Get transcript
            $transcriptPath = $this->processingLog->transcript_file_path;
            if (empty($transcriptPath)) {
                throw new \Exception('No transcript path available');
            }

            $transcript = $this->loadTranscriptFromStorage($transcriptPath, $transcriptStorageService);
            if (empty($transcript)) {
                throw new \Exception('Transcript file is empty or unreadable');
            }

            Log::info('Processing transcript with AI', [
                'processing_id' => $this->processingLog->processing_id,
                'processing_type' => $this->processingLog->processing_type->value,
                'word_count' => str_word_count($transcript),
            ]);

            /**
             * A re-cut can move the sermon's edges without changing a word of it. The same
             * words need no second paid analysis, and a second one would only reword the
             * summary and points visitors read. Everything after this still runs.
             */
            $bankedAnalysis = $this->processingLog->bankedAnalysisOf($transcript);

            $analysis = $bankedAnalysis ?? $analysisService->analyzeSermon(
                $transcript,
                $sermonRepository->getExistingSeries(),
                $this->processingLog->processing_id,
            );

            if (! $analysis->hasValidTranscript()) {
                throw new \Exception('AI analysis produced invalid results');
            }

            // Store in processing log. A prior attempt on this same run may have
            // degraded to fallback analysis; a genuine analysis landing now means
            // that disposition no longer describes this run's current content.
            $this->processingLog->update(['ai_analysis' => $analysis, 'is_degraded_completion' => false]);

            /**
             * Record the transcript this analysis actually consumed — the text
             * read above, not whatever is on disk when someone later asks.
             * "The analysis job completed" and "the banked analysis describes
             * the transcript this run now holds" are different facts, and a
             * transcript repair separates them without touching either the
             * queue or the degraded flag. Freshness has to be readable from the
             * row, because an empty queue proves nothing about what ran.
             */
            $this->processingLog->recordAnalysedTranscript(
                MediaProcessingLog::hashTranscriptContent($transcript),
            );

            // Update sermon - preserve any existing curated content; only fill in missing fields with AI data.
            // The sermon may already have been created by a richer prior pipeline run (upsert enrichment),
            // so we treat non-null sermon fields as authoritative regardless of what ID3 tags say.
            $sermon = $this->processingLog->sermon;
            $updateData = [];

            if (! $sermon instanceof Sermon) {
                throw new \Exception("No sermon found for processing log: {$this->processingLog->processing_id}");
            }

            // Get ID3 metadata from processing log if available (still used as the primary non-AI source)
            $id3Metadata = $this->processingLog->processing_metadata?->id3Metadata;

            // Only update title when the incumbent's provenance permits it. A
            // valid ID3 title remains an independent authoritative source.
            $id3Title = $id3Metadata?->title;
            $hasValidId3Title = filled($id3Title) && ! $this->looksLikeFilename($id3Title);

            if (! $hasValidId3Title && $sermon->titleMayBeReplacedByAnalysis()) {
                $updateData['title'] = $analysis->title;
                $updateData['title_provenance'] = SermonTitleProvenance::AiAnalysis;

                // The placeholder title the pipeline created the record with also
                // produced the slug, so the public URL still reads
                // "evening-sermon-january-16-2022". Nothing has been publicised at
                // that URL yet — SendCompletionNotification runs later in the chain
                // — so carry the better title through to the slug as well.
                // A sermon that was already there before this run has a dated URL in the
                // world (a re-cut of a public sermon, Q3): it keeps it.
                if (! $this->isRecut($sermon)) {
                    $this->applyAiSlug($sermon, $analysis->title, $updateData, $sermonSlugGenerator);
                }
            }

            $analysisReference = null;

            // Only update reference if not already set on the sermon or in ID3 tags
            if ($sermon->referenceMayBeFilledByAnalysis() && blank($id3Metadata?->reference)) {
                $analysisReference = $analysis->reference;
                $updateData['reference'] = $analysisReference;
                $updateData['reference_provenance'] = SermonReferenceProvenance::AiAnalysis;
                // Clear any stale passage link so the old text is not shown while re-enrichment runs
                $updateData['scripture_passage_id'] = null;
            }

            // Only update series if not already set on the sermon or in ID3 tags
            if (blank($sermon->series) && blank($id3Metadata?->series)) {
                $this->applyAnalysisSeries(
                    $sermon,
                    $analysis->series,
                    $analysisReference ?? $sermon->reference,
                    $updateData,
                    $sermonSeriesCorroboration,
                );
            }

            // No human-edit path exists for these fields, so a sermon made by this run
            // takes them; one that was already there (Q3), or whose words have not
            // changed, keeps what it has and only fills what is missing.
            $keepsItsAnalysis = $bankedAnalysis !== null || $this->isRecut($sermon);

            if (! $keepsItsAnalysis || blank($sermon->summary)) {
                $updateData['summary'] = $analysis->summary;
            }

            if (! $keepsItsAnalysis || blank($sermon->points)) {
                $updateData['points'] = $analysis->points;
            }

            Log::info('Updating sermon with AI analysis', [
                'processing_id' => $this->processingLog->processing_id,
                'has_id3_metadata' => $id3Metadata !== null,
                'id3_fields_preserved' => $id3Metadata ? array_keys(array_filter($id3Metadata->toArray())) : [],
                'ai_fields_applied' => array_keys($updateData),
            ]);

            $sermon->update($updateData);

            // Dispatch scripture enrichment asynchronously after reference is persisted
            $queueScriptureEnrichment->dispatch($sermon->fresh() ?? $sermon);
            $flagPublishedReferenceContradictsSermon($this->processingLog->fresh() ?? $this->processingLog);
            $this->holdSuspectRecording($sermon->fresh() ?? $sermon, $analysis->reference, $transcript, $holdSermonsSharingAudio, $holdSermonFiledUnderAPassageNotHeard);

            // Update processing log and mark step as complete
            $this->updateProcessingRunStep($this->processingLog, 'ai_analysis_completed');
            $this->logStepComplete('analyzing', $bankedAnalysis === null
                ? 'AI analysis completed successfully'
                : 'Kept the analysis already made of these words');

            Log::info('AI analysis completed', [
                'processing_id' => $this->processingLog->processing_id,
                'title' => $analysis->title,
            ]);
        } catch (\Exception $e) {
            Log::error('Failed to process transcript with AI', [
                'processing_id' => $this->processingLog->processing_id,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            if ($this->shouldRetryBeforeDegrading($e)) {
                Log::warning('AI analysis failed transiently; retrying rather than degrading', [
                    'processing_id' => $this->processingLog->processing_id,
                    'attempt' => $this->attempts(),
                    'tries' => $this->tries,
                ]);

                throw $e;
            }

            // Try fallback
            $fallbackAnalysis = $this->createFallbackAnalysis($transcriptStorageService);
            if ($fallbackAnalysis) {
                // Marked with the fallback it describes, so a crash below cannot leave it
                // looking like a real analysis of this text.
                $this->processingLog->update(['ai_analysis' => $fallbackAnalysis, 'is_degraded_completion' => true]);

                // Update sermon if it exists. The fallback carries no real analysis —
                // its title is filename-derived and its other fields are empty — so it
                // may only fill gaps, never overwrite what a previous run or an editor
                // already produced. Without this the degraded path silently destroys
                // good data every time AI analysis fails on a re-run.
                $sermon = $this->processingLog->sermon;

                if ($sermon instanceof Sermon) {
                    $updateData = [];

                    // Get ID3 metadata from processing log if available
                    $id3Metadata = $this->processingLog->processing_metadata?->id3Metadata;

                    // Only update fields not set by ID3 tags OR if ID3 title looks like a filename
                    $id3Title = $id3Metadata?->title;
                    $hasValidId3Title = filled($id3Title)
                        && ! $this->looksLikeFilename($id3Title);

                    // A generated title must not be replaced by a fallback that
                    // yields nothing better ("17 55").
                    if (! $hasValidId3Title
                        && $sermon->titleMayBeReplacedByAnalysis()
                        && ! $this->looksLikeFilename($fallbackAnalysis->title)
                    ) {
                        $this->applyAiSlug($sermon, $fallbackAnalysis->title, $updateData, $sermonSlugGenerator);
                        $updateData['title'] = $fallbackAnalysis->title;
                        $updateData['title_provenance'] = SermonTitleProvenance::Generated;
                    }
                    if (blank($sermon->series) && blank($id3Metadata?->series)) {
                        $updateData['series'] = $fallbackAnalysis->series;
                    }
                    if ($sermon->referenceMayBeFilledByAnalysis() && blank($id3Metadata?->reference)) {
                        $updateData['reference'] = $fallbackAnalysis->reference;
                        $updateData['reference_provenance'] = SermonReferenceProvenance::Generated;
                        // Clear stale passage link so old text is not shown during re-enrichment
                        $updateData['scripture_passage_id'] = null;
                    }

                    if (blank($sermon->summary)) {
                        $updateData['summary'] = $fallbackAnalysis->summary;
                    }
                    if (blank($sermon->points)) {
                        $updateData['points'] = $fallbackAnalysis->points;
                    }

                    $sermon->update($updateData);

                    // Dispatch scripture enrichment for the fallback reference too
                    $queueScriptureEnrichment->dispatch($sermon->fresh() ?? $sermon);
                    $flagPublishedReferenceContradictsSermon($this->processingLog->fresh() ?? $this->processingLog);
                    $this->holdSuspectRecording($sermon->fresh() ?? $sermon, null, '', $holdSermonsSharingAudio, $holdSermonFiledUnderAPassageNotHeard);
                }

                $this->updateProcessingRunStep($this->processingLog, 'ai_analysis_fallback');
            } else {
                $this->logStepFailed('analyzing', $e->getMessage());
                throw $e;
            }
        }
    }

    /**
     * Video plan W19: the two checks that the audio is the sermon it is filed as. Both raise a hold
     * for the operator and withdraw nothing, and neither may fail the run: a check that cannot
     * be made is logged and leaves the sermon as it was.
     *
     * The audio check needs no analysis, so it runs on the degraded path too. The passage check
     * needs the analysis's own reference, which was derived from the transcript alone.
     */
    private function holdSuspectRecording(
        Sermon $sermon,
        ?string $heardReference,
        string $transcript,
        HoldSermonsSharingAudio $holdSermonsSharingAudio,
        HoldSermonFiledUnderAPassageNotHeard $holdSermonFiledUnderAPassageNotHeard,
    ): void {
        try {
            $holdSermonsSharingAudio($sermon);
        } catch (\Throwable $e) {
            Log::warning('Shared-audio check failed; the sermon is unchanged', [
                'processing_id' => $this->processingLog->processing_id,
                'sermon_id' => $sermon->id,
                'error' => $e->getMessage(),
            ]);
        }

        if ($heardReference === null) {
            return;
        }

        try {
            $holdSermonFiledUnderAPassageNotHeard($sermon->fresh() ?? $sermon, $heardReference, $transcript);
        } catch (\Throwable $e) {
            Log::warning('Filed-passage check failed; the sermon is unchanged', [
                'processing_id' => $this->processingLog->processing_id,
                'sermon_id' => $sermon->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Whether this failure has earned another attempt before the run degrades.
     *
     * `$tries` and {@see self::backoff()} were dead code until this existed: the catch above
     * degraded on the very first exception and never rethrew, so the queue saw a successful job and
     * the retry schedule never ran. On 2026-09-02 six runs met a provider refusal, each got exactly
     * one attempt lasting 12-18 seconds, and each banked empty analysis as a completed sermon —
     * output that reads as done and is therefore never retried by anyone.
     *
     * Only transient failures qualify. A malformed response or a validation refusal would fail
     * identically three times over, and the fallback is the right answer for those on the first
     * attempt. The chain is walked because the provider exception arrives wrapped
     * ({@see SermonAnalysisService::executeAiRequest()}).
     */
    private function shouldRetryBeforeDegrading(\Throwable $exception): bool
    {
        return $this->attempts() < $this->tries
            && OpenAiTransientFailure::isTransientInChain($exception);
    }

    private function createFallbackAnalysis(TranscriptStorageService $transcriptStorageService): ?SermonAnalysis
    {
        try {
            $fallbackTitle = $this->generateFallbackTitle();
            $transcript = null;

            // Only try to read transcript if path exists
            if ($this->processingLog->transcript_file_path) {
                $transcript = $this->loadTranscriptFromStorage($this->processingLog->transcript_file_path, $transcriptStorageService);
            }

            return SermonAnalysis::create(
                title: $fallbackTitle,
                series: null,
                reference: null,
                points: ['Main Message'],
                summary: null,
                transcript: $transcript ?? ''
            );
        } catch (\Exception $e) {
            return null;
        }
    }

    /**
     * A historic sermon's transcript is a promoted asset: once its run
     * completes, it moves out of `historic_staging` onto the sermon's own
     * `asset_disk` (e.g. `historic_quarantine`), and staging is cleaned up
     * behind it. The generic candidate disks below have no way to know a
     * per-operation quarantine disk name, so the owning sermon's disk must be
     * checked directly or a re-analysis of an already-completed run finds
     * nothing and wrongly degrades again.
     */
    private function loadTranscriptFromStorage(
        string $transcriptPath,
        TranscriptStorageService $transcriptStorageService,
    ): ?string {
        return $transcriptStorageService->readRecordedTranscript(
            $transcriptPath,
            $this->processingLog->sermon?->asset_disk,
            $this->processingLog->recordedTranscriptHash(),
        );
    }

    private function generateFallbackTitle(): string
    {
        $filename = pathinfo($this->processingLog->original_filename, PATHINFO_FILENAME);
        $title = preg_replace('/\d{4}[-_]\d{1,2}[-_]\d{1,2}/', '', $filename) ?? $filename;
        $title = preg_replace('/[-_]+/', ' ', $title) ?? $title;
        $title = trim($title);

        if (empty($title) || strlen($title) < 3) {
            return 'Sermon - '.($this->processingLog->created_at ?? now())->format('F j, Y');
        }

        return SermonTitleCase::fromFilename($title);
    }

    /**
     * A re-cut of a sermon that was already there before this run: its URL and
     * its analysis are already in the world.
     *
     * Not `isReExtraction()`: every first extraction is marked as one (there is
     * no stored video signature yet to match), and a re-extraction of this run's
     * own sermon is safe here anyway, since a title the analysis gave is never
     * replaced again ({@see Sermon::titleMayBeReplacedByAnalysis()}).
     */
    private function isRecut(Sermon $sermon): bool
    {
        return $sermon->predatesRun($this->processingLog);
    }

    /**
     * Re-slug a sermon whose placeholder title is being replaced by the AI title.
     *
     * Skipped when the current slug is not the machine-generated form of the
     * current title, which means someone chose it by hand and it must survive.
     *
     * @param  array<string, mixed>  $updateData
     */
    private function applyAiSlug(
        Sermon $sermon,
        string $aiTitle,
        array &$updateData,
        SermonSlugGenerator $slugGenerator,
    ): void {
        if (! $slugGenerator->isDerivedFrom($sermon->slug, $sermon->title)) {
            Log::info('Preserving hand-curated sermon slug despite AI title update', [
                'processing_id' => $this->processingLog->processing_id,
                'sermon_id' => $sermon->id,
                'slug' => $sermon->slug,
            ]);

            return;
        }

        $slug = $slugGenerator->generate($aiTitle, $sermon->id);

        if ($slug === $sermon->slug) {
            return;
        }

        Log::info('Re-slugging sermon from AI title', [
            'processing_id' => $this->processingLog->processing_id,
            'sermon_id' => $sermon->id,
            'old_slug' => $sermon->slug,
            'new_slug' => $slug,
        ]);

        $updateData['slug'] = $slug;
    }

    /**
     * Apply the analysed series, or hold it back for review.
     *
     * The model names a series from an undated list of every series it cannot
     * check, and the historic pilot showed it reaching: a September sermon joined
     * "Easter: Good Friday", and one on Genesis 44 joined "Abraham". A series
     * named after a Bible book can be checked against the sermon's own
     * reference, and on the pilot that test accepted every right answer and
     * refused every wrong one. Anything it cannot corroborate is recorded as a
     * suggestion instead of written to the sermon.
     *
     * Weekly runs are held the same way (2026-10-14). They were exempt on the
     * grounds that the model knows the series the church is currently preaching,
     * but it is given the same undated list on either path.
     *
     * @param  array<string, mixed>  $updateData
     */
    private function applyAnalysisSeries(
        Sermon $sermon,
        ?string $series,
        ?string $reference,
        array &$updateData,
        SermonSeriesCorroboration $sermonSeriesCorroboration,
    ): void {
        if ($series === null
            || $sermonSeriesCorroboration->corroborates($series, $reference)) {
            $updateData['series'] = $series;

            return;
        }

        Log::info('Holding an uncorroborated series for review', [
            'processing_id' => $this->processingLog->processing_id,
            'sermon_id' => $sermon->id,
            'suggested_series' => $series,
            'reference' => $reference,
        ]);

        $this->processingLog->writeProcessingMetadata(static fn (array $metadata): array => [
            ...$metadata,
            'sermon_series_suggestion' => [
                'series' => $series,
                'reference' => $reference,
                'reason' => 'not_corroborated_by_reference',
                'suggested_at' => now()->toISOString(),
            ],
        ]);
    }

    /**
     * Check if a string looks like a filename rather than a proper title.
     */
    private function looksLikeFilename(string $title): bool
    {
        return PlaceholderSermonTitle::matches($title);
    }

    protected function onJobFailure(\Throwable $exception): void
    {
        $this->initializeStepLogging($this->processingLog->processing_id);
        $this->logStepFailed('analyzing', $exception->getMessage());
    }

    /**
     * Calculate the number of seconds to wait before retrying the job.
     *
     * @return array<int, int>
     */
    public function backoff(): array
    {
        // Exponential backoff: 2 minutes, 5 minutes, 10 minutes
        return [120, 300, 600];
    }
}
