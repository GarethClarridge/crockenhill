<?php

declare(strict_types=1);

namespace App\Services\Processing;

use App\Jobs\AnalyzeSegments;
use App\Jobs\AssessSermonVideoQuality;
use App\Jobs\ClassifyServiceAudio;
use App\Jobs\CleanupTemporaryFiles;
use App\Jobs\CreateSermonRecord;
use App\Jobs\CreateSermonTranscriptFromService;
use App\Jobs\DetectServiceStructure;
use App\Jobs\EnhanceAudio;
use App\Jobs\ExtendSongsOverOwnLyrics;
use App\Jobs\ExtractAudioFromVideo;
use App\Jobs\ExtractSermon;
use App\Jobs\GenerateRmsLog;
use App\Jobs\GenerateThumbnail;
use App\Jobs\IdentifySpeaker;
use App\Jobs\JoinRecordedParts;
use App\Jobs\MarkPlayedRecordings;
use App\Jobs\MatchSongsFromTranscript;
use App\Jobs\MergeSongContinuations;
use App\Jobs\PrepareSectionPublicationCandidates;
use App\Jobs\ProcessTranscriptWithAI;
use App\Jobs\ProjectLivestreamServiceStructure;
use App\Jobs\PromoteHistoricAssets;
use App\Jobs\ProposeSectionTalkTypes;
use App\Jobs\PublishWeeklySermon;
use App\Jobs\RecordCorpusRerunTranscription;
use App\Jobs\RecordDeferredCorpusRerunMedia;
use App\Jobs\SendCompletionNotification;
use App\Jobs\StoreSermonVideo;
use App\Jobs\SubmitToProcessing;
use App\Jobs\TranscribeAudio;
use App\Jobs\TranscribeFullService;
use App\Jobs\TranscribeOutputEdges;
use App\Jobs\ValidateAudioFile;
use App\Jobs\ValidateVideoFile;
use App\Models\MediaProcessingLog;
use App\Services\ChurchService\CueSafeExtractionPlan;
use App\Services\ChurchService\OutputEdges\OutputPasses\SongChangeDip;
use App\Services\ChurchService\OutputEdges\SpokenEnds\SermonBesideSong;
use App\Services\Sermon\BetterSermonRecording;

/**
 * The one list of steps for each kind of run, and the job chains made from it.
 *
 * {@see ProcessingPhaseRegistry} reads the progress of a run and the place to retry it from in the same
 * lists, so a job added here is complete: nothing else describes it (#1507).
 *
 * The livestream and auto-trim pipelines use the shared
 * full-service transcription and structure-detection seam.
 */
class ProcessingPipelineBuilder
{
    /**
     * Every job of a run in the order it works through them, whatever it does not need included.
     *
     * @param  string|null  $pipeline  The {@see MediaProcessingLog::processingPipelineProfile()} to list, when it is not the run's own
     * @return list<ProcessingPipelineStep>
     */
    public function stepsFor(MediaProcessingLog $log, ?string $pipeline = null): array
    {
        return match ($pipeline ?? $log->processingPipelineProfile()) {
            'audio' => $this->audioSteps($log),
            'video' => $this->directVideoSteps($log),
            'video_auto_trim' => $this->autoTrimVideoSteps($log),
            // A recording without sound cannot be cut, and building its chain says so; its progress is still shown.
            'livestream', 'service_audio' => $this->serviceSteps($log, hasVideo: $log->sourceCapabilities()?->hasAudio === false ? true : null),
            default => [],
        };
    }

    /**
     * Build job pipeline for audio processing
     *
     * @return list<object>
     */
    public function buildAudioPipeline(MediaProcessingLog $log): array
    {
        return self::jobsOf($this->audioSteps($log));
    }

    /**
     * Build job pipeline for direct video processing
     *
     * @return list<object>
     */
    public function buildDirectVideoPipeline(MediaProcessingLog $log): array
    {
        return self::jobsOf($this->directVideoSteps($log));
    }

    /**
     * Build job pipeline for sermon video uploads that should be auto-trimmed
     * before entering the standard sermon-processing flow.
     *
     * @return list<object>
     */
    public function buildAutoTrimVideoPipeline(MediaProcessingLog $log): array
    {
        return self::jobsOf($this->autoTrimVideoSteps($log));
    }

