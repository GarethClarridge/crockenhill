@use('App\Enums\ServiceSectionType')
@php
    $name = $loop->iteration.', '.$item->label();
    $song = $songs->get($item->songId ?? 0);
@endphp
<div class="flex items-start justify-between gap-3">
    <p class="pt-2.5 font-semibold text-gray-900"><span class="mr-1 tabular-nums text-gray-600">{{ $loop->iteration }}.</span> {{ $item->label() }}</p>
    <div class="flex shrink-0 gap-1">
        @unless($loop->first)
            <x-form-button type="button" variant="ghost" size="sm" icon="arrow-up" class="min-h-11 min-w-11" data-move="up"
                wire:click="moveItem('{{ $key }}', 'up')" aria-label="Move up: {{ $name }}" />
        @endunless
        @unless($loop->last)
            <x-form-button type="button" variant="ghost" size="sm" icon="arrow-down" class="min-h-11 min-w-11" data-move="down"
                wire:click="moveItem('{{ $key }}', 'down')" aria-label="Move down: {{ $name }}" />
        @endunless
        <x-form-button type="button" variant="ghost" size="sm" icon="trash" class="min-h-11 min-w-11"
            wire:click="removeItem('{{ $key }}')" wire:confirm="Remove {{ $name }}?" aria-label="Remove: {{ $name }}" />
    </div>
</div>

@if($item->role)
    @if($item->isOn($plan))
        @if($lines[$key])<p class="text-sm text-gray-700">{{ $lines[$key] }}</p>@endif
    @else
        <p class="text-sm text-amber-800">No longer on the rota for this service, so it is left out of the email.</p>
    @endif
@elseif($song)
    <div class="flex flex-wrap items-center gap-x-3 text-sm text-gray-700">
        <p>{{ $song->nameWithPraiseNumber() }}</p>
        <x-form-button type="button" variant="ghost" size="sm" class="min-h-11 underline lg:min-h-0" wire:click="changeSong('{{ $key }}')">
            Choose another<span class="sr-only"> for item {{ $loop->iteration }}</span>
        </x-form-button>
    </div>
@else
    <x-input
        :label="match ($item->type) {
            ServiceSectionType::Song => 'Song title or Praise! number',
            ServiceSectionType::BibleReading => 'Passage',
            ServiceSectionType::Other, ServiceSectionType::ShortTalk => 'What it is',
            default => 'Anything to add (optional)',
        }"
        wire:model.live.debounce.300ms="form.items.{{ $key }}.title"
        :required="$item->needsTitle()"
        autocomplete="off" />

    @if($suggestions !== null && $searchingFor === $key)
        <div class="mt-2" role="group" aria-label="Songs on the site">
            @forelse($suggestions as $suggestion)
                <x-form-button type="button" variant="outline" size="sm" class="mb-1 mr-1 min-h-11 text-left" wire:key="suggestion-{{ $key }}-{{ $suggestion->id }}"
                    wire:click="chooseSong('{{ $key }}', {{ $suggestion->id }})">{{ $suggestion->nameWithPraiseNumber() }}</x-form-button>
            @empty
                <p class="text-sm text-gray-600">No song on the site matches. It can be saved as you typed it.</p>
            @endforelse
        </div>
    @elseif($item->type === ServiceSectionType::Song && $item->title !== null)
        <p class="mt-1 text-sm text-gray-600">Typed in, so not linked to a song on the site.</p>
    @endif
@endif
