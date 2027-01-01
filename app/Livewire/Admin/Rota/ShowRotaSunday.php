<?php

declare(strict_types=1);

namespace App\Livewire\Admin\Rota;

use App\Data\RotaCoverage;
use App\Data\RotaDateRange;
use App\Enums\CalendarServiceStatus;
use App\Enums\SermonService;
use App\Livewire\Admin\Rota\Concerns\OpensRotaSeries;
use App\Livewire\Traits\WithAdminAuthorization;
use App\Livewire\Traits\WithNotifications;
use App\Models\ChurchService;
use App\Models\RotaServicePlan;
use App\Models\RotaSunday;
use App\Presenters\RotaServiceRecordPresenter;
use App\Queries\RotaCalendarDisagreements;
use App\Services\Calendar\SundayServiceCalendar;
use App\Services\Rota\RotaDateLabels;
use Carbon\CarbonImmutable;
use Illuminate\View\View;
use InvalidArgumentException;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * One Sunday from the rota (#1602): both services, what still needs arranging, and what has arrived
 * for each. Opening it creates nothing, whether or not the Sunday is on the rota.
 */
class ShowRotaSunday extends Component
{
    use OpensRotaSeries, WithAdminAuthorization, WithNotifications;

    /** The Sunday, as Y-m-d. */
    #[Locked]
    public string $date = '';

    /** The service to go straight to, `morning` or `evening`. */
    #[Locked]
    public string $focus = '';

    /** The dates and filter of the rota this was opened from, to go back to. */
    #[Locked]
    public string $dates = '';

    #[Locked]
    public bool $gaps = false;

    public function mount(string $date): void
    {
        $sunday = RotaDateRange::sunday($date);
        abort_if($sunday === null, 404);

        $asked = array_filter(request()->only(['service', 'dates', 'gaps']), is_string(...));

        $this->date = $sunday->toDateString();
        $this->focus = $asked['service'] ?? '';
        $this->dates = $asked['dates'] ?? '';
        $this->gaps = filter_var($asked['gaps'] ?? '', FILTER_VALIDATE_BOOLEAN);
    }

    /** The address for the Sunday of a recorded service, or null when the rota never has that service. */
    public static function urlFor(ChurchService $service): ?string
    {
        $date = $service->date->toDateString();

        return in_array($service->service, RotaServicePlan::SERVICES, true) && RotaDateRange::sunday($date) !== null
            ? route('admin.rota.show', ['date' => $date, 'service' => $service->service->value])
            : null;
    }

    public function render(RotaServiceRecordPresenter $records, RotaCalendarDisagreements $disagreements, SundayServiceCalendar $calendar): View
    {
        $day = CarbonImmutable::parse($this->date, 'UTC');
        $isComing = $day->gte(RotaDateRange::today());
        $sunday = RotaSunday::query()
            ->with(['latestChange', 'servicePlans.preacher', 'servicePlans.leaderProfile', 'servicePlans.childrensTalkProfile', 'servicePlans.latestChange'])
            ->where('date', $this->date)
            ->first();
        $found = collect($sunday === null ? [] : [$sunday]);
        $readings = $isComing ? $calendar->read([$this->date])[$this->date] : [];
        $services = [];

        foreach (RotaServicePlan::SERVICES as $service) {
            $services[] = [
                'service' => $service,
                'plan' => $sunday?->planFor($service),
                'record' => $records->present($this->date, $service),
                'calendarIsUnclear' => ($readings[$service->value]->status ?? null) === CalendarServiceStatus::Unknown,
            ];
        }

        return view('livewire.admin.rota.show-rota-sunday', [
            'day' => $day,
            'isComing' => $isComing,
            'sunday' => $sunday,
            'services' => $services,
            'coverage' => RotaCoverage::of($found, [$this->date], $this->date),
            'calendarWarnings' => $isComing ? $disagreements->for($found) : [],
            'otherService' => ChurchService::query()->whereDate('date', $this->date)->where('service', SermonService::Other)->first(),
            'rotaUrl' => $this->rotaUrl($day),
            'dateLabels' => app(RotaDateLabels::class),
            'today' => RotaDateRange::today()->toDateString(),
            ...$this->editorData(),
            ...$this->seriesViewData(),
        ])->layout('layouts.admin', [
            'title' => $day->format('l j F Y').' — Sunday rota',
            'heading' => $day->format('l j F Y'),
            'breadcrumbHeading' => $day->format('j F Y'),
        ]);
    }

    /** Back to the same dates and filter, at this Sunday. From elsewhere, to the first dates that have it. */
    private function rotaUrl(CarbonImmutable $day): string
    {
        try {
            $range = RotaDateRange::fromKey($this->dates);
        } catch (InvalidArgumentException) {
            $range = RotaDateRange::upcoming();
        }

        return route('admin.rota.index', array_filter([
            'dates' => $range->includes($day) ? $range->key() : (string) $day->year,
            'gaps' => $this->gaps ? 'true' : null,
            'sunday' => $this->date,
        ]));
    }
}
