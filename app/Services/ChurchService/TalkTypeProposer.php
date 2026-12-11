<?php

declare(strict_types=1);

namespace App\Services\ChurchService;

use App\Actions\ProposeTalkType;
use App\Contracts\TalkTypeClassifier;
use App\Data\TalkTypeInput;
use App\Data\TalkTypeProposal;
use App\Enums\ProcessingStatus;
use App\Enums\TalkType;
use App\Models\MediaProcessingLog;
use App\Models\ServiceSection;
use App\Services\ChurchService\SectionPublication\AnsweredTalkPublication;
use App\Services\Processing\ProcessingPhaseRegistry;
use Illuminate\Support\Sleep;
use Throwable;

/** Shared proposal-only route for settled weekly and existing sections. */
class TalkTypeProposer
{
    public const VERSION = 'talk-type-proposer-1';

    private const MAX_ATTEMPTS = 3;

    public function __construct(
        private readonly TalkTypeInputBuilder $inputs,
        private readonly TalkTypeRules $rules,
        private readonly TalkTypeClassifier $classifier,
        private readonly ProposeTalkType $persistence,
        private readonly ProcessingPhaseRegistry $phases,
        private readonly AnsweredTalkPublication $answeredTalks,
    ) {}

    public function input(ServiceSection $section, ?string $refreshReason = null): TalkTypeInput
    {
        return $this->inputs->build($section, [
            'classifier' => self::VERSION,
            'rules' => TalkTypeRules::VERSION,
            'prompt' => OpenAiTalkTypeClassifier::PROMPT_VERSION,
            'schema' => OpenAiTalkTypeClassifier::SCHEMA_VERSION,
            'model' => config('media-processing.talk_type.model'),
            'reasoning_effort' => config('media-processing.talk_type.reasoning_effort'),
            'max_completion_tokens' => config('media-processing.talk_type.max_completion_tokens'),
            'requested_service_tier' => config('openai.service_tier'),
            'refresh_reason' => $refreshReason,
        ]);
    }

    /**
     * Chain placement establishes the settled phase; standalone calls require a terminal run
     * or a recognised downstream failure. A held section need not have extracted media.
     *
     * @return list<string>
     */
    public function ineligibleReasons(TalkTypeInput $input, bool $settledInChain = false): array
    {
        $reasons = $input->ineligibleReasons;
        $run = MediaProcessingLog::query()->whereKey($input->provenance['run_id'] ?? null)->first();
        if ($run === null) {
            return [...$reasons, 'missing_run'];
        }
        if ($run->isExcluded() || $run->superseded_at !== null) {
            $reasons[] = 'superseded_or_excluded_run';
        }
        if ($run->status === ProcessingStatus::Failed && $run->current_step === 'manual_review_required'
            && ($run->manualReviewMetadata()['reason_code'] ?? null) === 'llm_structure_validation_failed') {
            $reasons[] = 'unsettled_structure_validation';
        }
        if ($settledInChain) {
            if ($run->status !== ProcessingStatus::Processing || $run->current_step !== 'propose_section_talk_types') {
                $reasons[] = 'outside_proposal_phase';
            }
        } elseif (! $this->settledStandaloneRun($run)) {
            $reasons[] = 'unstable_run';
        }
        $previous = null;
        foreach ($input->evidence['outline'] ?? [] as $entry) {
            if ($previous !== null && ($entry['section_order'] <= $previous['section_order'] || $this->overlapsPastAnEdge($previous, $entry))) {
                $reasons[] = 'unstable_outline';
            }
            $previous = $entry;
        }

        return array_values(array_unique($reasons));
    }

    /**
     * Settled edge work (a song's musical introduction, lyric edge extension, publication and
     * sermon boundaries) leaves neighbours sharing an edge: all 39 distinct overlaps on the
     * 2026-12-11 local corpus, 0–15 s, stayed short of both midpoints. An outline is unstable
     * only when a neighbour reaches the middle of the other section.
     *
     * @param  array{start: float, end: float}  $earlier
     * @param  array{start: float, end: float}  $later
     */
    private function overlapsPastAnEdge(array $earlier, array $later): bool
    {
        if ($later['start'] >= $earlier['end'] - 0.001) {
            return false;
        }

        return $later['start'] <= ($earlier['start'] + $earlier['end']) / 2
            || $earlier['end'] >= ($later['start'] + $later['end']) / 2;
    }

