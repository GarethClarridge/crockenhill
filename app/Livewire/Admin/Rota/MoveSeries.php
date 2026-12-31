<?php

declare(strict_types=1);

namespace App\Livewire\Admin\Rota;

use App\Actions\MoveRotaSeries;
use App\Data\RotaMove;
use App\Data\RotaMoveRequest;
use App\Exceptions\RotaEntryChangedElsewhere;
use App\Exceptions\RotaOperationAlreadySaved;
use App\Livewire\Traits\WithAdminAuthorization;
use App\Livewire\Traits\WithNotifications;
use App\Models\RotaServicePlan;
use App\Models\User;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Asks what to do with a series that an edit affects, or finds dates for one (#1604). It shows every
 * Sunday before and after, and saves the edit and the move together, once, when they are confirmed.
 */
class MoveSeries extends Component
{
    use WithAdminAuthorization, WithNotifications;

    #[Locked]
    public ?int $planId = null;

    #[Locked]
    public int $version = 0;

    /** @var array<string, mixed> The edited service's new values, checked and not saved yet */
    #[Locked]
    public array $edit = [];

    #[Locked]
    public ?int $seriesId = null;

    /** @var array<string, mixed> What was chosen for the talk and for the sermon */
    public array $choices = [];

    /** @var array<string, mixed> Whether the speakers move too */
    public array $withSpeakers = [];

    /** What the preview on screen shows. A save goes ahead only if the rota still gives the same. */
    #[Locked]
    public string $signature = '';

    /** Sent with the save, so that sending it twice saves it once. */
    #[Locked]
    public string $token = '';

    /** Nothing is left to show while the page takes the dialog away. */
    #[Locked]
    public bool $saved = false;

    /** The last save was refused because the rota had changed, and the preview is a new one. */
    #[Locked]
    public bool $changedElsewhere = false;

    public function mount(): void
    {
        $this->token = (string) Str::uuid();
    }

    public function updated(): void
    {
        $this->changedElsewhere = false;
    }

    public function save(MoveRotaSeries $move): void
    {
        $this->authorizeAdmin();

        $user = auth()->user();

        // The page offers no save while something is in the way, but Enter in the form still sends one.
        if (! $user instanceof User || $this->move()?->canBeSaved() === false) {
            return;
        }

        try {
            $operation = $move->execute($this->request(), $this->token, $this->signature, $user);
        } catch (RotaEntryChangedElsewhere) {
            $this->changedElsewhere = true;

            return;
        } catch (RotaOperationAlreadySaved) {
            $this->warning('This was already saved');
            $this->saved = true;
            $this->dispatch('rota-moved');

            return;
        }

        // The page says so itself after a move, beside the way to undo it.
        if ($operation === null) {
            $this->success('Rota updated');
        }

        $this->saved = true;
        $this->dispatch('rota-moved', operationId: $operation?->id);
    }

    private function request(): RotaMoveRequest
    {
        return new RotaMoveRequest(
            $this->planId,
            $this->version,
            $this->edit,
            $this->seriesId,
            array_filter($this->choices, is_string(...)),
            array_map(static fn (mixed $with): bool => filter_var($with, FILTER_VALIDATE_BOOLEAN), $this->withSpeakers),
        );
    }

    /** Null when the edited service was changed by somebody else, or no series is affected any more. */
    private function move(): ?RotaMove
    {
        try {
            $move = $this->saved ? null : $this->request()->preview();
        } catch (RotaEntryChangedElsewhere) {
            return null;
        }

        return $move?->series === [] ? null : $move;
    }

    public function render(): View
    {
        $move = $this->move();
        $this->signature = $move->signature ?? '';

        foreach ($move->series ?? [] as $series) {
            $this->choices[$series->series->material->value] = $series->choice->value;
            $this->withSpeakers[$series->series->material->value] = $series->withSpeakers;
        }

        return view('livewire.admin.rota.move-series', [
            'move' => $move,
            'plan' => $this->planId === null ? null : RotaServicePlan::query()->with('sunday')->find($this->planId),
        ]);
    }
}
