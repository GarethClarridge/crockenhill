{{-- The name and the call to action are one button, so either can be pressed. --}}
<button
    type="button"
    wire:click="editService({{ $plan->id }})"
    class="group inline-flex min-h-11 flex-col items-start gap-1 rounded py-1 text-left lg:py-0 focus:outline-none focus-visible:ring-2 focus-visible:ring-cbc-teal focus-visible:ring-offset-2 print:min-h-0 print:py-0"
>
    <span class="font-semibold text-gray-900">{{ $plan->service->label() }}<span class="sr-only"> service on {{ $sunday->date->format('j F Y') }}</span></span>
    <span
        class="inline-flex items-center gap-1 whitespace-nowrap rounded-md border border-cbc-teal-dark bg-white px-2 py-0.5 text-xs font-semibold text-cbc-teal-dark group-hover:bg-cbc-teal-dark group-hover:text-white"
        data-print-hide
    >
        @if($plan->hasDetails())
            <x-heroicon-o-pencil-square class="h-3.5 w-3.5" aria-hidden="true" />Edit
        @else
            <x-heroicon-o-plus class="h-3.5 w-3.5" aria-hidden="true" />Add details
        @endif
    </span>
</button>
