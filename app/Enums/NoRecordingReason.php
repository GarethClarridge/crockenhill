<?php

declare(strict_types=1);

namespace App\Enums;

use App\Enums\Concerns\HasValues;

/**
 * Why a confirmed sermon has no usable recording (audio-only plan R2, §4.8).
 *
 * A failed decode or read is deliberately not here: a technical failure says nothing about the
 * recording, so it is retried and never withdraws a playable sermon. A confirmed service with no
 * sermon (D1) is not here either; it has no sermon record to keep.
 */
enum NoRecordingReason: string
{
    use HasValues;

    /** The file the sermon was recorded to is gone, and no copy was found. */
    case MissingFile = 'missing_file';

    /** The recording is digital silence throughout. */
    case ExactSilence = 'exact_silence';

    /** The recording holds sound but no speech a listener can follow. */
    case UnintelligibleNoise = 'unintelligible_noise';

    /** The file attached to the sermon plays, but is a different sermon's recording. */
    case WrongRecording = 'wrong_recording';

    /** No recording was ever made or uploaded; the facts come from other records. */
    case NeverRecorded = 'never_recorded';
}
