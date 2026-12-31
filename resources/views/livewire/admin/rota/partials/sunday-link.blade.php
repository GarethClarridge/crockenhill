{{-- The date opens that Sunday's own page, which comes back to these dates and this filter. --}}
<a
    href="{{ route('admin.rota.show', array_filter(['date' => $sunday->date->toDateString(), 'dates' => $dates, 'gaps' => $gaps ? 'true' : null])) }}"
    wire:navigate
    data-rota-sunday
    class="mr-2 inline-flex min-h-11 items-center whitespace-nowrap rounded font-semibold text-cbc-teal-dark underline hover:text-cbc-teal focus:outline-none focus-visible:ring-2 focus-visible:ring-cbc-teal lg:min-h-6 print:min-h-0 print:text-gray-900 print:no-underline"
>{{ $label }}<span class="sr-only">, both services</span></a>
