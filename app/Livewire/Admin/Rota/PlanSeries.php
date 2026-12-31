<?php

declare(strict_types=1);

namespace App\Livewire\Admin\Rota;

use App\Actions\PlanRotaSeries;
use App\Data\RotaSeriesRequest;
use App\Enums\RotaMaterial;
use App\Enums\SermonService;
use App\Exceptions\RotaEntryChangedElsewhere;
use App\Exceptions\RotaOperationAlreadySaved;
use App\Livewire\Forms\RotaSeriesFormData;
use App\Livewire\Traits\WithAdminAuthorization;
use App\Livewire\Traits\WithNotifications;
use App\Models\RotaServicePlan;
use App\Models\User;
use App\Support\BibleCanon;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Plans an ordered series of children's talks or sermons (#1603), opened from one of them on the rota.
 *
 * First the form, then a preview of every Sunday, then the save. Nothing is written before the save.
 */
class PlanSeries extends Component
{
    use WithAdminAuthorization, WithNotifications;

    public RotaSeriesFormData $form;

    /** The book to start “Books of the Bible” from. */
    public string $firstBook = 'Genesis';

    /** Whether the preview is shown. Touching the form goes back to it, so the preview always fits the form. */
    #[Locked]
    public bool $previewing = false;

    /**
     * Sundays left out in the preview, as Y-m-d.
     *
     * @var list<string>
     */
    #[Locked]
    public array $leftOut = [];

    /** What the preview on screen shows. A save goes ahead only if the rota still gives the same. */
    #[Locked]
    public string $signature = '';

    /** Sent with the save, so that sending it twice saves one series. */
    #[Locked]
    public string $token = '';

    /** Nothing is left to show while the page takes the dialog away. */
    #[Locked]
    public bool $saved = false;

    /** The last save was refused because the rota had changed, and the preview is a new one. */
    #[Locked]
    public bool $changedElsewhere = false;

    public function mount(RotaServicePlan $plan, string $material): void
    {
        $this->token = (string) Str::uuid();
        $this->form->material = (RotaMaterial::tryFrom($material) ?? RotaMaterial::ChildrensTalk)->value;
        $this->form->service = $plan->service->value;
        $this->form->name = (string) $plan->material($this->form->material())['series'];
        $this->form->firstSunday = $plan->sunday->date->toDateString();
    }

    public function updatedForm(mixed $value, string $field = ''): void
    {
        $this->backToForm();

        if (in_array($field, ['material', 'service', 'source'], true)) {
            $this->form->service = $this->form->service()->value;
            $this->form->chosen = [];
        }
    }

    /** Fills in the titles with the books of the Bible, from the chosen one on. They can then be edited. */
    public function fillBooks(): void
    {
        $books = array_column(app(BibleCanon::class)->allBooks(), 'name');
        $this->form->titles = implode("\n", array_slice($books, (int) array_search($this->firstBook, $books, true)));
        $this->form->name = trim($this->form->name) ?: 'Books of the Bible';
        $this->resetErrorBag();
    }

    public function preview(): void
    {
        $this->checkedRequest();
    }

    public function backToForm(): void
    {
        $this->reset('previewing', 'changedElsewhere');
    }

    /** Leaves a Sunday out of the preview, or uses it again. */
    public function toggleSunday(string $date): void
    {
        $this->changedElsewhere = false;
        $this->leftOut = in_array($date, $this->leftOut, true)
            ? array_values(array_diff($this->leftOut, [$date]))
            : array_values(array_intersect($this->form->sundays(), [...$this->leftOut, $date]));
    }

    public function save(PlanRotaSeries $plan): void
    {
        $this->authorizeAdmin();

        $user = auth()->user();

        if (! $this->previewing || ! $user instanceof User) {
            return;
        }

        $request = $this->checkedRequest();

        try {
            $plan->execute($request, $this->token, $this->signature, $user);
            $this->success("Saved the series “{$request->name}”");
        } catch (RotaEntryChangedElsewhere) {
            $this->changedElsewhere = true;

            return;
        } catch (RotaOperationAlreadySaved) {
            $this->warning('This series was already saved');
        }

        $this->saved = true;
        $this->dispatch('rota-series-closed');
    }

    /** Shows the preview, unless the form isn't right, or is no longer: its first Sunday may have passed. */
    private function checkedRequest(): RotaSeriesRequest
    {
        $this->backToForm();
        $request = $this->form->validatedRequest($this->leftOut);
        $this->previewing = true;

        return $request;
    }

    public function render(): View
    {
        $schedule = $this->previewing && ! $this->saved ? $this->form->request($this->leftOut)->schedule() : null;
        $this->signature = $schedule->signature ?? '';
        $isLinked = $this->form->source === RotaSeriesFormData::LINKED;

        return view('livewire.admin.rota.plan-series', [
            'schedule' => $schedule,
            'material' => $this->form->material(),
            'service' => $this->form->service(),
            'isLinked' => $isLinked,
            'materialOptions' => array_map(static fn (RotaMaterial $material): array => ['id' => $material->value, 'name' => $material->label()], RotaMaterial::cases()),
            'serviceOptions' => array_map(static fn (SermonService $service): array => ['id' => $service->value, 'name' => $service->label()], $this->form->material()->services()),
            'sundayOptions' => $this->previewing || $isLinked ? [] : array_map(static fn (string $date): array => ['id' => $date, 'name' => CarbonImmutable::parse($date)->format('j F Y')], $this->form->sundays()),
            'bookOptions' => array_map(static fn (array $book): array => ['id' => $book['name'], 'name' => $book['name']], app(BibleCanon::class)->allBooks()),
            'linkable' => $isLinked && ! $this->previewing ? $this->form->linkable() : [],
            'lastSunday' => $schedule === null || $schedule->waiting === [] ? null : last($this->form->sundays()),
        ]);
    }
}
