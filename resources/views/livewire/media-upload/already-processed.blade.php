<x-alert
    type="warning"
    title="{{ match (true) {
        $existingRun['silent'] ?? false => 'This recording is silent',
        $existingRun['waiting'] ?? false => 'This file has already been uploaded and is waiting for your review',
        default => 'This file has already been processed',
    } }}"
>
    @if($existingRun)
        <p class="mt-1">
            The same recording was uploaded on {{ $existingRun['uploaded'] }} as <span class="break-all font-medium">{{ $existingRun['filename'] }}</span>@if($existingRun['service']) ({{ $existingRun['service'] }})@endif.
        </p>
    @endif
    @if($existingRun['silent'] ?? false)
        <p class="mt-1">It has no sound from start to end, so there is nothing to process. Check the sound feed and choose a copy with sound.</p>
    @endif
    <p class="mt-1">
        Nothing has been started this time. Processing it again runs every step from the beginning, including the ones that cost money, and can change the sermon on the website.
    </p>

    <div class="mt-4 flex flex-wrap gap-3">
        @if($existingRun['url'] ?? null)
            <x-button :link="$existingRun['url']" variant="primary" inline>
                {{ $existingRun['waiting'] ? 'Review it' : 'See the result' }}
            </x-button>
        @endif
        <x-form-button type="button" variant="outline" wire:click="processAgain" loading-label="Starting...">
            Process it again
        </x-form-button>
        <x-form-button type="button" variant="outline" wire:click="retryUpload" loading-label="Preparing...">
            Choose another file
        </x-form-button>
    </div>
</x-alert>
