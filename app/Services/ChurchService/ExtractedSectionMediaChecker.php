<?php

declare(strict_types=1);

namespace App\Services\ChurchService;

use App\Enums\MediaOutputKind;
use App\Enums\ServiceSectionType;
use App\Models\ServiceSection;
use App\Services\HistoricMedia\HistoricStagingContextRegistry;
use Illuminate\Support\Facades\Storage;

class ExtractedSectionMediaChecker
{
    /**
     * Whether the extracted assets a section is published from are present: a talk's video and
     * audio, a song's video. Songs are never cut to audio, so asking for one refused every song
     * held for review (1363's "Rejoice", 2026-10-22) and let a split or merged song keep its clip.
     * A publication handler passes its own audio rule; otherwise the section's type decides.
     *
     * A section cut from a service recorded as sound only has its MP3 and nothing else, whatever
     * its type: the audio is required and a video is not looked for.
     */
    public function hasExtractedMedia(ServiceSection $section, ?bool $audioRequired = null): bool
    {
        $audioOnly = $section->outputMediaKind() === MediaOutputKind::Audio;
        $audioRequired = $audioOnly || ($audioRequired ?? $section->section_type !== ServiceSectionType::Song);
        $videoPath = $audioOnly ? null : $section->extracted_video_path;
        $audioPath = $audioRequired ? $section->extracted_audio_path : null;

        if ((! $audioOnly && (! is_string($videoPath) || $videoPath === ''))
            || ($audioRequired && (! is_string($audioPath) || $audioPath === ''))) {
            return false;
        }

        $read = static function () use ($section, $videoPath, $audioPath): bool {
            $disk = Storage::disk($section->extractedAssetDisk());

            return ($videoPath === null || $disk->exists($videoPath)) && ($audioPath === null || $disk->exists($audioPath));
        };
        $context = $section->processingLog->historicStagingContext();

        return $context === null ? $read() : app(HistoricStagingContextRegistry::class)->within($context, $read);
    }
}
