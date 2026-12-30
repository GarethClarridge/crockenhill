<?php

declare(strict_types=1);

namespace App\Livewire\Admin\Sermons;

use App\Actions\SaveSermonDetails;
use App\Enums\SermonService;
use App\Enums\SermonVideoVisibilityOverride;
use App\Jobs\AssessSermonVideoQuality;
use App\Livewire\Forms\SermonFormData;
use App\Livewire\Traits\WithAdminAuthorization;
use App\Livewire\Traits\WithNotifications;
use App\Models\Preacher;
use App\Models\RotaServicePlan;
use App\Models\Sermon;
use App\Presenters\SermonViewPresenter;
use App\Services\Sermon\SuspectRecordingHold;
use App\Services\Sermon\WeeklyPublicationGate;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\View\View;
use Livewire\Attributes\Locked;
use Livewire\Component;

class EditSermon extends Component
{
    use WithAdminAuthorization, WithNotifications;

    public SermonFormData $form;

    public Sermon $sermon;

    public bool $isTalk = false;

    public string $contentTypeLabel = 'Sermon';

    /** @var Collection<int, string> */
    public Collection $preacherOptions;

    /** @var array<string, string> */
    #[Locked]
    public array $recordingEvidence = [];

    public function mount(Sermon $sermon, SermonViewPresenter $sermonViewPresenter): void
    {
        $this->sermon = $sermon;
        $this->form->setSermon($sermon, $sermonViewPresenter);

        $this->isTalk = ! $sermon->content_type->isSermon();
        $this->contentTypeLabel = $sermon->content_type->label();
        $this->preacherOptions = Preacher::query()->active()->orderBy('name')->pluck('name', 'id');
    }

    public function addPoint(): void
    {
        $this->form->addPoint();
    }

    public function removePoint(int $index): void
    {
        $this->form->removePoint($index);
    }

    /** Fill in the passage planned on the Sunday rota. It is kept only when the form is saved. */
    public function usePlannedPassage(): void
    {
        if (blank($this->form->reference)) {
            $this->form->reference = $this->plannedPassage();
        }
    }

    /**
     * The rota's passage for the date and service on the form, which may not be saved yet. Offered
     * only while the sermon has none and nobody has chosen to leave it blank.
     */
    private function plannedPassage(): ?string
    {
        if ($this->isTalk || ! $this->sermon->referenceMayBeFilledByAnalysis() || ! Carbon::hasFormat($this->form->date, 'Y-m-d')) {
            return null;
        }

        $plan = RotaServicePlan::forService($this->form->date, SermonService::tryFrom($this->form->service));

        return $plan === null || $plan->not_held_here ? null : $plan->passage;
    }

    public function save(): void
    {
        $this->authorizeAdmin();

        $validated = $this->form->validate();

        app(SaveSermonDetails::class)->execute($this->sermon, $validated);
        $this->sermon->refresh();

        $this->success($this->contentTypeLabel.' updated');
    }

    public function confirmRecordingReview(): void
    {
        $this->authorizeAdmin();

        $acknowledged = app(SuspectRecordingHold::class)->acknowledge($this->sermon, (int) auth()->id(), $this->recordingEvidence);
        $this->sermon->refresh();

        if (! $acknowledged) {
            $this->error('The recording checks changed. Review the current recording before confirming again.');

            return;
        }

        $this->success('Recording review confirmed');
    }

    /**
     * Publish a weekly sermon the publish gate held (G18), once its holds are reviewed.
     */
    public function publish(): void
    {
        $this->authorizeAdmin();

        $refused = app(WeeklyPublicationGate::class)->publishAfterReview($this->sermon, (int) auth()->id());
        $this->sermon->refresh();

        if ($refused !== []) {
            $this->error(implode(' ', $refused));

            return;
        }

        $this->success($this->contentTypeLabel.' published');
    }

    public function setVideoVisibilityOverride(string $override): void
    {
        $this->authorizeAdmin();

        $visibilityOverride = SermonVideoVisibilityOverride::tryFrom($override);
        if (! $visibilityOverride instanceof SermonVideoVisibilityOverride) {
            $this->error('Invalid video visibility override.');

            return;
        }

        $this->sermon->update([
            'video_visibility_override' => $visibilityOverride,
        ]);

        $this->sermon->refresh();

        $this->success('Video visibility override updated');
    }

    public function rerunVideoQualityAssessment(): void
    {
        $this->authorizeAdmin();
        $this->sermon->refresh();

        if (! $this->sermon->hasVideo()) {
            $this->error('No video file is available for assessment.');

            return;
        }

        dispatch((new AssessSermonVideoQuality(sermonId: $this->sermon->id))
            ->onQueue((string) config('media-processing.queues.video', 'video-processing')));

        $this->success('Video quality assessment queued');
    }

    public function refreshVideoQualityAssessment(): void
    {
        $this->authorizeAdmin();
        $this->sermon->refresh();
    }

    public function render(): View
    {
        $gate = app(WeeklyPublicationGate::class);
        $this->recordingEvidence = app(SuspectRecordingHold::class)->evidence($this->sermon);

        return view('livewire.admin.sermons.edit-sermon', [
            'awaitingPublication' => $gate->awaits($this->sermon),
            'heldForPublicationReview' => $gate->heldForReview($this->sermon),
            'publicationHolds' => $gate->holds($this->sermon),
            'services' => SermonService::cases(),
            'preachers' => $this->preacherOptions,
            'points' => $this->form->points,
            'plannedPassage' => blank($this->form->reference) ? $this->plannedPassage() : null,
        ])->layout('layouts.admin', ['title' => 'Edit: '.$this->sermon->title, 'heading' => 'Edit '.$this->contentTypeLabel]);
    }
}