    /** @return list<ProcessingPipelineStep> */
    private function audioSteps(MediaProcessingLog $log): array
    {
        return [
            new ProcessingPipelineStep(new ValidateAudioFile($log), [
                'initiated_from_livestream' => 10,
                'audio_processing_initiated' => 10,
                'validating' => 15,
            ]),
            new ProcessingPipelineStep(new EnhanceAudio($log), resumesAfter: ['audio_validation_complete']),
            $this->sermonRecordStep($log),
            new ProcessingPipelineStep(new IdentifySpeaker($log)),
            new ProcessingPipelineStep(new TranscribeAudio($log), ['transcribing_audio' => 70]),
            new ProcessingPipelineStep(new ProcessTranscriptWithAI($log), ['analyzing_transcript' => 85]),
            ...$this->finishingSteps($log),
        ];
    }

    /** @return list<ProcessingPipelineStep> */
    private function directVideoSteps(MediaProcessingLog $log): array
    {
        return [
            $this->validateVideoStep($log),
            new ProcessingPipelineStep(new ExtractAudioFromVideo($log), ['extracting_audio' => 25], ['video_validation_complete']),
            new ProcessingPipelineStep(new EnhanceAudio($log), resumesAfter: ['audio_extraction_complete']),
            $this->sermonRecordStep($log),
            new ProcessingPipelineStep(new IdentifySpeaker($log)),
            new ProcessingPipelineStep(new TranscribeAudio($log), ['transcribing_audio' => 70]),
            new ProcessingPipelineStep(new ProcessTranscriptWithAI($log), ['analyzing_transcript' => 85]),
            ...$this->sermonVideoSteps($log),
            ...$this->finishingSteps($log),
        ];
    }

    /** @return list<ProcessingPipelineStep> */
    private function autoTrimVideoSteps(MediaProcessingLog $log): array
    {
        return [
            $this->validateVideoStep($log),
            new ProcessingPipelineStep(new GenerateRmsLog($log), ['rms_generation' => 20], ['video_validation_complete']),
            $this->analyzeSegmentsStep($log),
            new ProcessingPipelineStep(new TranscribeFullService($log), ['transcribe_full_service' => null], ['segmenting']),
            new ProcessingPipelineStep(new ClassifyServiceAudio($log), ['classify_service_audio' => null]),
            new ProcessingPipelineStep(new DetectServiceStructure($log), ['detect_service_structure' => null]),
            ...$this->cuttingSteps($log),
            // This chain does not enhance audio; a run an older release left at that step resumes here.
            $this->sermonRecordStep($log, ['audio_enhancement' => null]),
            new ProcessingPipelineStep(new IdentifySpeaker($log)),
            $this->sermonTranscriptStep($log),
            new ProcessingPipelineStep(new ProcessTranscriptWithAI($log), ['analyzing_transcript' => 85]),
            ...$this->sermonVideoSteps($log),
            ...$this->finishingSteps($log),
        ];
    }

    /**
     * Jobs to run in parallel at the start of the livestream pipeline.
     *
     * @return non-empty-list<object>
     */
    public function buildLivestreamParallelJobs(MediaProcessingLog $log, bool $resuming = false): array
    {
        return [$this->serviceSoundLevelsStep($log, $resuming)->job];
    }

    /**
     * Sequential jobs that run after the parallel phase completes, as {@see self::serviceSteps()} lists them.
     *
     * @return non-empty-list<object>
     */
    public function buildLivestreamChainJobs(MediaProcessingLog $log, bool $resuming = false): array
    {
        return self::jobsOf($this->serviceSteps($log, $resuming));
    }

