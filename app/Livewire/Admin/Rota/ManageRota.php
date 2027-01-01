<?php

declare(strict_types=1);

namespace App\Livewire\Admin\Rota;

use App\Actions\AddRotaYear;
use App\Actions\SaveRotaEntry;
use App\Data\RotaCoverage;
use App\Enums\TalkType;
use App\Exceptions\RotaEntryChangedElsewhere;
use App\Livewire\Forms\RotaServiceFormData;
use App\Livewire\Forms\RotaSundayFormData;
use App\Livewire\Traits\WithAdminAuthorization;
use App\Livewire\Traits\WithNotifications;
use App\Models\Preacher;
use App\Models\RotaChange;
use App\Models\RotaServicePlan;
use App\Models\RotaSunday;
use App\Models\Sermon;
use App\Models\User;
use App\Queries\RotaCalendarDisagreements;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\View\View;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * The Sunday rota (#1583): a year of leaders, preachers and readers that any admin can update.
 */
class ManageRota extends Component
{
    use WithAdminAuthorization, WithNotifications;

    #[Url(except: '')]
    public string $year = '';

    /** Show only coming services that still need somebody. */
    #[Url(except: false)]
    public bool $gaps = false;

    /**
     * Sundays without a gap that were asked for from a calendar warning while only gaps are shown.
     *
     * @var list<int>
     */
    #[Locked]
    public array $revealedSundays = [];

    /** Show the Sundays before last Sunday too. */
    public bool $showEarlier = false;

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

    public function updatedGaps(): void
    {
        $this->revealedSundays = [];
    }

    public function updatedYear(): void
    {
        $this->revealedSundays = [];
    }

    public function revealSunday(int $id): void
    {
        $this->revealedSundays = [...array_diff($this->revealedSundays, [$id]), $id];
    }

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

        $this->saveEntry($save, RotaServicePlan::query()->find($this->editingServiceId), $this->serviceForm);
    }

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

    public function addYear(AddRotaYear $add): void
    {
        $this->authorizeAdmin();

        $year = $this->selectedYear();
        $added = $add->execute($year);

        $this->success($added === 0 ? "Every service in {$year} is on the rota" : "Added {$added} Sundays in {$year}");
    }

    public function render(): View
    {
        $today = CarbonImmutable::now('Europe/London')->toDateString();
        $year = $this->selectedYear();
        $this->year = (string) $year;

        $all = RotaSunday::query()
            ->with(['latestChange', 'servicePlans.preacher', 'servicePlans.leaderProfile', 'servicePlans.childrensTalkProfile', 'servicePlans.latestChange'])
            ->whereYear('date', $year)
            ->orderBy('date')
            ->get();
        $recent = $this->sinceLastSunday($all);
        $coming = $all->filter(fn (RotaSunday $sunday): bool => $sunday->date->toDateString() >= $today);
        $dates = AddRotaYear::sundaysIn($year);
        $sundays = match (true) {
            $this->gaps => $coming->filter(fn (RotaSunday $sunday): bool => $sunday->hasGap() || in_array($sunday->id, $this->revealedSundays, true)),
            $this->showEarlier => $all,
            default => $recent,
        };

        $service = $this->editingServiceId === null ? null : RotaServicePlan::query()->with('sunday')->find($this->editingServiceId);
        $sunday = $this->editingSundayId === null ? null : RotaSunday::query()->find($this->editingSundayId);

        return view('livewire.admin.rota.manage-rota', [
            'sundays' => $sundays,
            'hasSundays' => $all->isNotEmpty(),
            'coverage' => RotaCoverage::of($all, $dates, $today),
            'today' => $today,
            'earlierCount' => $this->gaps ? 0 : $all->count() - $recent->count(),
            'comingId' => $coming->first()?->id,
            'yearOptions' => array_map(static fn (int $year): array => ['id' => $year, 'name' => (string) $year], $this->years()),
            'missingSundays' => $all->count() < count($dates),
            'missingServices' => RotaCoverage::of($all, $dates, '')->missing > 0,
            // Every coming Sunday, as the gaps filter must not hide a disagreement.
            'comingSundays' => $coming,
            'calendarWarnings' => app(RotaCalendarDisagreements::class)->for($coming),
            'editingService' => $service,
            'editingSunday' => $sunday,
            'history' => $this->history($service ?? $sunday),
            'preacherOptions' => $service === null ? [] : $this->preacherOptions($service),
            'nameSuggestions' => $service === null ? [] : $this->nameSuggestions(),
            'partnerSuggestions' => $service === null ? [] : $this->used('mission_partner'),
            'sermonSeriesSuggestions' => $service === null ? [] : $this->seriesSuggestions(TalkType::Sermon, 'sermon_series'),
            'talkSeriesSuggestions' => $service === null ? [] : $this->seriesSuggestions(TalkType::ChildrensTalk, 'childrens_talk_series'),
        ])->layout('layouts.admin', ['title' => 'Sunday rota', 'heading' => 'Sunday rota']);
    }

    /**
     * Last Sunday and everything after it, or the whole of a year that is over.
     *
     * @param  Collection<int, RotaSunday>  $sundays
     * @return Collection<int, RotaSunday>
     */
    private function sinceLastSunday(Collection $sundays): Collection
    {
        $lastSunday = self::comingSunday()->subWeek()->toDateString();
        $recent = $sundays->filter(fn (RotaSunday $sunday): bool => $sunday->date->toDateString() >= $lastSunday);

        return $recent->isEmpty() ? $sundays : $recent;
    }

    /** The year asked for, or the coming Sunday's: on 30 December that is already next year. */
    private function selectedYear(): int
    {
        $year = (int) $this->year;

        return in_array($year, $this->years(), true) ? $year : self::comingSunday()->year;
    }

    /** @return list<int> The years on the rota, with this year and next. */
    private function years(): array
    {
        $years = RotaSunday::query()->selectRaw('distinct year(date) as year')->pluck('year')->map(fn (mixed $year): int => (int) $year)->all();
        $thisYear = CarbonImmutable::now('Europe/London')->year;
        $years = array_unique([...$years, $thisYear, $thisYear + 1]);
        sort($years);

        return $years;
    }

    private static function comingSunday(): CarbonImmutable
    {
        $today = CarbonImmutable::now('Europe/London')->startOfDay();

        return $today->isSunday() ? $today : $today->next(CarbonImmutable::SUNDAY);
    }

    /** @return Collection<int, RotaChange> */
    private function history(RotaServicePlan|RotaSunday|null $entry): Collection
    {
        return $entry === null
            ? new Collection
            : RotaChange::query()->where($entry->changeKeys())->latest('id')->limit(50)->get();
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
