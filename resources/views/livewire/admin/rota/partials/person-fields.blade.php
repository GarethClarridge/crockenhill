{{-- Choose a preacher, or type the name of someone who isn't one. --}}
<div class="grid gap-4 sm:grid-cols-2">
    <x-select :label="$label" wire:model="serviceForm.{{ $chosen }}" placeholder="Not chosen, or not on this list" :options="$preacherOptions" />
    <div wire:show="! serviceForm.{{ $chosen }}">
        <x-input :label="$label.', if not on the list'" wire:model="serviceForm.{{ $typed }}" list="rota-names" autocomplete="off" />
    </div>
</div>
