<?php

declare(strict_types=1);

namespace App\Services\Preacher;

/**
 * Speaker identification using Resemblyzer (a 2019 GE2E encoder) over the opening window.
 *
 * Measured at 28% EER on this church's audio (SPEAKER-IDENTIFICATION-ROOT-CAUSE-2026-09-03 §10.2);
 * ECAPA replaces it once validated.
 */
class ResemblyzerSpeakerIdentificationService extends ScriptSpeakerIdentificationService
{
    protected function scriptPath(): ?string
    {
        $path = config('media-processing.speaker_identification.script_path');

        return is_string($path) && $path !== '' ? $path : null;
    }

    /**
     * @return list<string>
     */
    protected function scriptArguments(string $absoluteAudioPath): array
    {
        return [
            'extract',
            $absoluteAudioPath,
            '--duration',
            (string) config('media-processing.speaker_identification.extraction_duration', 60),
        ];
    }
}
