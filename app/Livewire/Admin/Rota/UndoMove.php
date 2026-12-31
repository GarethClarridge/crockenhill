<?php

declare(strict_types=1);

namespace App\Livewire\Admin\Rota;

use App\Actions\UndoRotaMove;
use App\Data\RotaUndo;
use App\Exceptions\RotaEntryChangedElsewhere;
use App\Exceptions\RotaOperationAlreadySaved;
use App\Livewire\Traits\WithAdminAuthorization;
use App\Livewire\Traits\WithNotifications;
use App\Models\RotaOperation;
use App\Models\User;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Livewire\Attributes\Locked;
use Livewire\Component;

/** Shows what undoing a move of a series would put back, or why it can't be undone, and undoes it once confirmed (#1604). */
class UndoMove extends Component
{
    use WithAdminAuthorization, WithNotifications;

    #[Locked]
    public int $operationId;

    /** {@see MoveSeries::$signature}, as are the rest. */
    #[Locked]
    public string $signature = '';

    #[Locked]
    public string $token = '';

    #[Locked]
    public bool $saved = false;

    #[Locked]
    public bool $changedElsewhere = false;

    public function mount(RotaOperation $operation): void
    {
        $this->operationId = $operation->id;
        $this->token = (string) Str::uuid();
    }

    public function save(UndoRotaMove $undo): void
    {
        $this->authorizeAdmin();

        $user = auth()->user();

        if (! $user instanceof User) {
            return;
        }

        try {
            $undo->execute(RotaOperation::query()->findOrFail($this->operationId), $this->token, $this->signature, $user);
        } catch (RotaEntryChangedElsewhere) {
            $this->changedElsewhere = true;

            return;
        } catch (RotaOperationAlreadySaved) {
            $this->warning('This was already undone');
            $this->finish();

            return;
        }

        $this->success('Move undone');
        $this->finish();
    }

    private function finish(): void
    {
        $this->saved = true;
        $this->dispatch('rota-moved');
    }

    public function render(): View
    {
        $undo = $this->saved ? null : RotaUndo::of($this->operationId);
        $this->signature = $undo->signature ?? '';

        return view('livewire.admin.rota.undo-move', ['undo' => $undo]);
    }
}
