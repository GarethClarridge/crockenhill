<?php

declare(strict_types=1);

namespace App\Services\Processing;

/**
 * One job of a run, with everything else that is known about it: how far along the run is while it
 * works, and the steps a stopped run resumes at it from.
 *
 * {@see ProcessingPipelineBuilder} holds one list of these for each kind of run. The queued chain, the
 * progress shown and the place a retry starts all come from that list (#1507).
 */
final readonly class ProcessingPipelineStep
{
    /**
     * @param  array<string, int|null>  $progress  Each `current_step` the job works under, with its percentage; null works it out from the job's place in the chain
     * @param  list<string>  $resumesAfter  Steps an earlier job writes as it finishes, or an older release wrote as this one failed
     * @param  'none'|'analyze_segments'|'submit_to_processing'  $resetScope  What a retry clears before it runs the job again
     * @param  bool  $inChain  False for a job that runs before the chain, or that this run has no use for
     */
    public function __construct(
        public object $job,
        public array $progress = [],
        public array $resumesAfter = [],
        public string $resetScope = 'none',
        public bool $inChain = true,
    ) {}
}
