<?php

declare(strict_types=1);

namespace App\Services\Preacher;

/**
 * Speaker identification using ECAPA-TDNN (`speechbrain/spkrec-ecapa-voxceleb`, 192 dimensions).
 *
 * Five 60-second windows across the recording, averaged: the method measured at 7.1% EER and
 * 95.2% rank-1 on 104 sermons, and 9.1% EER over 944 labelled recordings
 * (SPEAKER-IDENTIFICATION-ROOT-CAUSE-2026-09-03 §§10–11). The weights are baked into the image at
 * a pinned revision and load offline.
 *
 * Its scores are on a different scale from Resemblyzer's (different speakers average 0.19 here,
 * 0.72 there), so profiles and thresholds from one encoder never apply to the other.
 */
class EcapaSpeakerIdentificationService extends ScriptSpeakerIdentificationService
{
    public const string PROVIDER = 'ecapa';

    /**
     * Model revision and window policy together: an embedding is comparable only with others
     * carrying the same value. Change it whenever either changes.
     */
    public const string MODEL_VERSION = 'spkrec-ecapa-voxceleb@0f99f2d0/5x60-centred-v1';

    protected function scriptPath(): ?string
    {
        $path = config('media-processing.speaker_identification.ecapa_script_path');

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
            '--model-dir',
            (string) config('media-processing.speaker_identification.ecapa_model_dir'),
        ];
    }

    /**
     * Five windows on CPU take about nine seconds locally; the margin covers a slower server.
     */
    protected function timeoutSeconds(): int
    {
        return 300;
    }
}
