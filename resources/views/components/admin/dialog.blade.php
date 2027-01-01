@props(['title', 'close', 'submit' => null])
{{-- A dialog over an admin page. `close` is the JavaScript that takes it away, for Escape. With `submit`, a Livewire action, it is a form. --}}
<div
    {{ $attributes->merge(['class' => 'fixed inset-0 z-[90] flex items-end justify-center bg-black/50 sm:items-center sm:p-6']) }}
    x-data="{ open: true }"
    x-trap.noscroll="open"
    x-on:keydown.escape.window="{{ $close }}"
    role="dialog"
    aria-modal="true"
    aria-labelledby="admin-dialog-heading"
>
    <{{ $submit ? 'form' : 'div' }}
        @if($submit) wire:submit="{{ $submit }}" @endif
        class="flex max-h-full w-full max-w-2xl flex-col rounded-t-lg bg-white shadow-xl sm:rounded-lg"
    >
        <h2 id="admin-dialog-heading" class="border-b border-gray-200 px-4 py-3 font-display text-2xl sm:px-6">{{ $title }}</h2>
        <div class="space-y-5 overflow-y-auto px-4 py-4 sm:px-6">{{ $slot }}</div>
        <div class="flex flex-wrap justify-end gap-2 border-t border-gray-200 px-4 py-3 sm:px-6">{{ $buttons }}</div>
    </{{ $submit ? 'form' : 'div' }}>
</div>