    /** @return 'stored'|'unchanged'|'stale'|'ineligible'|'failed' */
    public function propose(ServiceSection $section, bool $settledInChain = false, ?string $refreshReason = null): string
    {
        $input = $this->input($section, $refreshReason);
        if ($this->ineligibleReasons($input, $settledInChain) !== []) {
            return 'ineligible';
        }
        $current = $section->fresh()?->metadata?->talkType->raw ?? [];
        if (($current['input_hash'] ?? null) === $input->inputHash()
            && in_array($current['proposal_status'] ?? null, ['completed', 'unresolved'], true)) {
            $this->persistence->confirmStored($section->id);
            $this->handOverAnsweredTalk($section, $settledInChain);

            return 'unchanged';
        }
        $proposal = $this->rules->evaluate($input);
        $failed = false;
        if (($proposal->signals['needs_model'] ?? false) === true) {
            [$proposal, $failed] = $this->modelProposal($input, $proposal);
        }
        if ($proposal->proposed === TalkType::ChildrensTalk && ($input->evidence['service'] ?? null) !== 'morning') {
            $proposal = new TalkTypeProposal(
                proposedSeries: $proposal->proposedSeries,
                disposition: 'uncertain',
                reasons: [['reason' => 'A family talk requires an established morning service.'], ...$proposal->reasons],
                decidedBy: $proposal->decidedBy,
                ruleId: 'T9.service_veto',
                status: 'unresolved',
                provenance: $proposal->provenance,
                signals: [...$proposal->signals, 'service_veto' => true],
            );
        }

        $outcome = $section->getConnection()->transaction(function () use ($input, $proposal, $settledInChain, $failed): string {
            MediaProcessingLog::query()->whereKey($input->provenance['run_id'])->lockForUpdate()->firstOrFail();
            if ($this->ineligibleReasons($input, $settledInChain) !== []) {
                return 'ineligible';
            }
            $outcome = $this->persistence->persist($input, $proposal);

            return $outcome === 'stored' && $failed ? 'failed' : $outcome;
        });
        if (in_array($outcome, ['stored', 'unchanged'], true)) {
            $this->handOverAnsweredTalk($section, $settledInChain);
        }

        return $outcome;
    }

    /**
     * Outside the chain nothing else revisits publication after an automatic confirmation. In the
     * chain candidate preparation comes next and decides it; a publish queued from here would race
     * that preparation's re-cut.
     */
    private function handOverAnsweredTalk(ServiceSection $section, bool $settledInChain): void
    {
        if (! $settledInChain && ($fresh = $section->fresh()) instanceof ServiceSection) {
            $this->answeredTalks->afterAnswer($fresh);
        }
    }

    /**
     * Records on the section why it cannot be assessed now; returns the reasons recorded.
     *
     * @return list<string>
     */
    public function recordRefusal(ServiceSection $section, bool $settledInChain = false): array
    {
        $input = $this->input($section);
        $reasons = $this->ineligibleReasons($input, $settledInChain);
        if ($reasons !== []) {
            $this->persistence->recordRefusal($section->id, $reasons, $input->inputHash());
        }

        return $reasons;
    }

    /**
     * The input a talk was last attempted against: its stored proposal's, else a recorded
     * refusal's. Null when it has never been attempted.
     */
    public function lastAttemptedInputHash(ServiceSection $section): ?string
    {
        $metadata = $section->metadata?->toArray() ?? [];
        $hash = $metadata['talk_type']['input_hash'] ?? $metadata['talk_type_assessment']['input_hash'] ?? null;

        return is_string($hash) ? $hash : null;
    }

    private function settledStandaloneRun(MediaProcessingLog $run): bool
    {
        if ($run->status === ProcessingStatus::Completed) {
            return true;
        }
        if ($run->status !== ProcessingStatus::Failed) {
            return false;
        }
        $phases = collect($this->phases->phasesForPipeline($run->processingPipelineProfile()));
        $proposal = $phases->firstWhere('step', 'propose_section_talk_types');
        $current = $phases->firstWhere('step', $run->current_step);

        return isset($proposal['job_offset'], $current['job_offset']) && $current['job_offset'] >= $proposal['job_offset'];
    }

    /** @return array{TalkTypeProposal, bool} */
    private function modelProposal(TalkTypeInput $input, TalkTypeProposal $rules): array
    {
        $last = new TalkTypeProposal(status: 'failed', reasons: [['reason' => 'Talk-type assessment failed.']]);
        for ($attempt = 1; $attempt <= self::MAX_ATTEMPTS; $attempt++) {
            try {
                $last = $this->classifier->classify($input, $rules);
                if ($last->status !== 'failed') {
                    return [new TalkTypeProposal(
                        proposed: $last->proposed, proposedSeries: $last->proposedSeries,
                        disposition: $last->disposition, confidence: $last->confidence,
                        reasons: $last->reasons, decidedBy: $last->decidedBy, ruleId: $last->ruleId,
                        status: $last->status, provenance: [...$last->provenance, 'attempts' => $attempt],
                        signals: [...$rules->signals, ...$last->signals, 'needs_model' => false],
                    ), false];
                }
            } catch (Throwable $exception) {
                $last = new TalkTypeProposal(status: 'failed', decidedBy: 'model',
                    reasons: [['reason' => $exception->getMessage()]],
                    provenance: ['exception_class' => $exception::class, 'previous_exception_class' => $exception->getPrevious() === null ? null : $exception->getPrevious()::class]);
            }
            if ($attempt < self::MAX_ATTEMPTS) {
                Sleep::for($attempt === 1 ? 1 : 5)->seconds();
            }
        }

        return [new TalkTypeProposal(
            proposedSeries: $last->proposedSeries ?? $rules->proposedSeries,
            disposition: 'uncertain',
            reasons: $last->reasons,
            decidedBy: 'model', status: 'unresolved',
            provenance: [...$last->provenance, 'attempts' => self::MAX_ATTEMPTS],
            signals: [...$rules->signals, ...$last->signals, 'needs_model' => false, 'retry_exhausted' => true],
        ), true];
    }
}
