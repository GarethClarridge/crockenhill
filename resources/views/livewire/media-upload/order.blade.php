<x-card heading="Check the order of the parts">
    @if($parts->order === null)
        <x-alert type="warning" title="The order is not certain">
            <p class="mt-1">{{ $parts->problem }} Put the parts in the order they were recorded.</p>
        </x-alert>
    @else
        <p class="text-sm text-gray-700">
            {{ $parts->order === \App\Data\RecordedParts::ORDER_FROM_TIMES
                ? 'This is the order they were recorded in, from the times the files give.'
                : 'This is the order they were recorded in, from the numbers in their names.' }}
            Move a part if it is wrong.
        </p>
    @endif

    <ol class="mt-4 space-y-3">
        @foreach($parts->parts as $index => $part)
            <li wire:key="part-{{ $part->sha256 }}" data-recorded-part class="space-y-3">
                @if($index > 0)
                    <p class="px-4 text-sm text-gray-600">{{ \App\Data\RecordedParts::describeGap($parts->gaps()[$index - 1]) }}</p>
                @endif
                <div class="flex flex-wrap items-center justify-between gap-3 rounded-lg border border-gray-200 bg-white px-4 py-3">
                    <div class="min-w-0">
                        <p class="break-all font-medium text-gray-900">{{ $index + 1 }}. {{ $part->name }}</p>
                        <p class="text-sm text-gray-600">
                            @if($part->startedAt)
                                {{ $part->startSource === \App\Data\RecordedPart::TIME_FROM_NAME ? 'Started' : 'File dated' }} {{ $part->startedAt->setTimezone('Europe/London')->format('j F Y, H:i:s') }} ·
                            @endif
                            {{ \App\Support\ServiceTimestamp::format($part->durationSeconds) }} long
                        </p>
                    </div>
                    <div class="flex gap-2">
                        @unless($loop->first)
                            <x-form-button type="button" variant="outline" size="sm" wire:click="movePart({{ $index }}, -1)" aria-label="Move {{ $part->name }} earlier">Earlier</x-form-button>
                        @endunless
                        @unless($loop->last)
                            <x-form-button type="button" variant="outline" size="sm" wire:click="movePart({{ $index }}, 1)" aria-label="Move {{ $part->name }} later">Later</x-form-button>
                        @endunless
                    </div>
                </div>
            </li>
        @endforeach
    </ol>

    @if($parts->order === null)
        <div class="mt-4">
            <x-checkbox label="The parts are in the order they were recorded" wire:model="orderConfirmed" />
        </div>
    @endif

    <p class="mt-4 text-sm text-gray-600">Nothing has been processed yet. The parts are joined first, then processed as one service.</p>

    <div class="mt-4 flex flex-wrap gap-3">
        <x-form-button type="button" variant="primary" wire:click="joinParts" wire:target="joinParts" loading-label="Starting...">
            Join and process
        </x-form-button>
        <x-form-button type="button" variant="outline" wire:click="retryUpload" wire:target="retryUpload" loading-label="Preparing...">
            Choose other files
        </x-form-button>
    </div>
</x-card>