    /**
     * A whole service, recorded as video or as sound only.
     *
     * **Which step owns a song's bounds.** Three layers in turn, each reading evidence the one before did not have:
     *
     *  1. Detection ({@see DetectServiceStructure}) decides which stretch of the recording is which item, from the
     *     transcript, the sound levels and the audio timeline. It may add, remove, retype and move any section. What it
     *     decided is banked on the run as `service_structure`, and is not rewritten by the layers below.
     *  2. The jobs after the first projection correct a song's extent, once song matching has named it.
     *     {@see MergeSongContinuations} joins a song split in two. {@see ExtendSongsOverOwnLyrics} moves an edge out over
     *     the song's own lyrics in the transcript, then a start back over the music or quiet singing that opens it. They
     *     move song rows only, never a neighbour, and leave a section an operator has decided alone. The rows can then
     *     differ from the banked structure, so whatever reads the two together must check that they still agree.
     *  3. The cut planner ({@see CueSafeExtractionPlan}) places the exact cut of each output, from decoded words, sound
     *     levels, separated voice and held notes ({@see TranscribeOutputEdges} gathers them). It moves no row: a cut is
     *     recorded on the clip, and two outputs may overlap.
     *
     * Two of the planner's rules act like corrections of what layer 1 decided. {@see SongChangeDip} moves the change
     * between two songs by 5 s or more where the transcript broke down across it, and {@see SermonBesideSong} leaves out a
     * sermon's trailing part when the sermon is found to end before it. The rows keep detection's bounds in both.
     * Whether either belongs in an earlier layer has not been decided.
     *
     * @return non-empty-list<ProcessingPipelineStep>
     */
    private function serviceSteps(MediaProcessingLog $log, bool $resuming = false, ?bool $hasVideo = null): array
    {
        $hasVideo ??= app(RequiredMediaOutputs::class)->requiresMainVideo($log);

        return [
            // Both run before the chain. A run stopped at either starts again, which joins first.
            new ProcessingPipelineStep(new JoinRecordedParts($log), ['joining_recorded_parts' => 8], inChain: false),
            $this->serviceSoundLevelsStep($log, $resuming),
            $this->analyzeSegmentsStep($log),
            new ProcessingPipelineStep(new TranscribeFullService($log, $resuming), ['transcribe_full_service' => null], ['segmenting']),
            new ProcessingPipelineStep(new ClassifyServiceAudio($log, $resuming), ['classify_service_audio' => null]),
            new ProcessingPipelineStep(new DetectServiceStructure($log), ['detect_service_structure' => null]),
            // Provisional: song matching has not run, so this pass can only anchor
            // on automated title text and its merge findings are working guesses.
            // It has to run here because SongContinuationMerger reads
            // church_service_item_id to decide what it may absorb.
            new ProcessingPipelineStep(new ProjectLivestreamServiceStructure($log, refining: false), ['project_livestream_service_structure' => null]),
            new ProcessingPipelineStep(new MatchSongsFromTranscript($log), ['match_songs_from_transcript' => null]),
            new ProcessingPipelineStep(new MergeSongContinuations($log)),
            // Needs both songs' identities settled, and runs before any clip is cut.
            new ProcessingPipelineStep(new ExtendSongsOverOwnLyrics($log)),
            // Refining: catalogue songs are resolved and continuations have
            // settled, so this pass can anchor on song identity — and it is the
            // one that reports on the quality of the merge.
            new ProcessingPipelineStep(new ProjectLivestreamServiceStructure($log, refining: true)),
            // Song edges have settled; a played recording is marked before any clip is cut (S18).
            new ProcessingPipelineStep(new MarkPlayedRecordings($log)),
            ...$this->cuttingSteps($log),
            new ProcessingPipelineStep(new SubmitToProcessing($log), ['sermon_submitted' => null, 'sermon_creation' => 60], resetScope: 'submit_to_processing'),
            // The sermon's video goes to permanent storage before anything reads, publishes or deletes it, and a run
            // that cannot store it stops there. A sermon cut as audio has none to store.
            new ProcessingPipelineStep(new StoreSermonVideo($log), inChain: $hasVideo),
            // No EnhanceAudio: only TranscribeAudio reads its output, and the sermon's transcript
            // comes from the service transcript here. `transcription` is written once the sermon is made
            // and its video stored.
            new ProcessingPipelineStep(new IdentifySpeaker($log), resumesAfter: ['transcription']),
            $this->sermonTranscriptStep($log),
            new ProcessingPipelineStep(new ProcessTranscriptWithAI($log), ['analyzing_transcript' => 85]),
            ...$this->sermonVideoSteps($log, $hasVideo),
            new ProcessingPipelineStep(new PrepareSectionPublicationCandidates($log), ['preparing_section_publication_candidates' => 84]),
            ...$this->finishingSteps($log),
        ];
    }

    /**
     * The corpus re-run's detection round (plan §4.0): the livestream chain up to the refining
     * projection, with no media cut.
     *
     * A detection round is re-run after every detector fix, and nothing it judges needs media,
     * so cutting clips each round would only produce work the next round throws away.
     * {@see RecordDeferredCorpusRerunMedia} records what would be cut instead, and cleanup
     * completes the run. The media is cut once, on the frozen commit, by re-extraction
     * ({@see ProcessingRunOrchestrator::reExtract()}).
     *
     * Nor does it promote. Media an earlier cut left in staging is exactly what this round's cut
     * will replace, and only that cut carries the authority to replace a quarantined copy
     * ({@see MediaProcessingLog::authoriseVideoReplacementOnPromotion()}); promoting it here
     * could only be refused against the older copy, failing a run whose detection succeeded and
     * so barring it from the cut that would have settled both (run 946 and 14 others,
     * 2026-10-13).
     *
     * Sliced from the full chain rather than listed, so the two can never disagree on the jobs
     * a re-detection's offset counts over.
     *
     * @return non-empty-list<object>
     */
    public function buildLivestreamDetectionOnlyChainJobs(MediaProcessingLog $log, bool $resuming = false): array
    {
        $jobs = $this->buildLivestreamChainJobs($log, $resuming);

        return [
            ...array_slice($jobs, 0, self::offsetOf(TranscribeOutputEdges::class, $jobs)),
            new RecordDeferredCorpusRerunMedia($log),
            new CleanupTemporaryFiles($log),
        ];
    }

