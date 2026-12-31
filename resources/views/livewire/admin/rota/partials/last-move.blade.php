{{-- The move just saved. It takes the focus, as the dialog that saved it is gone. --}}
@if($lastMove)
    <x-alert type="success" title="Saved" wire:key="rota-last-move-{{ $lastMove->id }}" tabindex="-1" x-data x-init="setTimeout(() => $el.focus(), 50)" class="focus:outline-none focus-visible:ring-2 focus-visible:ring-cbc-teal" data-print-hide data-rota-last-move>
        <p>{{ $lastMove->description }}.</p>
        <x-form-button type="button" variant="outline" size="sm" class="mt-2 min-h-11 lg:min-h-9" wire:click="undoMove({{ $lastMove->id }})">Undo this move</x-form-button>
    </x-alert>
@endif
