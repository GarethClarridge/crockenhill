{{-- A role somebody else usually does too. Blank follows them, so the name shown here is never saved. --}}
@php
    $source = $role->usuallyDoneBy($draft->service);
    $usual = $draft->usualPerson($role);
    $usually = match (true) {
        $usual !== null => "{$usual} ({$source->doing()})",
        $draft->not_held_here => 'Nobody, as there is no service here',
        default => "Whoever is {$source->doing()} (".($draft->needsCover($source) ? 'needs cover' : 'nobody yet').')',
    };
@endphp
<div
    wire:key="usual-{{ $role->value }}-{{ $openedVersion }}"
    x-data="{ choosing: false }"
    class="space-y-3"
    role="group"
    aria-label="{{ $role->label() }}"
    data-rota-usual="{{ $role->value }}"
>
    <div x-show="! choosing && ! $wire.serviceForm.{{ $field }}" x-cloak>
        <p class="mb-1 text-sm font-medium text-gray-700">{{ $label }}</p>
        <div class="flex flex-wrap items-center gap-x-4 gap-y-1">
            <p aria-live="polite">{{ $draft->needsCover($role) ? 'Nobody yet' : $usually }}</p>
            <x-form-button type="button" variant="outline" size="sm" class="min-h-11 lg:min-h-0" x-ref="choose"
                x-on:click="choosing = true; $nextTick(() => $root.querySelector('input').focus())">
                Choose someone else<span class="sr-only">: {{ $role->label() }}</span>
            </x-form-button>
        </div>
    </div>
    {{-- Emptying the box must not take it away from somebody still typing in it. --}}
    <div x-show="choosing || $wire.serviceForm.{{ $field }}" x-cloak x-on:focusin="choosing = true">
        <x-input :label="$label" wire:model="serviceForm.{{ $field }}" :list="($several ?? false) ? null : 'rota-names'"
            :placeholder="($several ?? false) ? 'Names, with commas between them' : null" autocomplete="off" />
        <div class="mt-1 flex flex-wrap items-center gap-x-4 gap-y-1 text-sm text-gray-600">
            <p>Usually: {{ $usually }}</p>
            <x-form-button type="button" variant="outline" size="sm" class="min-h-11 lg:min-h-0"
                x-on:click="$wire.serviceForm.{{ $field }} = null; choosing = false; $nextTick(() => $refs.choose.focus())">
                Use the usual person<span class="sr-only">: {{ $role->label() }}</span>
            </x-form-button>
        </div>
    </div>
    @include('livewire.admin.rota.partials.needs-cover')
</div>
