<?php

declare(strict_types=1);

namespace App\Services\ChurchService\SectionPublication;

use App\Enums\ServiceSectionPublicationStatus;
use App\Enums\ServiceSectionType;
use App\Jobs\AutoPublishServiceSection;
use App\Models\ServiceSection;

/**
 * Links a pending talk to the automatic publish operation once an answer leaves it needing no
 * approval (G14): a confirmed type that is not a testimony and a named speaker.
 *
 * Only candidate preparation used to dispatch an automatic publish, so a talk whose last question
 * was answered after preparation stayed pending with nothing to publish it: 19 children's talks
 * confirmed by the 2026-12-11 talk-type sweep. The job re-asks the automatic judgement under a
 * row lock, so a talk withheld for another reason stays pending.
 */
class AnsweredTalkPublication
{
    public function __construct(
        private readonly SectionPublicationHandlerFactory $handlers,
    ) {}

    public function afterAnswer(ServiceSection $section): bool
    {
        if ($section->section_type !== ServiceSectionType::ShortTalk
            || $section->publication_status !== ServiceSectionPublicationStatus::PendingApproval
            || ! (bool) config('media-processing.section_publishing.enabled', true)) {
            return false;
        }

        $handler = $this->handlers->forSection($section);
        if ($handler === null || $handler->requiresApproval($section)) {
            return false;
        }

        AutoPublishServiceSection::dispatch($section->id)->afterCommit();

        return true;
    }
}
