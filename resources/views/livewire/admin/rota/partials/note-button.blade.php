<button
    type="button"
    wire:click="editSunday({{ $sunday->id }})"
    data-print-hide
    class="inline-flex min-h-11 items-center rounded text-left text-sm text-cbc-teal-dark underline focus:outline-none focus-visible:ring-2 focus-visible:ring-cbc-teal lg:min-h-6"
>
    {{ $sunday->notes ? 'Edit note' : 'Add a note' }}<span class="sr-only"> for {{ $sunday->date->format('j F Y') }}</span>
</button>
