@php
    /** @var \App\Models\MediaProcessingLog $run */
    $recordedParts = $run->recordedParts();
    $joins = $recordedParts?->joined ? $run->serviceSourceMap()?->joinSeconds() ?? [] : [];
@endphp
@if($recordedParts)
    <x-alert type="warning" title="This service was recorded in {{ count($recordedParts->parts) }} parts, so some of it may be missing">
        <ul class="mt-1 list-disc space-y-1 pl-5">
            @foreach($recordedParts->gaps() as $index => $gap)
                <li>
                    {{ isset($joins[$index]) ? 'Join at '.\App\Support\ServiceTimestamp::format($joins[$index]).'.' : 'Between parts '.($index + 1).' and '.($index + 2).'.' }}
                    {{ \App\Data\RecordedParts::describeGap($gap) }}
                </li>
            @endforeach
        </ul>
        @if($recordedParts->order === \App\Data\RecordedParts::ORDER_FROM_OPERATOR)
            <p class="mt-1">The order of the parts was set by hand.</p>
        @endif
    </x-alert>
@endif
