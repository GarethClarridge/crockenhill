<?php

declare(strict_types=1);

namespace App\Livewire\Admin\Rota\Concerns;

use App\Actions\SaveRotaEntry;
use App\Enums\TalkType;
use App\Exceptions\RotaEntryChangedElsewhere;
use App\Livewire\Forms\RotaServiceFormData;
use App\Livewire\Forms\RotaSundayFormData;
use App\Models\Preacher;
use App\Models\RotaChange;
use App\Models\RotaServicePlan;
use App\Models\RotaSunday;
use App\Models\Sermon;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Livewire\Attributes\Locked;

/**
 * Opens one service, or a Sunday's note, from the rota in `rota/partials/editor.blade.php` and saves it.
 * The component also needs `WithAdminAuthorization` and `WithNotifications`.
 */
trait EditsRotaEntries
{
    public RotaServiceFormData $serviceForm;

    public RotaSundayFormData $sundayForm;

    #[Locked]
    public ?int $editingServiceId = null;

    #[Locked]
    public ?int $editingSundayId = null;

    /** The version of the open service or Sunday when its form was filled in. */
    #[Locked]
    public int $openedVersion = 0;

    /** Someone else saved a change while the form was open, so it can no longer be saved. */
    #[Locked]
    public bool $changedElsewhere = false;

    public function editService(int $id): void
    {
        $plan = RotaServicePlan::query()->findOrFail($id);

        $this->closeEditor();
        $this->serviceForm->setPlan($plan);
        $this->editingServiceId = $plan->id;
        $this->openedVersion = $plan->version;
    }

    public function editSunday(int $id): void
    {
        $sunday = RotaSunday::query()->findOrFail($id);

        $this->closeEditor();
        $this->sundayForm->setSunday($sunday);
        $this->editingSundayId = $sunday->id;
        $this->openedVersion = $sunday->version;
    }

    public function closeEditor(): void
    {
        $this->reset('editingServiceId', 'editingSundayId', 'openedVersion', 'changedElsewhere');
        $this->serviceForm->reset();
        $this->sundayForm->reset();
        $this->resetErrorBag();
    }

    /** Drop what was typed and show what is saved now, after someone else changed it. */
    public function reopen(): void
    {
        match (true) {
            $this->editingServiceId !== null => $this->editService($this->editingServiceId),
            $this->editingSundayId !== null => $this->editSunday($this->editingSundayId),
            default => null,
        };
    }

    public function saveService(SaveRotaEntry $save): void
    {
        $this->authorizeAdmin();

        $plan = RotaServicePlan::query()->find($this->editingServiceId);

        if ($plan === null || ! $this->asksAboutSeries($plan, $this->serviceForm->validatedAttributes())) {
            $this->saveEntry($save, $plan, $this->serviceForm);
        }
    }

    /**
     * Whether an edit affects a series, so that somebody has to choose what to do before it is saved.
     *
     * @param  array<string, mixed>  $edit
     */
    abstract private function asksAboutSeries(RotaServicePlan $plan, array $edit): bool;

    public function saveSunday(SaveRotaEntry $save): void
    {
        $this->authorizeAdmin();

        $this->saveEntry($save, RotaSunday::query()->find($this->editingSundayId), $this->sundayForm);
    }

    private function saveEntry(SaveRotaEntry $save, RotaServicePlan|RotaSunday|null $entry, RotaServiceFormData|RotaSundayFormData $form): void
    {
        $user = auth()->user();

        if ($entry === null || ! $user instanceof User) {
            return;
        }

        try {
            $changed = $save->execute($entry, $this->openedVersion, $form->validatedAttributes(), $user);
        } catch (RotaEntryChangedElsewhere) {
            $this->changedElsewhere = true;

            return;
        }

        $this->closeEditor();
        $this->success($changed ? 'Rota updated' : 'Nothing had changed');
    }

    /**
     * What the editor's view needs, whatever page it is opened on.
     *
     * @return array<string, mixed>
     */
    protected function editorData(): array
    {
        $service = $this->editingServiceId === null ? null : RotaServicePlan::query()->with(['sunday', 'seriesItems.series.items'])->find($this->editingServiceId);
        $sunday = $this->editingSundayId === null ? null : RotaSunday::query()->find($this->editingSundayId);

        return [
            'editingService' => $service,
            'editingSunday' => $sunday,
            'history' => $this->history($service ?? $sunday),
            'preacherOptions' => $service === null ? [] : $this->preacherOptions($service),
            'nameSuggestions' => $service === null ? [] : $this->nameSuggestions(),
            'partnerSuggestions' => $service === null ? [] : $this->used('mission_partner'),
            'sermonSeriesSuggestions' => $service === null ? [] : $this->seriesSuggestions(TalkType::Sermon, 'sermon_series'),
            'talkSeriesSuggestions' => $service === null ? [] : $this->seriesSuggestions(TalkType::ChildrensTalk, 'childrens_talk_series'),
        ];
    }

    /** @return Collection<int, RotaChange> */
    private function history(RotaServicePlan|RotaSunday|null $entry): Collection
    {
        return $entry === null
            ? new Collection
            : RotaChange::query()->with('operation')->where($entry->changeKeys())->latest('id')->limit(50)->get();
    }

    /** @return list<array{id: int, name: string}> */
    private function preacherOptions(RotaServicePlan $plan): array
    {
        return array_values(Preacher::query()
            ->where(fn ($query) => $query->where('is_active', true)->orWhereIn('id', array_filter([$plan->preacher_id, $plan->leader_preacher_id, $plan->childrens_talk_preacher_id])))
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(fn (Preacher $preacher): array => ['id' => $preacher->id, 'name' => $preacher->name])
            ->all());
    }

    /** @return list<string> Everyone already named on the rota, whatever they were doing. */
    private function nameSuggestions(): array
    {
        $columns = ['leader', 'reader', 'childrens_talk_speaker', 'mission_speaker', 'communion_leader', 'communion_prayer'];
        $names = array_unique(array_merge(...array_map($this->used(...), $columns)));
        sort($names);

        return $names;
    }

    /** @return list<string> Series already recorded, or planned on the rota */
    private function seriesSuggestions(TalkType $type, string $column): array
    {
        $recorded = Sermon::query()->where('content_type', $type)->whereNotNull('series')->where('series', '!=', '')->distinct()->pluck('series')->all();
        $series = array_unique([...$recorded, ...$this->used($column)]);
        sort($series);

        return $series;
    }

    /** @return list<string> */
    private function used(string $column): array
    {
        return array_values(RotaServicePlan::query()->whereNotNull($column)->distinct()->orderBy($column)->pluck($column)->all());
    }
}
