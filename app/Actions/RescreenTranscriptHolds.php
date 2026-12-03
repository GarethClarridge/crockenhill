<?php

declare(strict_types=1);

namespace App\Actions;

use App\Data\ChurchServiceTranscript;
use App\Models\MediaProcessingLog;
use App\Services\Media\Audio\ServiceTranscriptRepetitionScreen;

/**
 * Bring a run's transcript holds up to date with the full-service transcript it now holds.
 *
 * Called wherever new cues are installed ({@see MediaProcessingLog::installServiceTranscript()}),
 * because a hold follows the content it was found in. Until 2026-11-26 the repetition hold was
 * only revisited when the sermon text was re-sliced, so a recovery that removed a loop left
 * sections asking about it.
 */
class RescreenTranscriptHolds
{
    public function __construct(
        private readonly ServiceTranscriptRepetitionScreen $screen,
        private readonly FlagSuspectTranscriptRepetition $flagRepetition,
        private readonly FlagSermonTextPredatesEvidence $flagStaleText,
    ) {}

    /**
     * @return array{repetition: array{raised: int, withdrawn: int}, derivation: array{raised: int, withdrawn: int}}
     */
    public function __invoke(MediaProcessingLog $run, ChurchServiceTranscript $transcript): array
    {
        return [
            'repetition' => ($this->flagRepetition)($run, $this->screen->screen($transcript)),
            'derivation' => ($this->flagStaleText)($run),
        ];
    }
}
