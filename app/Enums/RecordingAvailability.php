<?php

declare(strict_types=1);

namespace App\Enums;

use App\Enums\Concerns\HasValues;

/**
 * Whether a sermon has a usable recording. Null on every row recorded before this existed.
 */
enum RecordingAvailability: string
{
    use HasValues;

    case Available = 'available';
    case NoRecording = 'no_recording';
    case Unassessed = 'unassessed';
}
