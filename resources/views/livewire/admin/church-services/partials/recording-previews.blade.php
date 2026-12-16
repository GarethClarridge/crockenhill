{{-- Preview cards and listening controls for a recording player. Expects $player (see
     ShowChurchService::ensemblePlayer), $whole and $canPlayWhole, inside an element whose x-data
     includes recording-player-state. --}}
@php
    $clock = static fn (float $seconds): string => \App\Support\ServiceTimestamp::format(round($seconds));
@endphp
    @if($player['url'] !== null)
        @if($player['video'])
            <video x-ref="media" src="{{ $player['url'] }}" preload="none" class="w-full rounded-lg bg-black" x-on:timeupdate="tick()" aria-label="Prepared clip"></video>
        @else
            <audio x-ref="media" src="{{ $player['url'] }}" preload="none" x-on:timeupdate="tick()"></audio>
        @endif
    @endif

    @foreach($player['previews'] as $index => $preview)
        <div class="space-y-2 rounded-lg border border-gray-200 bg-gray-50 p-3" data-ensemble-preview="{{ $preview['key'] }}" data-start="{{ $preview['start'] }}" data-end="{{ $preview['end'] }}">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <p class="text-sm font-medium text-gray-900">
                    {{ $preview['label'] }}
                    <span class="font-normal text-gray-600">· recording {{ $clock($preview['start']) }}–{{ $clock($preview['end']) }}</span>
                </p>
                @if($preview['playable'])
                    <x-form-button type="button" variant="primary" size="sm" class="min-h-11" x-on:click="play({{ $index }})"
                        data-ensemble-play="{{ $preview['key'] }}">
                        <span x-text="active === {{ $index }} && stop !== null ? 'Playing…' : 'Play'">Play</span>
                    </x-form-button>
                @endif
            </div>

            @if($preview['playable'])
                <div class="relative pt-1">
                    <input type="range" class="w-full accent-cbc-teal" step="0.5"
                        min="{{ $preview['start'] }}" max="{{ $preview['end'] }}" value="{{ $preview['start'] }}"
                        x-bind:min="previews[{{ $index }}].start" x-bind:max="previews[{{ $index }}].end"
                        x-bind:value="active === {{ $index }} && now !== null ? now : previews[{{ $index }}].start"
                        x-bind:aria-valuetext="'Recording ' + clock(active === {{ $index }} ? now : previews[{{ $index }}].start)"
                        x-on:input.stop
                        x-on:change.stop="seek({{ $index }}, Number($event.target.value))"
                        aria-label="Position in {{ mb_strtolower($preview['label']) }}">
                    <div class="pointer-events-none relative h-3" aria-hidden="true">
                        @foreach($preview['marks'] as $mark)
                            <span class="absolute top-0 h-3 w-0.5 -translate-x-1/2 bg-cbc-crimson"
                                x-bind:style="'left:' + Math.min(100, Math.max(0, ({{ $mark['at'] }} - previews[{{ $index }}].start) / (previews[{{ $index }}].end - previews[{{ $index }}].start) * 100)) + '%'"></span>
                        @endforeach
                    </div>
                </div>
                <p class="text-xs text-gray-600" x-show="active === {{ $index }} && now !== null" x-cloak aria-live="off">
                    Now at <span class="font-mono" x-text="clock(now)"></span> in the recording
                    @if($player['source'] === 'clip')
                        · <span class="font-mono" x-text="clock(now - offset)"></span> into the prepared clip
                    @endif
                </p>
            @endif

            @if($preview['marks'] !== [])
                <ul class="flex flex-wrap gap-x-4 gap-y-1 text-sm">
                    @foreach($preview['marks'] as $mark)
                        <li class="flex items-center gap-2">
                            <span class="inline-block h-3 w-0.5 bg-cbc-crimson" aria-hidden="true"></span>
                            {{ $mark['label'] }} <span class="font-mono text-xs">{{ $clock($mark['at']) }}</span>
                            @if($preview['playable'])
                                <x-form-button type="button" variant="ghost" size="xs" class="min-h-11"
                                    x-on:click="active = {{ $index }}; playRange({{ $mark['at'] }} - 5, previews[{{ $index }}].end)">Play from just before</x-form-button>
                            @endif
                        </li>
                    @endforeach
                </ul>
            @endif

            @if($preview['note'])
                <p class="text-sm text-gray-700" role="note">{{ $preview['note'] }}</p>
            @endif

            @if($preview['cues'] !== [])
                <div class="max-h-56 space-y-1 overflow-y-auto rounded bg-white p-2 text-sm text-gray-800" data-ensemble-transcript>
                    @foreach($preview['cues'] as $cue)
                        <p>
                            <span class="font-mono text-xs text-gray-500">{{ $clock($cue['start']) }}</span>
                            @if($cue['disputed'])
                                <mark class="rounded bg-amber-100 px-0.5 text-gray-900">{{ $cue['text'] }}</mark>
                            @else
                                {{ $cue['text'] }}
                            @endif
                        </p>
                    @endforeach
                </div>
                @if(collect($preview['cues'])->contains('disputed', true))
                    <p class="text-xs text-gray-600">Highlighted words fall between the possible answers.</p>
                @endif
            @endif
        </div>
    @endforeach

    @if($player['url'] !== null && ($player['previews'] !== [] || $canPlayWhole))
        <div class="flex flex-wrap items-center gap-2" role="group" aria-label="Listening controls">
            @if($player['previews'] !== [])
                <x-form-button type="button" variant="outline" size="sm" class="min-h-11" x-bind:disabled="active === null" x-on:click="replay()">Replay</x-form-button>
                <x-form-button type="button" variant="outline" size="sm" class="min-h-11 min-w-11" x-bind:disabled="now === null" x-on:click="step(-5)" aria-label="Back 5 seconds">−5 s</x-form-button>
                <x-form-button type="button" variant="outline" size="sm" class="min-h-11 min-w-11" x-bind:disabled="now === null" x-on:click="step(5)" aria-label="Forward 5 seconds">+5 s</x-form-button>
                <x-form-button type="button" variant="outline" size="sm" class="min-h-11" x-bind:disabled="active === null" x-on:click="more()">More context</x-form-button>
            @endif
            <x-form-button type="button" variant="ghost" size="sm" class="min-h-11" x-on:click="pause()">Pause</x-form-button>
            @if($canPlayWhole)
                <x-form-button type="button" variant="ghost" size="sm" class="min-h-11"
                    x-on:click="active = null; playRange({{ $whole['start'] }}, {{ $whole['end'] }})">Play the whole section ({{ $clock($whole['start']) }}–{{ $clock($whole['end']) }})</x-form-button>
            @endif
        </div>
        <p role="alert" x-text="error" class="text-sm text-cbc-crimson"></p>
@endif
