<x-admin.page
    title="Choose which recording to use"
    description="The service keeps what it has unless you choose this recording."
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
                    ? 'You chose this recording for the sermon.'
                    : 'You kept the sermon the service already had. This recording is not used.' }}
            </p>
        @elseif($choices->isEmpty())
            @if($recordings->isEmpty())
                <p class="mt-4 text-sm text-gray-700" role="status">
                    What this recording was waiting for is no longer there, so you can use it.
                </p>
            @elseif($recordingsRefusal)
                <p class="mt-4 text-sm text-gray-700" role="status">{{ $recordingsRefusal }}</p>
            @endif
            @unless($recordingsRefusal)
                <x-form-button type="button" variant="primary" class="mt-4" wire:click="replaceSermon" loading-label="Starting...">
                    Use this recording
                </x-form-button>
            @endunless
        @endif
    </x-card>

    @if($choices->isEmpty())
        @foreach($recordings as $recording)
            <x-card wire:key="recording-{{ $recording->id }}">
                <h2 class="font-display text-lg text-gray-900">The service already has this recording</h2>
                <p class="mt-1 break-all text-sm text-gray-700">{{ $recording->original_filename }}</p>
                <p class="text-sm text-gray-600">
                    Uploaded {{ $recording->created_at?->format('j F Y, H:i') }} · It has no sermon yet
                </p>
            </x-card>
        @endforeach
    @endif

    @foreach($choices as $choice)
        <x-card wire:key="sermon-{{ $choice['sermon']->id }}">
            <h2 class="font-display text-lg text-gray-900">The service’s sermon now: {{ $choice['sermon']->title }}</h2>
            <p class="mt-1 text-sm text-gray-600">
                {{ $choice['sermon']->preacher }}{{ $choice['sermon']->duration ? ' · '.max(1, (int) round((float) $choice['sermon']->duration / 60)).' minutes' : '' }} · {{ filled($choice['sermon']->video_file_path) ? 'Video and sound' : 'Sound only' }}{{ $choice['sermon']->publication_state === \App\Enums\SermonPublicationState::Published ? '' : ' · Not on the website' }}
            </p>
            <div class="mt-4 flex flex-wrap gap-3">
                <x-button :link="route('admin.sermons.edit', $choice['sermon'])" variant="outline" inline>Open this sermon</x-button>
                @if($choice['refusal'] === null)
                    <x-form-button
                        type="button"
                        variant="primary"
                        wire:click="replaceSermon({{ $choice['sermon']->id }})"
                        wire:confirm="Replace this sermon’s recording with the new one?{{ $choice['sermon']->publication_state === \App\Enums\SermonPublicationState::Published ? ' The website switches to it during processing.' : '' }}"
                        loading-label="Starting..."
                    >
                        Replace this sermon’s recording
                    </x-form-button>
                @endif
            </div>
            @if($choice['refusal'] !== null)
                <p class="mt-3 text-sm text-gray-700">{{ $choice['refusal'] }}</p>
            @endif
        </x-card>
    @endforeach

    @if($waiting && ($choices->isNotEmpty() || $recordings->isNotEmpty()))
        <x-card>
            <h2 class="font-display text-lg text-gray-900">Keep what the service has</h2>
            <p class="mt-1 text-sm text-gray-600">
                Nothing changes. The new recording will not be used, and nor will its songs. If it is another part of the same service, it can’t be added to the service yet.
            </p>
            <x-form-button type="button" variant="outline" class="mt-4" wire:click="keepSermon" loading-label="Saving...">
                {{ match ($choices->count()) { 0 => 'Keep the other recording', 1 => 'Keep the current sermon', default => 'Keep the current sermons' } }}
            </x-form-button>
        </x-card>
    @endif
</x-admin.page>
