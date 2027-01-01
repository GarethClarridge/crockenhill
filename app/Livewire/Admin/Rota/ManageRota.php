<?php

declare(strict_types=1);

namespace App\Livewire\Admin\Rota;

use App\Actions\AddRotaSundays;
use App\Actions\SaveRotaEntry;
use App\Data\RotaCoverage;
use App\Data\RotaDateRange;
use App\Enums\TalkType;
use App\Exceptions\RotaEntryChangedElsewhere;
use App\Livewire\Forms\RotaServiceFormData;
use App\Livewire\Forms\RotaSundayFormData;
use App\Livewire\Traits\WithAdminAuthorization;
use App\Livewire\Traits\WithNotifications;
use App\Livewire\Traits\WithSchoolTerms;
use App\Models\Preacher;
use App\Models\RotaChange;
use App\Models\RotaServicePlan;
use App\Models\RotaSunday;
use App\Models\Sermon;
use App\Models\User;
use App\Queries\RotaCalendarDisagreements;
use App\Services\Rota\RotaDateLabels;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Str;
use Illuminate\View\View;
use InvalidArgumentException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * The Sunday rota (#1583): who leads, preaches and reads over a range of dates, for any admin to update.
 */
class ManageRota extends Component
{
    use WithAdminAuthorization, WithNotifications, WithSchoolTerms;

    /**
     * The dates shown, as a {@see RotaDateRange} key. It is one value because the browser's history
     * keeps each address value as a step of its own.
     */
    #[Url(except: '', history: true)]
    public string $dates = '';

    /** What is in the “Choose dates” form. The two dates change nothing until they are sent. */
    public string $chosenYear = '';

    public string $chosenFrom = '';

    public string $chosenTo = '';

    /** Show only coming services that still need somebody. */
    #[Url(except: false, history: true)]
    public bool $gaps = false;

    /**
     * Sundays without a gap that were asked for from a calendar warning while only gaps are shown.
     *
     * @var list<int>
     */
    #[Locked]
    public array $revealedSundays = [];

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

    public function mount(): void
    {
        // Older links and bookmarks ask for a year this way.
        $year = request()->query('year');

        if (is_string($year)) {
            $this->redirectRoute('admin.rota.index', array_filter(['dates' => $year, 'gaps' => $this->gaps ? 'true' : null]));
        }

        $this->show($this->range());
    }

    public function updated(string $property): void
    {
        match ($property) {
            'gaps' => $this->revealedSundays = [],
            'dates' => $this->show($this->range()),
            'chosenYear' => $this->show($this->range($this->chosenYear)),
            default => null,
        };
    }

    public function thisSunday(): void
    {
        $this->show(RotaDateRange::upcoming());
        $coming = $this->gaps ? RotaSunday::query()->where('date', RotaDateRange::comingSunday()->toDateString())->value('id') : null;

        if ($coming !== null) {
            $this->revealSunday($coming);
        }
    }

    public function previousDates(): void
    {
        $this->show($this->range()->previous() ?? $this->range());
    }

    public function nextDates(): void
    {
        $this->show($this->range()->next() ?? $this->range());
    }

    public function showChosenDates(): void
    {
        try {
            $this->show(RotaDateRange::between($this->chosenFrom, $this->chosenTo));
        } catch (InvalidArgumentException $exception) {
            $this->addError('chosenTo', $exception->getMessage());
        }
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

    /** Adds what is missing from today on. Sundays that have passed are never filled in. */
    public function addSundays(AddRotaSundays $add): void
    {
        $this->authorizeAdmin();

        $range = $this->range()->fromToday();

        if ($range === null) {
            return;
        }

        $added = $add->execute($range);

        $this->success($added === 0
            ? "Every service is on the rota, {$range->inWords()}"
            : "Added {$added} ".Str::plural('Sunday', $added).", {$range->inWords()}");
    }

    public function render(): View
    {
        $range = $this->range();
        $today = RotaDateRange::today()->toDateString();
        $expected = $range->sundays();

        $all = RotaSunday::query()
            ->with(['latestChange', 'servicePlans.preacher', 'servicePlans.leaderProfile', 'servicePlans.childrensTalkProfile', 'servicePlans.latestChange'])
            ->whereBetween('date', [$range->from->toDateString(), $range->to->toDateString()])
            ->orderBy('date')
            ->get();
        $coming = $all->filter(fn (RotaSunday $sunday): bool => $sunday->date->toDateString() >= $today);
        $sundays = $this->gaps
            ? $coming->filter(fn (RotaSunday $sunday): bool => $sunday->hasGap() || in_array($sunday->id, $this->revealedSundays, true))
            : $all;
        $coverage = RotaCoverage::of($all, $expected, $today);
        $comingSunday = RotaDateRange::comingSunday()->toDateString();
        $dateLabels = app(RotaDateLabels::class);

        $service = $this->editingServiceId === null ? null : RotaServicePlan::query()->with('sunday')->find($this->editingServiceId);
        $sunday = $this->editingSundayId === null ? null : RotaSunday::query()->find($this->editingSundayId);

        return view('livewire.admin.rota.manage-rota', [
            'sundays' => $sundays,
            'datesInWords' => $range->inWords(),
            'datesTitle' => $range->title(),
            'dateLabels' => $dateLabels,
            'dateLabelLimits' => $dateLabels->limits($range),
            ...$this->termControls(),
            'hasPrevious' => $range->previous() !== null,
            'hasNext' => $range->next() !== null,
            'hasDates' => $expected !== [],
            'hasSundays' => $all->isNotEmpty(),
            'coverage' => $coverage,
            'today' => $today,
            'comingId' => $all->first(fn (RotaSunday $sunday): bool => $sunday->date->toDateString() === $comingSunday)?->id,
            'yearOptions' => array_map(static fn (int $year): array => ['id' => $year, 'name' => (string) $year], $this->years($range)),
            'missingDates' => $coverage->missing > 0 ? $range->fromToday()?->inWords() : null,
            'missingSundays' => $coming->count() < count($range->fromToday()?->sundays() ?? []),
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

    /** The dates asked for, or the usual view when they can't be shown. */
    private function range(?string $key = null): RotaDateRange
    {
        try {
            return RotaDateRange::fromKey($key ?? $this->dates);
        } catch (InvalidArgumentException) {
            return RotaDateRange::upcoming();
        }
    }

    /** The form starts again from the dates shown. */
    private function show(RotaDateRange $range): void
    {
        $this->dates = $range->key();
        $this->chosenYear = (string) $range->wholeYear();
        $this->chosenTerm = $range->term->key ?? '';
        $this->chosenFrom = $range->from->toDateString();
        $this->chosenTo = $range->to->toDateString();
        $this->revealedSundays = [];
        $this->resetErrorBag(['chosenTo', 'chosenTerm']);
    }

    /** @return list<int> The years on the rota, with this year, next year and the one shown */
    private function years(RotaDateRange $range): array
    {
        $years = RotaSunday::query()->selectRaw('distinct year(date) as year')->pluck('year')->map(fn (mixed $year): int => (int) $year)->all();
        $thisYear = RotaDateRange::today()->year;
        $years = array_unique(array_filter([...$years, $thisYear, $thisYear + 1, $range->wholeYear()]));
        sort($years);

        return $years;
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
