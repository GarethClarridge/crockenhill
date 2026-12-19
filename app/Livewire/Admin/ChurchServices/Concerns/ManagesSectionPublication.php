<?php

declare(strict_types=1);

namespace App\Livewire\Admin\ChurchServices\Concerns;

use App\Actions\Publication\ApproveSectionForPublication;
use App\Actions\Publication\RejectSectionPublication;
use App\Actions\Publication\ReplacePublishedTalk;
use App\Actions\Publication\RequeueSectionPublication;
use App\Enums\SectionReviewQuestion;
use App\Livewire\Traits\WithAdminAuthorization;
use App\Models\ServiceSection;

trait ManagesSectionPublication
{
    use WithAdminAuthorization;

    public function decideTalkReplacement(int $runId, int $sectionId, string $candidateId, string $reviewId, bool $replace): void
    {
        $this->authorizeAdmin();

        $section = ServiceSection::query()->notSuperseded()->notExcluded()->with('processingLog')
            ->where('media_processing_log_id', $runId)->find($sectionId);
        if (! $section?->processingLog || ! $this->processingLogMatchesService($section->processingLog)
            || $this->currentQuestionFor($section) !== SectionReviewQuestion::Replacement) {
            $this->error('This question has changed. Check the current review before deciding.');

            return;
        }

        $error = app(ReplacePublishedTalk::class)->decide($runId, $sectionId, $candidateId, $reviewId, $replace);
        if ($error !== null) {
            $this->error($error === 'review_changed'
                ? 'This question has changed. Check the current review before deciding.'
                : 'Could not save the decision. '.ucfirst(str_replace('_', ' ', $error)).'.');

            return;
        }

        $this->success($replace ? 'Published recording replaced.' : 'Kept the published recording.');
    }

    public function approve(int $sectionId): void
    {
        $this->authorizeAdmin();

        $section = ServiceSection::query()->find($sectionId);
        if (! $section instanceof ServiceSection) {
            $this->error('Section not found.');

            return;
        }

        // Publishing answers only the publication question, or a held song's check whose Yes publishes it;
        // every other question is asked, and answered, first (17 December 2026).
        $question = $this->currentQuestionFor($section);
        if (! in_array($question, [SectionReviewQuestion::SongCheck, SectionReviewQuestion::Publication], true)) {
            $this->error($question === null
                ? 'This clip is not waiting to be published.'
                : 'Answer “'.$question->asked($section->section_type).'” first.');

            return;
        }
        $approval = app(ApproveSectionForPublication::class);
        $error = $approval->approvalBlocker($section);
        if ($error !== null) {
            $this->error($error);

            return;
        }

        if ($question === SectionReviewQuestion::SongCheck) {
            $this->confirmSectionAction->execute($section, $question, $this->reviewingUserId());
        }

        $error = $approval->execute($section);
        if ($error !== null) {
            $this->error($error);

            return;
        }

        $this->success('Section approved and publish job queued.');
    }

    public function reject(int $sectionId): void
    {

        $this->authorizeAdmin();

        $section = ServiceSection::query()->find($sectionId);
        if (! $section instanceof ServiceSection) {
            $this->error('Section not found.');

            return;
        }

        if (! app(RejectSectionPublication::class)->execute($section)) {
            $this->error('This section cannot be rejected in its current state.');

            return;
        }

        $this->success('Section rejected.');
    }

    public function requeue(int $sectionId): void
    {

        $this->authorizeAdmin();

        $section = ServiceSection::query()->find($sectionId);
        if (! $section instanceof ServiceSection) {
            $this->error('Section not found.');

            return;
        }

        if (! app(RequeueSectionPublication::class)->execute($section)) {
            $this->error('This section cannot be requeued in its current state.');

            return;
        }

        $this->success('Section moved back to pending approval.');
    }
}