    /**
     * The corpus re-run's Tier A round (plan §4.0; operator, 2026-10-01): transcribe afresh and
     * stop before detection.
     *
     * The run then joins a Tier B round on whichever commit is frozen, so a rule commit never
     * throws away a Tier A detection. The recording is unchanged, so its RMS log
     * ({@see self::buildLivestreamTranscriptionOnlyParallelJobs()}) and audio timeline are reused:
     * measuring them again would only occupy the ffmpeg worker the cuts need.
     * {@see RecordCorpusRerunTranscription} records the text written, and cleanup completes the
     * run; like the detection round, it cuts nothing, so it promotes nothing.
     *
     * @return non-empty-list<object>
     */
    public function buildLivestreamTranscriptionOnlyChainJobs(MediaProcessingLog $log): array
    {
        return [
            new AnalyzeSegments($log),
            new TranscribeFullService($log),
            new ClassifyServiceAudio($log, mayReuseRecordedTimeline: true),
            new RecordCorpusRerunTranscription($log),
            new CleanupTemporaryFiles($log),
        ];
    }

    /**
     * The parallel phase of {@see self::buildLivestreamTranscriptionOnlyChainJobs()}.
     *
     * @return non-empty-list<object>
     */
    public function buildLivestreamTranscriptionOnlyParallelJobs(MediaProcessingLog $log): array
    {
        return [new GenerateRmsLog($log, mayReuseRecordedRmsLog: true)];
    }

    /**
     * Resume chain for livestream runs after manual sermon segment confirmation.
     * The whole chain from naming the kinds of talk on; everything before it has been done.
     *
     * @return non-empty-list<object>
     */
    public function buildLivestreamPostReviewChainJobs(MediaProcessingLog $log): array
    {
        return self::jobsFrom(ProposeSectionTalkTypes::class, $this->buildLivestreamChainJobs($log));
    }

    /**
     * Resume chain for auto-trimmed video runs after manual sermon segment confirmation.
     *
     * @return non-empty-list<object>
     */
    public function buildAutoTrimVideoPostReviewChainJobs(MediaProcessingLog $log): array
    {
        return self::jobsFrom(ProposeSectionTalkTypes::class, $this->buildAutoTrimVideoPipeline($log));
    }

    /**
     * The tail a run takes when it makes no sermon of its own: its service genuinely held none
     * (D1, 2026-09-03), or a better recording of the service already holds it
     * ({@see BetterSermonRecording}).
     *
     * Everything sermon-shaped between extraction and notification is inapplicable, not skipped.
     * The run's songs and talks are still the service's, so their clips are prepared under the
     * checks any other service meets (#1505: run 978's "Amazing Grace" was matched and never cut).
     * The custody transition then runs in full, and cleanup marks the run completed: it produced a
     * real service, just not a sermon.
     *
     * The jobs keep the order they have in the main chain, because a retry resumes that chain from
     * the step this one stopped at.
     *
     * @return non-empty-list<object>
     */
    public function buildServiceWithoutOwnSermonChainJobs(MediaProcessingLog $log): array
    {
        $steps = array_filter(
            $this->serviceSteps($log),
            static fn (ProcessingPipelineStep $step): bool => ! $step->job instanceof PublishWeeklySermon,
        );

        return self::jobsFrom(PrepareSectionPublicationCandidates::class, self::jobsOf(array_values($steps)));
    }

    /** The sound levels of a whole service are measured before its chain starts. */
    private function serviceSoundLevelsStep(MediaProcessingLog $log, bool $resuming): ProcessingPipelineStep
    {
        return new ProcessingPipelineStep(
            new GenerateRmsLog($log, $resuming),
            ['livestream_processing_initiated' => 10, 'rms_generation' => 20],
            inChain: false,
        );
    }

