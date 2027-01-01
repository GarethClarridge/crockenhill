<x-admin.page
    title="Choose which recording to use"
    description="The website keeps the sermon it has unless you choose this recording."
>
    <x-slot:actions>
        <x-button link="{{ route('admin.services.held') }}" variant="outline" icon="arrow-left" inline>
            All held recordings
        </x-button>
    </x-slot:actions>

    <x-card>
        <h2 class="font-display text-lg text-gray-900">New recording</h2>
        <p class="mt-1 break-all text-sm text-gray-700">{{ $processingLog->original_filename }}</p>
        <p class="text-sm text-gray-600">
            @if($processingLog->extracted_date)
                {{ $processingLog->extracted_date->format('j F Y') }}{{ $processingLog->extracted_service ? ', '.lcfirst($processingLog->extracted_service->label()) : '' }} ·
            @endif
            Uploaded {{ $processingLog->created_at?->format('j F Y, H:i') }}
        </p>

        @if($processingLog->recordedParts())
            <div class="mt-4">
                @include('livewire.admin.church-services.partials.recorded-parts', ['run' => $processingLog])
            </div>
        @endif

        @if(! $waiting)
            <p class="mt-4 text-sm text-gray-700" role="status">
                {{ \App\Services\Sermon\PublicSermonProtection::choseToReplace($processingLog)
                    ? 'You chose this recording to replace the sermon.'
                    : 'You kept the sermon the service already had. This recording is not used.' }}
            </p>
        @elseif($choices->isEmpty())
            <p class="mt-4 text-sm text-gray-700" role="status">
                The sermon this recording was waiting for is no longer there. Upload the recording again and choose “Process it again”.
            </p>
        @endif
    </x-card>

    @foreach($choices as $choice)
        <x-card wire:key="sermon-{{ $choice['sermon']->id }}">
            <h2 class="font-display text-lg text-gray-900">The service’s sermon now: {{ $choice['sermon']->title }}</h2>
            <p class="mt-1 text-sm text-gray-600">
                {{ $choice['sermon']->preacher }}{{ $choice['sermon']->duration ? ' · '.max(1, (int) round((float) $choice['sermon']->duration / 60)).' minutes' : '' }} · {{ filled($choice['sermon']->video_file_path) ? 'Video and sound' : 'Sound only' }}
            </p>
            <div class="mt-4 flex flex-wrap gap-3">
                <x-button :link="route('admin.sermons.edit', $choice['sermon'])" variant="outline" inline>Open this sermon</x-button>
                @if($choice['replaceable'])
                    <x-form-button
                        type="button"
                        variant="primary"
                        wire:click="replaceSermon({{ $choice['sermon']->id }})"
                        wire:confirm="Replace this sermon’s recording with the new one? The website switches to it during processing."
                        loading-label="Starting..."
                    >
                        Replace this sermon’s recording
                    </x-form-button>
                @endif
            </div>
            @unless($choice['replaceable'])
                <p class="mt-3 text-sm text-gray-700">
                    The new recording holds less than the one this sermon has, so it cannot replace it.
                </p>
            @endunless
        </x-card>
    @endforeach

    @if($waiting && $choices->isNotEmpty())
        <x-card>
            <h2 class="font-display text-lg text-gray-900">Keep what the website has</h2>
            <p class="mt-1 text-sm text-gray-600">
                Nothing changes. The new recording will not be used, and nor will its songs. If it is another part of the same service, it can’t be added to the service yet.
            </p>
            <x-form-button type="button" variant="outline" class="mt-4" wire:click="keepSermon" loading-label="Saving...">
                {{ $choices->count() === 1 ? 'Keep the current sermon' : 'Keep the current sermons' }}
            </x-form-button>
        </x-card>
    @endif
</x-admin.page>
