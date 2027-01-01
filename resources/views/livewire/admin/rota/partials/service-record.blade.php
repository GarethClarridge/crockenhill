{{-- What the site holds for the service. Its order and its recording are separate facts, so one never stands for the other. --}}
@php($isExpected = $plan?->not_held_here !== true)
@if($isExpected || $record->service || $record->orderToCheck || $record->hasRecording())
    <div class="mt-4 space-y-3 border-t border-gray-200 pt-4 text-sm" data-print-hide data-rota-record="{{ $service->value }}">
        <dl class="space-y-1">
            <div>
                <dt class="inline text-gray-600">Order of service</dt>
                <dd class="inline">
                    {{ match (true) {
                        $record->hasOrder() => 'Received ('.$record->orderSourceLabel().')',
                        $record->orderToCheck => 'Received, but waiting to be checked',
                        $isComing && $isExpected => 'Awaited',
                        default => 'None received',
                    } }}
                </dd>
            </div>
            <div>
                <dt class="inline text-gray-600">Recording</dt>
                <dd class="inline">
                    @if($record->sermons->isNotEmpty())
                        @foreach($record->sermons as $sermon)<a href="{{ route('admin.sermons.edit', $sermon) }}" wire:navigate class="rounded text-cbc-teal-dark underline focus:outline-none focus-visible:ring-2 focus-visible:ring-cbc-teal">{{ $sermon->title }}</a>@unless($loop->last), @endunless @endforeach
                    @else
                        {{ $record->uploads > 0 ? trans_choice('{1} 1 uploaded|[2,*] :count uploaded', $record->uploads) : ($isComing ? 'None yet' : 'None') }}
                    @endif
                </dd>
            </div>
        </dl>

        @if($record->recorded !== [])
            <div>
                <h3 class="font-semibold text-gray-900">Recorded</h3>
                <dl class="space-y-1">
                    @foreach($record->recorded as $row)
                        <div>
                            <dt class="inline text-gray-600">{{ $row['label'] }}</dt>
                            <dd class="inline">
                                {{ $row['recorded'] }}
                                @if($row['differs'])
                                    <x-badge variant="amber" size="xs">Different from the plan</x-badge>
                                @endif
                            </dd>
                        </div>
                    @endforeach
                </dl>
            </div>
        @endif

        @if($record->service)
            <x-button :link="route('admin.services.show', $record->service)" variant="outline" size="sm" class="min-h-11 lg:min-h-0" inline>
                Open the {{ $service->value }} service record
            </x-button>
        @elseif($record->orderToCheck)
            <x-button :link="route('admin.services.index').'#needs-attention-heading'" variant="outline" size="sm" class="min-h-11 lg:min-h-0" inline>
                Check what has arrived
            </x-button>
        @else
            <p class="text-gray-600">There is no service record{{ $isComing ? ' yet' : '' }}.</p>
        @endif
    </div>
@endif
