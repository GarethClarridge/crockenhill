<?php

declare(strict_types=1);

namespace App\Enums;

enum SermonSourceType: string
{
    case Manual = 'manual';
    case AudioUpload = 'audio_upload';
    case VideoUpload = 'video_upload';
    case Livestream = 'livestream';

    /** A whole service recorded as sound only, cut by the service pipeline (an old cassette, a week the camera failed). */
    case AudioService = 'audio_service';

    public function label(): string
    {
        return match ($this) {
            self::Manual => 'Manual',
            self::AudioUpload => 'Audio Upload',
            self::VideoUpload => 'Video Upload',
            self::Livestream => 'Livestream',
            self::AudioService => 'Service audio',
        };
    }

    public function isFromLivestream(): bool
    {
        return $this === self::Livestream;
    }
}
