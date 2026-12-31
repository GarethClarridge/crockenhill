{{-- Each Sunday before and after a move. The headings are over the columns, or beside each value on a phone. --}}
@if($series->dates !== [])
    <div class="text-sm">
        <div class="hidden gap-x-3 border-b border-gray-300 pb-1 font-medium text-gray-700 sm:grid sm:grid-cols-[8.5rem_1fr_1fr]" aria-hidden="true">
            <span>Sunday</span><span>Now</span><span>After</span>
        </div>
        <ul class="divide-y divide-gray-200" aria-label="Sundays">
            @foreach($series->dates as $date)
                <li wire:key="move-date-{{ $material->value }}-{{ $date->date->toDateString() }}" class="wrap-break-word py-2 sm:grid sm:grid-cols-[8.5rem_1fr_1fr] sm:gap-x-3 sm:py-1.5" data-rota-move-date="{{ $date->date->toDateString() }}">
                    <p class="font-semibold text-gray-900">{{ $date->date->format('j F Y') }}</p>
                    @if($date->reason)
                        <p class="text-gray-600 sm:col-span-2">No change: {{ $date->reason }}</p>
                    @else
                        @foreach([['Now', $date->before, $date->speakerBefore], ['After', $date->after, $date->speakerAfter]] as [$heading, $has, $speaker])
                            <p>
                                <span class="inline-block w-12 text-gray-600 sm:sr-only">{{ $heading }}<span class="sr-only">:</span></span>
                                <span @class(['text-gray-600' => $loop->first])>{{ $has }}</span>
                                @if($loop->last && $date->changesSpeaker())
                                    <span class="font-medium">, by {{ $speaker ?? 'nobody yet' }}</span>
                                @elseif($speaker)
                                    <span class="text-gray-600">, by {{ $speaker }}</span>
                                @endif
                            </p>
                        @endforeach
                    @endif
                    @if($notes = $date->plan?->sunday->notes)<p class="text-gray-600 sm:col-span-2 sm:col-start-2">{{ $notes }}</p>@endif
                </li>
            @endforeach
        </ul>
    </div>
@endif
