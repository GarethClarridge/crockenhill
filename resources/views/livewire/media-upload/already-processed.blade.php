<x-alert
    type="warning"
    title="{{ ($existingRun['waiting'] ?? false) ? 'This file has been processed and is waiting for your review' : 'This file has already been processed' }}"
>
    @if($existingRun)
        <p class="mt-1">
            The same recording was uploaded on {{ $existingRun['uploaded'] }} as <span class="break-all font-medium">{{ $existingRun['filename'] }}</span>@if($existingRun['service']) ({{ $existingRun['service'] }})@endif.
        </p>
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
