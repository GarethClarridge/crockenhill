<?php

declare(strict_types=1);

namespace App\Livewire\Admin\ChurchServices\Concerns;

use App\Actions\Publication\ApproveSectionForPublication;
use App\Actions\Publication\RejectSectionPublication;
use App\Actions\Publication\RequeueSectionPublication;
use App\Livewire\Traits\WithAdminAuthorization;
use App\Models\ServiceSection;

trait ManagesSectionPublication
{
    use WithAdminAuthorization;

    public function approve(int $sectionId): void
    {
        $this->authorizeAdmin();

        $section = ServiceSection::query()->find($sectionId);
        if (! $section instanceof ServiceSection) {
            $this->error('Section not found.');

            return;
        }

        $approval = app(ApproveSectionForPublication::class);
        $error = $approval->approvalBlocker($section);
        if ($error !== null) {
            $this->error($error);

            return;
        }

        // Publishing a clip answers its review too: the page asks one question, not a confirmation beside it (17 December).
        if ($section->needs_manual_review && $this->dashboardQuery->confirmationSkipReason($section->loadMissing('churchServiceItem')) === null) {
            $this->confirmSectionAction->execute($section, $this->reviewingUserId());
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
