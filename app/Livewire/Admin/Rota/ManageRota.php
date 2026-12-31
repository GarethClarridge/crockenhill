<?php

declare(strict_types=1);

namespace App\Livewire\Admin\Rota;

use App\Actions\AddRotaSundays;
use App\Data\RotaCoverage;
use App\Data\RotaDateRange;
use App\Livewire\Admin\Rota\Concerns\OpensRotaSeries;
use App\Livewire\Traits\WithAdminAuthorization;
use App\Livewire\Traits\WithNotifications;
use App\Livewire\Traits\WithSchoolTerms;
use App\Models\RotaSunday;
use App\Queries\RotaCalendarDisagreements;
use App\Services\Rota\RotaDateLabels;
use Carbon\CarbonImmutable;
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
    use OpensRotaSeries, WithAdminAuthorization, WithNotifications, WithSchoolTerms;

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
     * Sundays that were asked for, from a calendar warning or on the way back from a Sunday's own page.
     * They are shown whether or not they have a gap, and the last one takes the focus.
     *
     * @var list<int>
     */
    #[Locked]
    public array $revealedSundays = [];

    public function mount(): void
    {
        // Older links and bookmarks ask for a year this way.
        $year = request()->query('year');

        if (is_string($year)) {
            $this->redirectRoute('admin.rota.index', array_filter(['dates' => $year, 'gaps' => $this->gaps ? 'true' : null]));
        }

        $this->show($this->range());

        // The page for one Sunday sends people back to it, though it may have no gap any more.
        $sunday = request()->query('sunday');
        $this->revealDate(is_string($sunday) ? RotaDateRange::sunday($sunday) : null);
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

        if ($this->gaps) {
            $this->revealDate(RotaDateRange::comingSunday());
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

    private function revealDate(?CarbonImmutable $date): void
    {
        $id = $date === null ? null : RotaSunday::query()->where('date', $date->toDateString())->value('id');

        if ($id !== null) {
            $this->revealSunday($id);
        }
    }

    public function revealSunday(int $id): void
    {
        $this->revealedSundays = [...array_diff($this->revealedSundays, [$id]), $id];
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
            ? $all->filter(fn (RotaSunday $sunday): bool => ($sunday->hasGap() && $sunday->date->toDateString() >= $today) || in_array($sunday->id, $this->revealedSundays, true))
            : $all;
        $coverage = RotaCoverage::of($all, $expected, $today);
        $comingSunday = RotaDateRange::comingSunday()->toDateString();
        $dateLabels = app(RotaDateLabels::class);

        return view('livewire.admin.rota.manage-rota', [
            ...$this->seriesViewData(),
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
            ...$this->editorData(),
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
}
