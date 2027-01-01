{{-- The name and the call to action are one button, so either can be pressed. In the table the column gives the name. --}}
{{-- In the table, the plan's link goes beside the button unless the details need that width. --}}
<div @class(['flex items-start gap-x-1 print:hidden', 'flex-col' => ($nameShown ?? true) || $plan->hasDetails()])>
<button
    type="button"
    wire:click="editService({{ $plan->id }})"
    class="group inline-flex shrink-0 min-h-11 flex-col items-start gap-1 rounded py-1 text-left lg:min-h-6 lg:py-0 focus:outline-none focus-visible:ring-2 focus-visible:ring-cbc-teal focus-visible:ring-offset-2 print:hidden"
>
    <span @class(['font-semibold text-gray-900', 'sr-only' => ! ($nameShown ?? true)])>{{ $plan->service->label() }}<span class="sr-only"> service on {{ $sunday->date->format('j F Y') }}</span></span>
    <span
        class="inline-flex items-center gap-1 whitespace-nowrap rounded-md border border-cbc-teal-dark bg-white px-2 py-0.5 text-xs font-semibold text-cbc-teal-dark group-hover:bg-cbc-teal-dark group-hover:text-white"
    >
        @if($plan->hasDetails())
            <x-heroicon-o-pencil-square class="h-3.5 w-3.5" aria-hidden="true" />Edit
        @else
            <x-heroicon-o-plus class="h-3.5 w-3.5" aria-hidden="true" />Add details
        @endif
    </span>
</button>
@unless($plan->not_held_here)
    @include('livewire.admin.rota.partials.plan-service-link')
@endunless
</div>
