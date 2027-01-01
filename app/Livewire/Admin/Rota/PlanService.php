<?php

declare(strict_types=1);

namespace App\Livewire\Admin\Rota;

use App\Actions\SaveRotaEntry;
use App\Data\PlannedServiceItem;
use App\Enums\RotaRole;
use App\Enums\ServiceSectionType;
use App\Exceptions\RotaEntryChangedElsewhere;
use App\Livewire\Forms\RotaServiceOrderFormData;
use App\Livewire\Traits\WithAdminAuthorization;
use App\Livewire\Traits\WithNotifications;
use App\Models\RotaChange;
use App\Models\RotaServiceOrder;
use App\Models\RotaServicePlan;
use App\Models\Song;
use App\Models\User;
use App\Presenters\OrderOfServiceEmailPresenter;
use App\Services\Song\SongSuggestions;
use Illuminate\Support\Collection;
use Illuminate\View\View;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Plans one service on the rota (#1587): its order, songs and sermon points, and the email made from them.
 *
 * Who does what, the passage and the titles are the rota's, shown as they are now and changed there.
 */
class PlanService extends Component
{
    use WithAdminAuthorization, WithNotifications;

    #[Locked]
    public int $planId;

    public RotaServiceOrderFormData $form;

    /** The version of the order when the page was filled in. */
    #[Locked]
    public int $openedVersion = 0;

    /** What to add next: a {@see ServiceSectionType} or, for a part the rota fills in, a {@see RotaRole}. */
    public string $newKind = 'song';

    /** The key of the item to add it before, or blank for the end. */
    public string $newPlace = '';

    /** The key of the song being looked for. */
    #[Locked]
    public ?string $searchingFor = null;

    /** What just moved, for a screen reader. */
    #[Locked]
    public string $announcement = '';

    public function mount(RotaServicePlan $plan): void
    {
        $this->planId = $plan->id;
        $this->reopen();
    }

    /** Drop what was typed and show what is saved now. */
    public function reopen(): void
    {
        $order = $this->order();

        $this->form->setOrder($order);
        $this->openedVersion = $order->version;
        $this->reset('newKind', 'newPlace', 'searchingFor', 'announcement');
        $this->resetErrorBag();
    }

    public function addItem(?string $kind = null): void
    {
        $kind ??= $this->newKind;
        $role = RotaRole::tryFrom($kind);
        $type = ServiceSectionType::tryFrom($kind);
        $item = match (true) {
            ! array_key_exists($kind, $this->kinds($this->order()->plan)) => null,
            $role !== null => PlannedServiceItem::fromRota($role),
            $type !== null => PlannedServiceItem::typed($type),
            default => null,
        };

        if ($item !== null) {
            $key = $this->form->addItem($item, $this->newPlace);
            $this->reset('newKind', 'newPlace');
            $this->place($key, 'added');
        }
    }

    public function removeItem(string $key): void
    {
        $item = $this->form->plannedItems()[$key] ?? null;
        $next = $this->form->removeItem($key);
        $this->resetErrorBag("form.items.{$key}.title");
        $this->newPlace = $this->newPlace === $key ? '' : $this->newPlace;
        $this->announcement = $item === null ? '' : "{$item->label()} removed.";
        $this->dispatch('service-item-placed', key: $next, moved: null);
    }

    public function moveItem(string $key, string $direction): void
    {
        $by = ['up' => -1, 'down' => 1][$direction] ?? null;

        if ($by !== null && $this->form->moveItem($key, $by)) {
            $this->place($key, $direction);
        }
    }

    /** Typing looks for a song. Choosing one is a separate step, so nothing is linked by a guess. */
    public function updated(string $property): void
    {
        if (preg_match('/^form\.items\.(\w+)\.title$/', $property, $matches) === 1) {
            $this->searchingFor = $matches[1];
            $this->form->titleTyped($matches[1]);
        }
    }

    public function chooseSong(string $key, int $songId): void
    {
        $song = Song::query()->find($songId);

        if ($song !== null) {
            $this->form->chooseSong($key, $song);
            $this->searchingFor = null;
            $this->place($key, null);
        }
    }

    public function changeSong(string $key): void
    {
        $this->form->chooseSong($key, null);
        $this->searchingFor = $key;
        $this->place($key, null);
    }

    public function save(SaveRotaEntry $save): void
    {
        $this->authorizeAdmin();

        $user = auth()->user();

        if (! $user instanceof User) {
            return;
        }

        $attributes = $this->form->validatedAttributes();
        $order = RotaServiceOrder::query()->firstOrCreate(['rota_service_plan_id' => $this->planId]);

        try {
            $changed = $save->execute($order, $this->openedVersion, $attributes, $user);
        } catch (RotaEntryChangedElsewhere) {
            // The page says so as it is shown again.
            return;
        }

        // The boxes stay as they are, as somebody may already be typing in one.
        $this->openedVersion += $changed ? 1 : 0;
        $this->searchingFor = null;
        $this->success($changed ? 'Plan saved' : 'Nothing had changed');
    }

    public function render(OrderOfServiceEmailPresenter $emails): View
    {
        $order = $this->order();
        $plan = $order->plan;
        $items = $this->form->plannedItems();
        $songs = $this->songs($items);
        $date = $plan->sunday->date->toDateString();
        $title = "{$plan->service->label()} service, {$plan->sunday->date->format('j F Y')}";

        return view('livewire.admin.rota.plan-service', [
            'title' => $title,
            'order' => $order,
            'plan' => $plan,
            'items' => $items,
            'songs' => $songs,
            'lines' => array_map(static fn (PlannedServiceItem $item): ?string => $item->role === null ? null : $emails->rotaWords($item->role, $plan), $items),
            'suggestions' => $this->suggestions($items),
            'kinds' => $this->kinds($plan),
            'missing' => $this->missing($plan, $items),
            'songsToChoose' => count(array_filter($items, static fn (PlannedServiceItem $item): bool => $item->isSongToChoose())),
            'changedElsewhere' => $order->version !== $this->openedVersion,
            'hasUnsavedChanges' => $this->form->differsFrom($order),
            'email' => $emails->email($order),
            'history' => RotaChange::query()->with('operation')->where($plan->changeKeys())->latest('id')->limit(50)->get(),
            'rotaLink' => route('admin.rota.show', ['date' => $date, 'service' => $plan->service->value]),
        ])->layout('layouts.admin', ['title' => $title, 'heading' => $title]);
    }

    /** What is saved now, with the rota as it is now. */
    private function order(): RotaServiceOrder
    {
        return RotaServiceOrder::forPlan(RotaServicePlan::query()
            ->with(['sunday', 'preacher', 'leaderProfile', 'childrensTalkProfile'])
            ->findOrFail($this->planId));
    }

    private function place(string $key, ?string $moved): void
    {
        $item = $this->form->plannedItems()[$key] ?? null;
        $place = ($this->form->placeOf($key) ?? 0) + 1;

        $this->announcement = $item === null ? '' : "{$item->label()} is item {$place} of ".count($this->form->items).'.';
        $this->dispatch('service-item-placed', key: $key, moved: $moved);
    }

    /** @return array<string, string> What can be added. The rota fills in each of its parts once */
    private function kinds(RotaServicePlan $plan): array
    {
        $kinds = [
            ServiceSectionType::Song->value => 'Song',
            ServiceSectionType::Prayer->value => 'Prayer',
            ServiceSectionType::Welcome->value => 'Welcome',
            ServiceSectionType::Notices->value => 'Notices',
        ];

        foreach ($this->unusedParts($plan, $this->form->plannedItems()) as $item) {
            $kinds[$item->role->value ?? ''] = $item->label();
        }

        return [
            ...$kinds,
            ServiceSectionType::BibleReading->value => 'Another Bible reading',
            ServiceSectionType::ShortTalk->value => 'Another talk',
            ServiceSectionType::Other->value => 'Something else',
        ];
    }

    /**
     * Parts of the service on the rota that have no place in the order. A Bible reading is not one, as
     * the passage may be read in the sermon.
     *
     * @param  array<string, PlannedServiceItem>  $items
     * @return array<string, string>
     */
    private function missing(RotaServicePlan $plan, array $items): array
    {
        $missing = [];

        foreach ($this->unusedParts($plan, $items) as $item) {
            if ($item->role !== null && $item->role !== RotaRole::Reader) {
                $missing[$item->role->value] = $item->label();
            }
        }

        return $missing;
    }

    /**
     * @param  array<string, PlannedServiceItem>  $items
     * @return list<PlannedServiceItem>
     */
    private function unusedParts(RotaServicePlan $plan, array $items): array
    {
        $used = array_map(static fn (PlannedServiceItem $item): ?RotaRole => $item->role, $items);
        $parts = array_filter(PlannedServiceItem::ROTA_ROLES, static fn (RotaRole $role): bool => $plan->hasRole($role) && ! in_array($role, $used, true));

        return array_values(array_filter(array_map(PlannedServiceItem::fromRota(...), $parts)));
    }

    /**
     * @param  array<string, PlannedServiceItem>  $items
     * @return Collection<int, Song>
     */
    private function songs(array $items): Collection
    {
        return (new RotaServiceOrder)->fill(['items' => array_values($items)])->songs();
    }

    /**
     * @param  array<string, PlannedServiceItem>  $items
     * @return Collection<int, Song>|null Null when no song is being looked for
     */
    private function suggestions(array $items): ?Collection
    {
        $item = $items[$this->searchingFor ?? ''] ?? null;

        return $item?->type === ServiceSectionType::Song && $item->title !== null && $item->songId === null
            ? app(SongSuggestions::class)->for($item->title)
            : null;
    }
}
