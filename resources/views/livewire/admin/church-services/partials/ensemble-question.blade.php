@php
    use App\Support\ServiceTimestamp;

    $focus = $question['focus'];
    $player = $question['player'];
    $questionId = (string) ($question['question_id'] ?? '');
    $answerable = $panel['current'] && $questionId !== '';
    $clock = static fn (float $seconds): string => ServiceTimestamp::format(round($seconds));
    $stages = array_values(array_unique(array_filter(array_column($focus['choices'], 'stage'), 'is_string')));
    $whole = $focus['whole'];
    $canPlayWhole = $whole !== null && $player['url'] !== null
        && ($player['source'] === 'recording' || ($player['bounds'][0] <= $whole['start'] + 1 && ($player['bounds'][1] ?? INF) >= $whole['end'] - 1));
@endphp
<div class="space-y-4" wire:key="ensemble-question-{{ $run->id }}-{{ $questionId }}" data-ensemble-question="{{ $questionId }}"
    x-data="{
        offset: {{ $player['offset'] }},
        bounds: @js($player['bounds']),
        previews: @js(array_map(static fn (array $preview): array => ['start' => $preview['start'], 'end' => $preview['end']], $player['previews'])),
        active: null, stop: null, now: null, error: '', stage: null,
        media() { return this.$refs.media ?? null },
        clock(seconds) {
            if (seconds === null || !Number.isFinite(seconds)) return '–'
            const total = Math.max(0, Math.round(seconds))
            const hours = Math.floor(total / 3600), minutes = Math.floor(total % 3600 / 60), rest = String(total % 60).padStart(2, '0')
            return hours ? hours + ':' + String(minutes).padStart(2, '0') + ':' + rest : minutes + ':' + rest
        },
        clamp(seconds) {
            const upper = this.bounds[1]
            return Math.max(this.bounds[0], upper === null ? seconds : Math.min(upper, seconds))
        },
        parse(value) {
            const text = String(value ?? '').trim()
            return /^[0-9]+(?::[0-9]+){0,2}(?:[.][0-9]+)?$/.test(text) ? text.split(':').reduce((total, part) => total * 60 + Number(part), 0) : null
        },
        async playRange(start, end) {
            this.error = ''
            const media = this.media()
            if (!media) return
            this.$dispatch('ensemble-playing', @js($questionId))
            try {
                if (media.readyState < 1) {
                    await new Promise((resolve, reject) => {
                        media.addEventListener('loadedmetadata', resolve, {once: true})
                        media.addEventListener('error', reject, {once: true})
                        media.preload = 'auto'
                        media.load()
                    })
                }
                this.stop = this.clamp(end)
                media.currentTime = Math.max(0, this.clamp(start) - this.offset)
                this.now = media.currentTime + this.offset
                await media.play()
            } catch {
                this.stop = null
                this.error = 'We couldn’t play the recording. Try again, or judge from the transcript.'
            }
        },
        play(index) { this.active = index; this.playRange(this.previews[index].start, this.previews[index].end) },
        replay() { if (this.active !== null) this.play(this.active) },
        step(seconds) {
            const media = this.media()
            if (!media || this.now === null) return
            media.currentTime = Math.max(0, this.clamp(media.currentTime + this.offset + seconds) - this.offset)
            this.now = media.currentTime + this.offset
        },
        seek(index, seconds) {
            const media = this.media()
            if (!media) return
            if (this.active !== index) { this.play(index) }
            media.currentTime = Math.max(0, this.clamp(seconds) - this.offset)
            this.now = media.currentTime + this.offset
        },
        more() {
            if (this.active === null) return
            const preview = this.previews[this.active]
            preview.start = this.clamp(preview.start - {{ \App\Services\ChurchService\Structure\EnsembleQuestionFocus::MORE_CONTEXT_SECONDS }})
            preview.end = this.clamp(preview.end + {{ \App\Services\ChurchService\Structure\EnsembleQuestionFocus::MORE_CONTEXT_SECONDS }})
            this.play(this.active)
        },
        playTyped(value, edge) {
            const at = this.parse(value)
            if (at === null) { this.error = 'Enter the time as h:mm:ss, m:ss or seconds first.'; return }
            this.active = null
            edge === 'start' ? this.playRange(at - 3, at + 10) : this.playRange(at - 10, at + 3)
        },
        pause() { this.media()?.pause(); this.stop = null },
        tick() {
            const media = this.media()
            if (!media) return
            this.now = media.currentTime + this.offset
            if (this.stop !== null && this.now >= this.stop) { media.pause(); this.stop = null }
        },
    }"
    x-on:ensemble-playing.window="if ($event.detail !== @js($questionId)) pause()">

    @if($focus['subject'])
        <p class="text-sm text-gray-700">{{ $focus['subject'] }}</p>
    @endif

    @if($question['deferred'] ?? false)
        <p class="inline-block rounded bg-amber-100 px-2 py-0.5 text-xs font-medium text-amber-800">Someone wasn’t sure about this. It’s still open.</p>
    @endif

    @unless($panel['current'])
        <p class="rounded-lg border border-rose-200 bg-rose-50 px-3 py-2 text-sm text-rose-800" role="alert">
            The recording’s evidence has changed or is unavailable, so this can’t be answered until the order is detected again.
        </p>
    @endunless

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
                        x-on:change="seek({{ $index }}, Number($event.target.value))"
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
    @elseif($player['previews'] === [] && $focus['previews'] === [] && ! in_array($question['type'] ?? '', ['sermon_absence', 'degraded_coverage'], true))
        <p class="text-sm text-gray-600">There’s no recording to play for this question. Judge from the transcript and the order below.</p>
    @endif

    @if(($question['uncovered_speech'] ?? []) !== [])
        <div class="space-y-1 rounded-lg border border-amber-300 bg-amber-50 p-3 text-sm text-amber-900" role="note">
            <p class="font-medium">Speech that no part of the order covers</p>
            <p class="text-xs">Leaving this out would leave the words below without a place. Choose the answer that includes them, or say what they are under “Other corrections”.</p>
            <ul class="space-y-1">
                @foreach($question['uncovered_speech'] as $stretch)
                    <li class="flex flex-wrap items-center gap-2">
                        <span class="font-mono text-xs">{{ ServiceTimestamp::format($stretch['start']) }}–{{ ServiceTimestamp::format($stretch['end']) }}</span>
                        <span>{{ $stretch['text'] !== '' ? $stretch['text'] : 'Speech with no transcript' }}</span>
                        @if($player['url'] !== null)
                            <x-form-button type="button" variant="ghost" size="xs" class="min-h-11"
                                x-on:click="active = null; playRange({{ $stretch['start'] }} - 2, {{ $stretch['end'] }} + 2)">Play</x-form-button>
                        @endif
                    </li>
                @endforeach
            </ul>
        </div>
    @endif

    @if(($question['sections'] ?? []) !== [])
        <p class="text-xs text-gray-600">
            In the order below:
            @foreach($question['sections'] as $covered)
                <a href="#service-section-{{ $covered['id'] }}" class="text-cbc-teal-dark underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-cbc-teal">{{ $covered['label'] }}</a>@if(! $loop->last), @endif
            @endforeach
        </p>
    @endif

    @if($answerable)
        <fieldset class="space-y-2" data-ensemble-choices>
            <legend class="mb-2 font-medium text-gray-900">{{ $focus['prompt'] ?? 'Choose what you heard' }}</legend>

            @if($focus['staged'])
                <div class="flex flex-wrap gap-2" role="group" aria-label="What it was">
                    @foreach($stages as $stage)
                        <x-form-button type="button" variant="outline" size="sm" class="min-h-11"
                            x-on:click="stage = @js($stage)" x-bind:aria-pressed="stage === @js($stage) ? 'true' : 'false'"
                            x-bind:class="stage === @js($stage) && 'ring-2 ring-cbc-teal'">{{ $stage }}</x-form-button>
                    @endforeach
                </div>
                <p class="text-sm text-gray-600" x-show="stage === null">Choose what it was to see when it happened.</p>
            @endif

            @foreach($focus['choices'] as $choice)
                <div @if($focus['staged'] && $choice['stage'] !== null) x-show="stage === @js($choice['stage'])" x-cloak @endif>
                    <x-form-button type="button" variant="outline" size="md" class="min-h-11 w-full !justify-start text-left"
                        wire:click="answerEnsembleChoice({{ $run->id }}, '{{ $questionId }}', '{{ $choice['key'] }}')"
                        x-on:click="pause()"
                        data-ensemble-choice="{{ $choice['key'] }}">
                        <span class="flex flex-col">
                            <span class="font-medium text-gray-900">{{ $choice['label'] }}</span>
                            <span class="text-sm font-normal text-gray-600">{{ $choice['consequence'] }}</span>
                        </span>
                    </x-form-button>
                </div>
            @endforeach

            @if(($focus['correction']['primary'] ?? false) && ! isset($ensembleCorrections[$questionId]))
                <x-form-button type="button" variant="outline" size="md" class="min-h-11 w-full !justify-start text-left"
                    wire:click="startEnsembleCorrection({{ $run->id }}, '{{ $questionId }}')"
                    data-ensemble-choice="correct">
                    <span class="flex flex-col">
                        <span class="font-medium text-gray-900">{{ $focus['correction']['label'] }}</span>
                        <span class="text-sm font-normal text-gray-600">{{ $focus['correction']['consequence'] }}</span>
                    </span>
                </x-form-button>
            @endif

            @if($focus['judgement'] ?? null)
                <x-form-button type="button" variant="outline" size="md" class="min-h-11 w-full !justify-start text-left"
                    wire:click="answerEnsembleChoice({{ $run->id }}, '{{ $questionId }}', 'judgement')"
                    x-on:click="pause()"
                    data-ensemble-choice="judgement">
                    <span class="flex flex-col">
                        <span class="font-medium text-gray-900">{{ $focus['judgement']['label'] }}</span>
                        <span class="text-sm font-normal text-gray-600">{{ $focus['judgement']['consequence'] }}</span>
                    </span>
                </x-form-button>
            @endif

            @if($focus['unsure'])
                <x-form-button type="button" variant="outline" size="md" class="min-h-11 w-full !justify-start text-left"
                    wire:click="answerEnsembleChoice({{ $run->id }}, '{{ $questionId }}', 'unsure')"
                    x-on:click="pause()"
                    data-ensemble-choice="unsure">
                    <span class="flex flex-col">
                        <span class="font-medium text-gray-900">{{ $focus['unsure']['label'] }}</span>
                        <span class="text-sm font-normal text-gray-600">{{ $focus['unsure']['consequence'] }}</span>
                    </span>
                </x-form-button>
            @endif
        </fieldset>

        @if($panel['media_cut'])
            <p class="text-sm text-gray-700">Your answer is saved straight away. The clips are already prepared, so an administrator must remake them before the change appears.</p>
        @endif

        @if(($question['type'] ?? '') === 'sermon_absence')
            <x-textarea label="What happened instead of a sermon?" wire:model="ensembleAbsenceExplanation.{{ $questionId }}" rows="2" />
            <x-form-button type="button" variant="primary" size="sm"
                wire:click="answerEnsembleQuestion({{ $run->id }}, '{{ $questionId }}', 'absent')">Confirm there was no sermon</x-form-button>
        @endif

        @php $rows = $ensembleCorrections[$questionId] ?? null; @endphp
        @if($rows !== null)
            <fieldset class="space-y-3 rounded-lg border border-gray-200 bg-gray-50 p-3" data-ensemble-correction>
                <legend class="px-1 text-sm font-medium text-gray-800">What is really here</legend>
                <p class="text-xs text-gray-600">Times on the recording clock, as h:mm:ss, m:ss or seconds. Listen to a start or ending before you save it. Add a row to split; remove every row if nothing belongs here.</p>
                @foreach($rows as $index => $row)
                    <div wire:key="ensemble-correction-{{ $questionId }}-{{ $index }}" class="space-y-2">
                        <div class="grid gap-2 sm:grid-cols-[minmax(0,1.2fr)_minmax(0,1fr)_minmax(0,1fr)_minmax(0,1.5fr)_auto] sm:items-end">
                            <x-select label="Section" :options="$ensembleSectionTypes"
                                wire:model="ensembleCorrections.{{ $questionId }}.{{ $index }}.type" />
                            <x-input label="Start" inputmode="decimal"
                                wire:model="ensembleCorrections.{{ $questionId }}.{{ $index }}.start" />
                            <x-input label="End" inputmode="decimal"
                                wire:model="ensembleCorrections.{{ $questionId }}.{{ $index }}.end" />
                            @if(($row['type'] ?? '') === 'song')
                                <x-input label="Song title" wire:model="ensembleCorrections.{{ $questionId }}.{{ $index }}.song_title" />
                            @elseif(in_array($row['type'] ?? '', ['bible_reading', 'sermon'], true))
                                <x-input label="Bible reference" wire:model="ensembleCorrections.{{ $questionId }}.{{ $index }}.reference" />
                            @else
                                <span class="hidden sm:block" aria-hidden="true"></span>
                            @endif
                            <x-form-button type="button" variant="ghost" size="xs" class="min-h-11"
                                wire:click="removeEnsembleCorrectionRow('{{ $questionId }}', {{ $index }})"
                                aria-label="Remove row {{ $index + 1 }}">Remove</x-form-button>
                        </div>
                        @if($player['url'] !== null)
                            <div class="flex flex-wrap gap-2">
                                <x-form-button type="button" variant="secondary" size="xs" class="min-h-11"
                                    x-on:click="playTyped($wire.ensembleCorrections[@js($questionId)][{{ $index }}].start, 'start')">Hear this start</x-form-button>
                                <x-form-button type="button" variant="secondary" size="xs" class="min-h-11"
                                    x-on:click="playTyped($wire.ensembleCorrections[@js($questionId)][{{ $index }}].end, 'end')">Hear this ending</x-form-button>
                            </div>
                        @endif
                    </div>
                @endforeach
                <div class="flex flex-wrap gap-2">
                    <x-form-button type="button" variant="outline" size="xs" class="min-h-11"
                        wire:click="addEnsembleCorrectionRow('{{ $questionId }}')">Add a section</x-form-button>
                    <x-form-button type="button" variant="primary" size="xs" class="min-h-11"
                        wire:click="answerEnsembleQuestion({{ $run->id }}, '{{ $questionId }}', 'correct')"
                        x-on:click="pause()">Save this correction</x-form-button>
                </div>
                <p role="alert" x-text="error" class="text-sm text-cbc-crimson"></p>
            </fieldset>
        @endif

        @if($focus['removal'] || (($focus['correction'] ?? null) && ! ($focus['correction']['primary'] ?? false) && $rows === null))
            <details class="text-sm">
                <summary class="min-h-11 cursor-pointer py-2 text-cbc-teal-dark underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-cbc-teal">Other corrections</summary>
                <div class="mt-2 space-y-2">
                    @if(($focus['correction'] ?? null) && ! ($focus['correction']['primary'] ?? false) && $rows === null)
                        <x-form-button type="button" variant="outline" size="md" class="min-h-11 w-full !justify-start text-left"
                            wire:click="startEnsembleCorrection({{ $run->id }}, '{{ $questionId }}')"
                            data-ensemble-choice="correct">
                            <span class="flex flex-col">
                                <span class="font-medium text-gray-900">{{ $focus['correction']['label'] }}</span>
                                <span class="text-sm font-normal text-gray-600">{{ $focus['correction']['consequence'] }}</span>
                            </span>
                        </x-form-button>
                    @endif
                    @if($focus['removal'])
                        <x-form-button type="button" variant="outline" size="md" class="min-h-11 w-full !justify-start text-left"
                            wire:click="answerEnsembleChoice({{ $run->id }}, '{{ $questionId }}', 'removal')"
                            x-on:click="pause()"
                            data-ensemble-choice="removal">
                            <span class="flex flex-col">
                                <span class="font-medium text-gray-900">{{ $focus['removal']['label'] }}</span>
                                <span class="text-sm font-normal text-gray-600">{{ $focus['removal']['consequence'] }}</span>
                            </span>
                        </x-form-button>
                    @endif
                </div>
            </details>
        @endif
    @endif
</div>
