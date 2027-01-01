<?php

declare(strict_types=1);

namespace App\Services\Processing;

use App\Enums\MediaType;
use App\Enums\ProcessingIntent;
use App\Enums\ProcessingStep;
use App\Models\MediaProcessingLog;

/**
 * How far along a run is, and where a stopped one goes on from, read from the list of steps its own
 * chain is built from ({@see ProcessingPipelineBuilder::stepsFor()}).
 *
 * @phpstan-type ProcessingPhase array{step: string, job: class-string, job_offset: int|null, progress: int, reset_scope: string}
 * @phpstan-type RetryPlan array{action: string, pipeline?: string, job_offset?: int, reset_scope?: string}
 */
class ProcessingPhaseRegistry
{
    private const int UnknownProgress = 50;

    public function __construct(
        private readonly ProcessingPipelineBuilder $pipelineBuilder,
        private readonly ProcessingArtifactReuse $artifactReuse,
    ) {}

    /**
     * @return list<ProcessingPhase>
     */
    public function phasesForPipeline(string $pipeline): array
    {
        return $this->phasesOf($this->stepsForPipeline($pipeline));
    }

    public function progressForStep(?string $step, ?MediaType $mediaType = null): int
    {
        $step = $this->canonicalStep($step);

        if ($step === null) {
            return self::UnknownProgress;
        }

        $pipelines = ['audio', 'video', 'video_auto_trim', 'livestream'];

        if ($mediaType !== null) {
            $pipelines = array_values(array_unique([$this->pipelineForMediaType($mediaType), ...$pipelines]));
        }

        foreach ($pipelines as $pipeline) {
            foreach ($this->stepsForPipeline($pipeline) as $candidate) {
                if (isset($candidate->progress[$step])) {
                    return $candidate->progress[$step];
                }
            }
        }

        return self::UnknownProgress;
    }

    public function progressForLog(MediaProcessingLog $processingLog): int
    {
        return $this->phaseFor($processingLog, $this->canonicalStep($processingLog->current_step))['progress']
            ?? $this->progressForStep($processingLog->current_step, $processingLog->processing_type);
    }

    /** @return RetryPlan */
    public function retryPlanFor(MediaProcessingLog $processingLog): array
    {
        $step = $this->canonicalStep($processingLog->current_step);

        if ($step === 'detect_service_structure'
            && $processingLog->serviceTranscriptPath() !== null
            && ! $this->artifactReuse->serviceTranscriptIsUsable($processingLog)) {
            $plan = $this->planFrom($processingLog, 'transcribe_full_service', 'invalid_service_transcript');
        } elseif ($step === 'manual_review_required'
            && ($processingLog->manualReviewMetadata()['reason_code'] ?? null) === 'llm_structure_validation_failed') {
            $plan = $this->structureRedetectionPlanFor($processingLog);
        } else {
            $plan = null;
        }

        // Nothing says where a cancelled run had got to, or one at a step no job writes any more, so
        // it starts again from its recording.
        return $plan
            ?? $this->planAfter($processingLog)
            ?? $this->planFrom($processingLog, $step)
            ?? ['action' => $this->isService($processingLog) ? 'restart_livestream' : 'restart'];
    }

    private function canonicalStep(?string $step): ?string
    {
        if (blank($step)) {
            return null;
        }

        $canonicalStep = ProcessingStep::canonicalize($step);

        return match ($canonicalStep) {
            'creating_sermon', 'creating_sermon_record', 'sermon_record_created' => 'sermon_creation',
            'transcribing_audio_failed', 'transcription_completed', 'transcription' => 'transcribing_audio',
            'analyzing_transcript_failed', 'ai_analysis_completed', 'ai_analysis_fallback' => 'analyzing_transcript',
            'audio_enhancement_complete', 'audio_enhancement_skipped' => 'audio_enhancement',
            'extracting_sermon' => 'extraction',
            'manual_review_confirmed' => 'manual_review_required',
            'notification_skipped', 'notification_failed', 'notification_failed_permanently' => 'notification_sent',
            'restarting_from_beginning' => 'livestream_processing_initiated',
            default => $canonicalStep,
        };
    }

    private function pipelineForMediaType(MediaType $mediaType): string
    {
        return match ($mediaType) {
            MediaType::Audio => 'audio',
            MediaType::Video => 'video',
            MediaType::Livestream => 'livestream',
        };
    }

