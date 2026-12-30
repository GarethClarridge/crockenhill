<button
    type="button"
    wire:click="editService({{ $plan->id }})"
    class="inline-flex min-h-11 items-center rounded font-semibold text-cbc-teal-dark underline focus:outline-none focus-visible:ring-2 focus-visible:ring-cbc-teal lg:min-h-6 print:min-h-0 print:text-black print:no-underline"
>
    <span class="sr-only">Edit </span>{{ $plan->service->label() }}<span class="sr-only"> service on {{ $sunday->date->format('j F Y') }}</span>
</button>
