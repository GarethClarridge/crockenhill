<p class="font-semibold text-gray-900">{{ $sunday->date->format('j F Y') }}</p>
@if($sunday->mission_partner)
    <p class="text-sm text-gray-700 print:text-[9pt]"><span class="sr-only">Mission partner: </span>{{ $sunday->mission_partner }}</p>
@endif
@if($sunday->notes)
    <p class="text-sm text-gray-700 print:text-[9pt]">{{ $sunday->notes }}</p>
@endif
<button
    type="button"
    wire:click="editSunday({{ $sunday->id }})"
    data-print-hide
    class="mt-1 inline-flex min-h-11 items-center rounded text-left text-sm text-cbc-teal-dark underline focus:outline-none focus-visible:ring-2 focus-visible:ring-cbc-teal lg:min-h-6"
>
    Mission partner and notes<span class="sr-only"> for {{ $sunday->date->format('j F Y') }}</span>
</button>
@if($sunday->latestChange)
    <p class="text-xs text-gray-600" data-print-hide>{{ $sunday->latestChange->byline() }}</p>
@endif
