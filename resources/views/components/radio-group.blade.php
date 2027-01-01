@props(['label', 'options' => []])
{{-- One choice from a few, all in view. `options` is a list of id, name and optional hint. Needs wire:model. --}}
@php
$modelName = $attributes->wire('model')->value();
$id = $attributes->get('id', str_replace(['.', ' ', '[', ']'], '-', $modelName));
@endphp

<fieldset {{ $attributes->only(['class', 'data-testid']) }}>
    <legend class="mb-2 text-sm font-medium text-gray-700">{{ $label }}</legend>
    <div class="space-y-1">
        @foreach($options as $option)
            <div class="flex items-start gap-3 py-2 lg:py-1" wire:key="{{ $id }}-{{ $option['id'] }}">
                <div class="flex h-5 items-center">
                    <input
                        type="radio"
                        name="{{ $id }}"
                        id="{{ $id }}-{{ $option['id'] }}"
                        value="{{ $option['id'] }}"
                        {{ $attributes->whereStartsWith('wire:model') }}
                        @if($option['hint'] ?? null) aria-describedby="{{ $id }}-{{ $option['id'] }}-hint" @endif
                        class="h-4 w-4 border-gray-300 text-cbc-teal focus:ring-cbc-teal focus-visible:ring-2 focus-visible:ring-cbc-teal focus-visible:ring-offset-2"
                    />
                </div>
                <div class="text-sm leading-5">
                    <label for="{{ $id }}-{{ $option['id'] }}" class="cursor-pointer font-medium text-gray-700">{{ $option['name'] }}</label>
                    @if($option['hint'] ?? null)
                        <p id="{{ $id }}-{{ $option['id'] }}-hint" class="text-gray-600">{{ $option['hint'] }}</p>
                    @endif
                </div>
            </div>
        @endforeach
    </div>
    @error($modelName)
        <p class="mt-1 text-sm text-red-600" role="alert">{{ $message }}</p>
    @enderror
</fieldset>
