{{-- A saved series in order. Each item is reworded on its own service. --}}
<x-admin.dialog wire:key="rota-series-{{ $openSeries->id }}" :title="$openSeries->name" close="$wire.closeSeries()" data-rota-series>
    <p class="text-sm text-gray-600">{{ $openSeries->kind() }}. To change what one says, edit its service on the rota.</p>
    <ol class="divide-y divide-gray-200 text-sm">
        @foreach($openSeries->items as $item)
            <li wire:key="rota-series-item-{{ $item->id }}" class="flex gap-x-3 py-2">
                <span class="w-6 shrink-0 text-right text-gray-600">{{ $loop->iteration }}</span>
                <span class="min-w-0 flex-1 wrap-break-word">{{ $item->label() }}</span>
                <span class="w-32 shrink-0 sm:w-56">
                    @if($item->plan)
                        {{ $item->plan->sunday->date->format('j F Y') }}
                        @if($without = $item->plan->whyWithout($openSeries->material))
                            <span class="block text-gray-600">{{ $without }}</span>
                        @endif
                    @else
                        <x-badge variant="amber" size="xs">No date yet</x-badge>
                    @endif
                </span>
            </li>
        @endforeach
    </ol>
    @if($openSeries->skipped_dates !== [])
        <p class="text-sm text-gray-600">
            Left out on purpose: {{ collect($openSeries->skipped_dates)->map(fn (string $date) => \Carbon\CarbonImmutable::parse($date)->format('j F Y'))->implode(', ') }}
        </p>
    @endif
    @if($openSeriesMove)
        <p class="text-sm text-gray-600">Last move: {{ $openSeriesMove->description }}. {{ $openSeriesMove->byline() }}.</p>
    @endif
    <x-slot:buttons>
        @if($openSeriesMove)
            <x-form-button type="button" variant="outline" wire:click="undoMove({{ $openSeriesMove->id }})">Undo this move</x-form-button>
        @endif
        @if($openSeries->items->contains(fn ($item) => $item->plan === null || ($item->plan->sunday->date->toDateString() >= $today && $item->plan->whyWithout($openSeries->material))))
            <x-form-button type="button" variant="outline" wire:click="giveDates({{ $openSeries->id }})">Find dates</x-form-button>
        @endif
        <x-form-button type="button" variant="outline" wire:click="closeSeries">Close</x-form-button>
    </x-slot:buttons>
</x-admin.dialog>
