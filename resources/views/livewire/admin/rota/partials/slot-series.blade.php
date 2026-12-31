{{-- The series this talk or sermon is in, or a way to plan one. --}}
@php($item = $editingService->seriesItem($material))
<div data-rota-slot-series="{{ $material->value }}">
    @if($item)
        <p class="text-sm text-gray-600">
            This is part of the series “{{ $item->series->name }}”, {{ $item->position }} of {{ $item->series->items_count }}. You can reword it here.
            If you put something else in its place, “{{ $item->label() }}” stays in the series without a date, and no other service moves.
        </p>
        <x-form-button type="button" variant="outline" size="sm" class="mt-2 min-h-11 lg:min-h-9" wire:click="showSeries({{ $item->rota_series_id }})">Show the series</x-form-button>
    @elseif($editingService->sunday->date->toDateString() >= $today)
        <x-form-button type="button" variant="outline" size="sm" class="min-h-11 lg:min-h-9" wire:click="planSeries('{{ $material->value }}')">Plan a series</x-form-button>
    @endif
    @error("series-{$material->value}")
        <p class="mt-1 text-sm text-red-600" role="alert">{{ $message }}</p>
    @enderror
</div>
