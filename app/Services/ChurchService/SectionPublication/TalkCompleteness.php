<?php

declare(strict_types=1);

namespace App\Services\ChurchService\SectionPublication;

use App\Enums\ServiceSectionType;
use App\Models\ServiceSection;
use App\Services\ChurchService\Structure\ServiceStructureValidator;

final class TalkCompleteness
{
    /** Re-read at each publication gate. A later fragment may have appeared since approval. */
    public static function blocker(ServiceSection $talk): ?string
    {
        if ($talk->section_type !== ServiceSectionType::ShortTalk) {
            return null;
        }

        if (self::unresolved($talk)) {
            return 'Check that this is a whole talk before publishing it.';
        }

        foreach (['asc', 'desc'] as $direction) {
            $neighbours = ServiceSection::query()
                ->where('media_processing_log_id', $talk->media_processing_log_id)
                ->where('section_order', $direction === 'asc' ? '>' : '<', $talk->section_order)
                ->orderBy('section_order', $direction)
                ->cursor();

            foreach ($neighbours as $section) {
                if ($section->section_type === ServiceSectionType::ShortTalk && self::unresolved($section)) {
                    return "Check whether “{$section->title}” is a whole talk or part of this clip before publishing.";
                }

                if (! self::possibleInterruption($section)) {
                    break;
                }
            }
        }

        return null;
    }

    /** A reading can include a brief introduction or greeting (service 1110). */
    public static function possibleInterruption(ServiceSection $section): bool
    {
        return in_array($section->section_type, [ServiceSectionType::BibleReading, ServiceSectionType::Prayer], true)
            || ($section->section_type === ServiceSectionType::Other && $section->duration <= 10);
    }

    private static function unresolved(ServiceSection $section): bool
    {
        return array_intersect($section->metadata->reviewFlags ?? [], [
            ServiceStructureValidator::FLAG_TALK_FRAGMENT,
            ServiceStructureValidator::FLAG_TALK_INTERRUPTED,
        ]) !== [];
    }
}