    /**
     * Resume from structure detection, for a run whose transcript changed after
     * its structure was projected.
     *
     * Detection reads the full-service transcript, so a structure derived while
     * part of that transcript was unobservable describes evidence the run no
     * longer holds. Re-running from here re-reads the corrected transcript —
     * transcription itself sits *before* this phase and is not repeated.
     *
     * Deliberately its own plan rather than a step assignment plus
     * {@see self::retryPlanFor()}: that path is reached only through
     * {@see ProcessingRunOrchestrator::retry()},
     * which refuses a completed run, and widening that guard would let every
     * caller re-open a terminal run.
     *
     * @return RetryPlan|null
     */
    public function structureRedetectionPlanFor(MediaProcessingLog $processingLog): ?array
    {
        return $this->planFrom($processingLog, 'detect_service_structure', 'service_structure_validation');
    }

    /**
     * The plan for re-cutting a finished run's sermon from its existing structure.
     *
     * Re-extraction is a retry that starts at the extraction phase: the sections,
     * transcript and RMS log are already right, and only the published span needs
     * rebuilding. Reusing the retry plan shape keeps chain construction in one
     * place rather than growing a parallel dispatch path.
     *
     * @return RetryPlan|null
     */
    public function reExtractionPlanFor(MediaProcessingLog $processingLog): ?array
    {
        return $this->planFrom($processingLog, 'transcribe_output_edges', 'submit_to_processing')
            ?? $this->planFrom($processingLog, 'extraction', 'submit_to_processing');
    }

    /** @return RetryPlan|null */
    private function planFrom(MediaProcessingLog $processingLog, ?string $step, ?string $resetScope = null): ?array
    {
        $phase = $this->phaseFor($processingLog, $step);

        return $phase === null || $phase['job_offset'] === null
            ? null
            : $this->plan($processingLog, $phase['job_offset'], $resetScope ?? $phase['reset_scope']);
    }

    /**
     * The plan for a run stopped at a step that says which work is finished, not which was going on.
     *
     * @return RetryPlan|null
     */
    private function planAfter(MediaProcessingLog $processingLog): ?array
    {
        $chain = self::chainOf($this->pipelineBuilder->stepsFor($processingLog));

        foreach ($chain as $offset => $step) {
            if (in_array($processingLog->current_step, $step->resumesAfter, true)) {
                return $this->plan($processingLog, $offset, $step->resetScope);
            }
        }

        return null;
    }

    /** @return RetryPlan */
    private function plan(MediaProcessingLog $processingLog, int $offset, string $resetScope): array
    {
        return [
            'action' => $this->isService($processingLog) ? 'dispatch_livestream_chain' : 'dispatch_chain',
            'pipeline' => $processingLog->processingPipelineProfile(),
            'job_offset' => $offset,
            'reset_scope' => $resetScope,
        ];
    }

    private function isService(MediaProcessingLog $processingLog): bool
    {
        return in_array($processingLog->processingPipelineProfile(), ['livestream', 'service_audio'], true);
    }

    /** @return ProcessingPhase|null */
    private function phaseFor(MediaProcessingLog $processingLog, ?string $step): ?array
    {
        foreach ($this->phasesOf($this->pipelineBuilder->stepsFor($processingLog)) as $phase) {
            if ($phase['step'] === $step) {
                return $phase;
            }
        }

        return null;
    }

    /**
     * @param  list<ProcessingPipelineStep>  $steps
     * @return list<ProcessingPhase>
     */
    private function phasesOf(array $steps): array
    {
        $chain = self::chainOf($steps);
        $lastOffset = max(1, count($chain) - 1);
        $phases = [];

        foreach ($steps as $step) {
            $offset = array_search($step, $chain, true);
            $offset = $offset === false ? null : $offset;

            foreach ($step->progress as $name => $progress) {
                $phases[] = [
                    'step' => $name,
                    'job' => $step->job::class,
                    'job_offset' => $offset,
                    'progress' => $progress ?? ($offset === null
                        ? self::UnknownProgress
                        : min(95, 10 + (int) round(($offset / $lastOffset) * 85))),
                    'reset_scope' => $step->resetScope,
                ];
            }
        }

        return $phases;
    }

    /**
     * @param  list<ProcessingPipelineStep>  $steps
     * @return list<ProcessingPipelineStep>
     */
    private static function chainOf(array $steps): array
    {
        return array_values(array_filter($steps, static fn (ProcessingPipelineStep $step): bool => $step->inChain));
    }

    /** @return list<ProcessingPipelineStep> */
    private function stepsForPipeline(string $pipeline): array
    {
        $run = new MediaProcessingLog;

        if ($pipeline === 'service_audio') {
            $run->processing_type = MediaType::Audio;
            $run->processing_intent = ProcessingIntent::WholeService;
        }

        return $this->pipelineBuilder->stepsFor($run, $pipeline);
    }
}
