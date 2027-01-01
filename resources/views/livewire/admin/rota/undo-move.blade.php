<div>
    @if($saved)
        {{-- The rota is taking this away. --}}
    @else
        <x-admin.dialog wire:key="undo-move" title="Undo this move" submit="save" close="$wire.$parent.cancelMove()" data-rota-undo>
            @if($changedElsewhere)
                <x-alert type="error" title="The rota has changed since this was opened">
                    <p>Nothing was undone. What is below is up to date.</p>
                </x-alert>
            @endif
            <p class="text-sm text-gray-600" tabindex="-1" x-init="$nextTick(() => $el.focus())">{{ $undo->operation->description }}. {{ $undo->operation->byline() }}.</p>

            @if($undo->problems !== [])
                <x-alert type="warning" title="This move can’t be undone now">
                    <ul class="mt-1 list-disc space-y-1 pl-5">
                        @foreach($undo->problems as $problem)<li>{{ $problem }}</li>@endforeach
                    </ul>
                    <p class="mt-1">Undoing it could lose what was done since. You can still change each service by hand.</p>
                </x-alert>
            @else
                <p class="text-sm">All of this goes back as it was, with anything else that was saved with the move. The history keeps both.</p>
                <ul class="divide-y divide-gray-200 text-sm" aria-label="Services">
                    @foreach($undo->services as $service)
                        <li wire:key="undo-{{ $service['plan']->id }}" class="wrap-break-word py-2 sm:grid sm:grid-cols-[8.5rem_1fr] sm:gap-x-3">
                            <p class="font-semibold text-gray-900">{{ $service['plan']->sunday->date->format('j F Y') }}</p>
                            <ul>
                                @foreach($service['changes'] as $line)
                                    <li>{{ $line['field'] }}: {{ $line['from'] ?? 'blank' }} → {{ $line['to'] ?? 'blank' }}</li>
                                @endforeach
                            </ul>
                        </li>
                    @endforeach
                </ul>
            @endif

            <x-slot:buttons>
                <x-form-button type="button" variant="outline" wire:click="$parent.cancelMove()">Cancel</x-form-button>
                @if($undo->problems === [])
                    <x-form-button variant="primary" icon="arrow-uturn-left" wire:target="save" loading-label="Undoing...">Undo this move</x-form-button>
                @endif
            </x-slot:buttons>
        </x-admin.dialog>
    @endif
</div>