    private function validateVideoStep(MediaProcessingLog $log): ProcessingPipelineStep
    {
        return new ProcessingPipelineStep(new ValidateVideoFile($log), ['video_processing_initiated' => 10, 'validating' => 15]);
    }

    private function analyzeSegmentsStep(MediaProcessingLog $log): ProcessingPipelineStep
    {
        return new ProcessingPipelineStep(
            new AnalyzeSegments($log),
            ['segmentation' => 30, 'analyzing_segments' => 40],
            resetScope: 'analyze_segments',
        );
    }

    /**
     * From the kinds of talk to the sermon's own file.
     *
     * @return list<ProcessingPipelineStep>
     */
    private function cuttingSteps(MediaProcessingLog $log): array
    {
        return [
            new ProcessingPipelineStep(new ProposeSectionTalkTypes($log), ['propose_section_talk_types' => null]),
            new ProcessingPipelineStep(new TranscribeOutputEdges($log), ['transcribe_output_edges' => null]),
            // The cut is recorded before its last checks, so a run stopped once it is complete is cut again.
            new ProcessingPipelineStep(new ExtractSermon($log), ['manual_review_required' => null, 'extraction' => 57], ['extraction_complete']),
        ];
    }

    /** @param array<string, int|null> $alsoUnder */
    private function sermonRecordStep(MediaProcessingLog $log, array $alsoUnder = []): ProcessingPipelineStep
    {
        return new ProcessingPipelineStep(
            new CreateSermonRecord($log),
            [...$alsoUnder, 'sermon_creation' => 60],
            ['audio_enhancement_complete', 'audio_enhancement_skipped', 'creating_sermon_record_failed'],
        );
    }

    private function sermonTranscriptStep(MediaProcessingLog $log): ProcessingPipelineStep
    {
        return new ProcessingPipelineStep(new CreateSermonTranscriptFromService($log), ['transcribing_audio' => 70], ['creating_sermon_transcript']);
    }

    /**
     * The jobs that read the sermon's picture: quality assessment and the frame thumbnail.
     * A sermon cut as audio has neither to read; it takes the presentation fallback.
     *
     * @return list<ProcessingPipelineStep>
     */
    private function sermonVideoSteps(MediaProcessingLog $log, bool $hasVideo = true): array
    {
        return [
            new ProcessingPipelineStep(new AssessSermonVideoQuality($log), ['assessing_video_quality' => 87], inChain: $hasVideo),
            new ProcessingPipelineStep(new GenerateThumbnail($log), ['generating_thumbnail' => 89], inChain: $hasVideo),
        ];
    }

    /**
     * G18: a weekly run ends by publishing its sermon unless a check holds it
     * ({@see PublishWeeklySermon}). A historic run omits that job; its sermon is released by the
     * release path.
     *
     * @return list<ProcessingPipelineStep>
     */
    private function finishingSteps(MediaProcessingLog $log): array
    {
        return [
            new ProcessingPipelineStep(new PublishWeeklySermon($log), [PublishWeeklySermon::STEP => 91], inChain: $log->historic_import_operation_id === null),
            new ProcessingPipelineStep(new SendCompletionNotification($log), ['sending_notification' => 92, 'notification_sent' => 92]),
            new ProcessingPipelineStep(new PromoteHistoricAssets($log), ['promoting_historic_assets' => 94]),
            new ProcessingPipelineStep(new CleanupTemporaryFiles($log), ['cleanup' => 95]),
        ];
    }

    /**
     * @param  list<ProcessingPipelineStep>  $steps
     * @return non-empty-list<object>
     */
    private static function jobsOf(array $steps): array
    {
        $jobs = [];

        foreach ($steps as $step) {
            if ($step->inChain) {
                $jobs[] = $step->job;
            }
        }

        return $jobs === [] ? throw new \LogicException('A run must have at least one job.') : $jobs;
    }

    /**
     * @param  class-string  $first
     * @param  list<object>  $jobs
     * @return non-empty-list<object>
     */
    private static function jobsFrom(string $first, array $jobs): array
    {
        $rest = array_slice($jobs, self::offsetOf($first, $jobs));

        return $rest === [] ? throw new \LogicException("Nothing follows {$first}.") : $rest;
    }

    /**
     * @param  class-string  $class
     * @param  list<object>  $jobs
     */
    private static function offsetOf(string $class, array $jobs): int
    {
        $offset = array_search($class, array_map(static fn (object $job): string => $job::class, $jobs), true);

        return is_int($offset) ? $offset : throw new \LogicException("The chain has no {$class}.");
    }
}
