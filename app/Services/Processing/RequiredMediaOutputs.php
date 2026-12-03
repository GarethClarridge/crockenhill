<?php

declare(strict_types=1);

namespace App\Services\Processing;

use App\Enums\MediaOutputKind;
use App\Enums\MediaType;
use App\Models\MediaProcessingLog;
use LogicException;

/**
 * The one authority on which playable outputs a run must produce.
 *
 * Producers (the video store job), waiters, media checks and readiness all ask
 * here, so an audio-only service never registers a video it cannot make and a
 * video run never silently loses its video. The kind is fixed from the source's
 * probed capabilities before anything is rendered; a missing video afterwards
 * is a failure, not a reason to re-label the run as audio.
 */
class RequiredMediaOutputs
{
    public function mainOutputKind(MediaProcessingLog $run): MediaOutputKind
    {
        $capabilities = $run->sourceCapabilities();

        if ($run->processing_type === MediaType::Audio) {
            return MediaOutputKind::Audio;
        }

        if ($capabilities !== null) {
            if (! $capabilities->hasAudio) {
                throw new LogicException("Run [{$run->processing_id}] has no audio to cut.");
            }

            return $capabilities->hasMovingPicture() ? MediaOutputKind::Video : MediaOutputKind::Audio;
        }

        return MediaOutputKind::Video;
    }

    public function requiresMainVideo(MediaProcessingLog $run): bool
    {
        return $this->mainOutputKind($run)->hasVideo();
    }

    /**
     * Whether a frame-grabbed thumbnail applies. A sermon cut as audio has no
     * frame to grab; it uses the presentation fallback, and any stored artwork
     * an incumbent already has is kept.
     */
    public function requiresVideoThumbnail(MediaProcessingLog $run): bool
    {
        return $this->requiresMainVideo($run);
    }
}
