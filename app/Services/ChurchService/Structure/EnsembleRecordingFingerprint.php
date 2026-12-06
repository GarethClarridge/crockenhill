<?php

declare(strict_types=1);

namespace App\Services\ChurchService\Structure;

/**
 * What an operator's ensemble answer is bound to: the recording it was heard on.
 *
 * An answer names a stretch of the recording by its times ("66.998–130.992 s is Psalm 95"), so it
 * holds for as long as the recording does. The transcript, the order of service and the validation
 * context describe the recording and change with re-transcription and code (a new empty context
 * field in 47ea44ee7 changed every run); hashing them reopened answered questions on 152 runs
 * (2026-12-06). Whether an answer still fits is decided where it is applied, against the question it
 * pairs with and the structure it settles.
 *
 * The audio timeline and loudness log are hashed from the audio itself. The recording's duration is
 * not used: it is read from the transcript, and a new decode reported another for 966's same audio.
 */
final class EnsembleRecordingFingerprint
{
    /**
     * @param  array<string, mixed>  $input  an ensemble input, as stored
     */
    public static function of(array $input): string
    {
        return hash('sha256', json_encode([
            $input['source']['church_service_id'] ?? null,
            $input['source']['audio_timeline_hash'] ?? null,
            $input['source']['rms_log_hash'] ?? null,
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * The fingerprint answers carried until 2026-12-06: a hash of the whole input.
     *
     * @param  array<string, mixed>  $input  an ensemble input, as stored
     */
    public static function legacyOf(array $input): string
    {
        return hash('sha256', json_encode([
            $input['source'] ?? null,
            $input['oos_items'] ?? null,
            $input['validation_context'] ?? null,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }
}
