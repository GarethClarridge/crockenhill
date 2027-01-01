<ol class="space-y-3 text-sm">
    @foreach($history as $change)
        <li wire:key="rota-change-{{ $change->id }}">
            <p class="font-medium">{{ $change->byline() }}</p>
            @if($change->relationLoaded('operation') && $change->operation)<p>{{ $change->operation->description }}</p>@endif
            <ul>
                @foreach($change->changes as $line)
                    <li>{{ $line['field'] }}: {{ $line['from'] ?? 'blank' }} → {{ $line['to'] ?? 'blank' }}</li>
                @endforeach
            </ul>
        </li>
    @endforeach
</ol>
