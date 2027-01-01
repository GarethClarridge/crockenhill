{{-- Planned in a series, but with no service to be at. --}}
@if($waitingSeries->isNotEmpty())
    <x-alert type="info" title="In a series, with no date yet" data-print-hide data-rota-waiting>
        <ul class="mt-1 list-disc space-y-1 pl-5">
            @foreach($waitingSeries as $series)
                <li wire:key="rota-waiting-{{ $series->id }}">
                    “{{ $series->name }}” ({{ $series->kind() }}):
                    {{ $series->items->take(3)->map->label()->implode(', ') }}{{ $series->items->count() > 3 ? ' and '.($series->items->count() - 3).' more' : '' }}
                    <x-form-button type="button" variant="ghost" size="sm" class="min-h-11 underline lg:min-h-0" wire:click="showSeries({{ $series->id }})">
                        Show the series<span class="sr-only">, {{ $series->name }}</span>
                    </x-form-button>
                    <x-form-button type="button" variant="ghost" size="sm" class="min-h-11 underline lg:min-h-0" wire:click="giveDates({{ $series->id }})">
                        Find dates<span class="sr-only"> for {{ $series->name }}</span>
                    </x-form-button>
                </li>
            @endforeach
        </ul>
    </x-alert>
@endif
