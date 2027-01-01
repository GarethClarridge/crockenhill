{{-- The series this talk or sermon is in, or a way to plan one. --}}
@php($item = $editingService->seriesItem($material))
@php($isComing = $editingService->sunday->date->toDateString() >= $today)
<div data-rota-slot-series="{{ $material->value }}">
    @if($item)
        <p class="text-sm text-gray-600">
            This is part of the series “{{ $item->series->name }}”, {{ $item->series->placeOf($item) }} of {{ $item->series->items->count() }}. You can reword it here.
            @if($isComing)
                If you put something else in its place, you choose what happens to “{{ $item->label() }}” and the rest when you save.
            @else
                If you put something else in its place, “{{ $item->label() }}” stays in the series without a date, and no other service moves.
            @endif
        </p>
        @if($isComing)
            <x-form-button type="button" variant="outline" size="sm" class="mt-2 min-h-11 lg:min-h-9" wire:click="postpone('{{ $material->value }}')">Postpone this {{ $material->one() }}</x-form-button>
        @endif
        <x-form-button type="button" variant="outline" size="sm" class="mt-2 min-h-11 lg:min-h-9" wire:click="showSeries({{ $item->rota_series_id }})">Show the series</x-form-button>
    @elseif($isComing)
        <x-form-button type="button" variant="outline" size="sm" class="min-h-11 lg:min-h-9" wire:click="planSeries('{{ $material->value }}')">Plan a series</x-form-button>
    @endif
    @error("series-{$material->value}")
        <p class="mt-1 text-sm text-red-600" role="alert">{{ $message }}</p>
    @enderror
</div>
