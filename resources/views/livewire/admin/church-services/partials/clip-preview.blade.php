@php
    // Section candidates encode video and public MP3 from the same executed spans.
    // The separate audio_segments plan is used by the main sermon extractor, not this encoder.
    $clipSpans = $isTalk ? ($section->metadata?->raw['publication_candidate_extraction']['segments'] ?? null) : null;
@endphp
<div class="space-y-3" data-clip-spans="{{ json_encode($clipSpans, JSON_THROW_ON_ERROR) }}" x-data="{
    player: null, stop: null, error: '',
    selectPlayer(media) {
        if (this.player && this.player !== media) this.player.pause()
        this.player = media
    },
    spans() {
        const spans = JSON.parse(this.$root.dataset.clipSpans)
        if (!Array.isArray(spans) || !spans.length) return []
        let previousEnd = 0
        for (const span of spans) {
            if (!Number.isFinite(span?.start_time) || !Number.isFinite(span?.end_time)
                || span.start_time < previousEnd || span.end_time <= span.start_time) return []
            previousEnd = span.end_time
        }
        return spans
    },
    recordingTime(clipTime) {
        if (!Number.isFinite(clipTime) || clipTime < 0) return null
        for (const span of this.spans()) {
            const duration = span.end_time - span.start_time
            if (clipTime <= duration) return span.start_time + clipTime
            clipTime -= duration
        }
        return null
    },
    clipTime(recordingTime) {
        let elapsed = 0
        for (const span of this.spans()) {
            if (recordingTime < span.start_time) return null
            if (recordingTime <= span.end_time) return elapsed + recordingTime - span.start_time
            elapsed += span.end_time - span.start_time
        }
        return null
    },
    captureEnding() {
        this.error = ''
        this.player.pause()
        this.stop = null
        const end = this.recordingTime(this.player.currentTime)
        if (end === null) {
            this.error = 'That point is outside the recorded clip.'
            return
        }
        const millis = Math.round(end * 1000)
        const seconds = ((millis % 60000) / 1000).toFixed(3).padStart(6, '0')
        this.$wire.set('sectionEdits.{{ $section->id }}.end_time', Math.floor(millis / 60000) + ':' + seconds, false)
        return true
    },
    stopAtEnd(media) {
        if (this.stop !== null && media === this.player && media.currentTime >= this.stop) {
            media.pause()
            this.stop = null
        }
    },
    async play(offset, preview = false) {
        this.error = ''
        this.selectPlayer(this.player || this.$root.querySelector('audio,video'))
        const media = this.player
        this.stop = null
        try {
            if (media.readyState < 3) {
                await new Promise((resolve, reject) => {
                    media.addEventListener('canplay', resolve, {once: true})
                    media.addEventListener('error', reject, {once: true})
                    media.preload = 'auto'
                    media.load()
                })
            }
            if (preview) {
                const value = this.$wire.sectionEdits[{{ $section->id }}].end_time
                const time = String(value ?? '').trim()
                this.stop = /^[0-9]+(?::[0-9]+){0,2}(?:[.][0-9]+)?$/.test(time)
                    ? this.clipTime(time.split(':').reduce((total, part) => total * 60 + Number(part), 0))
                    : null
                if (!(this.stop > 0 && this.stop <= media.duration)) {
                    media.pause()
                    this.error = 'Choose an ending within a part of the recording included in this clip.'
                    this.stop = null
                    return
                }
            }
            const target = Math.max(0, offset < 0 ? (this.stop ?? media.duration) + offset : offset)
            if (target > 0 && (!media.seekable.length || media.seekable.end(media.seekable.length - 1) < target)) {
                this.error = 'We can’t jump to that point yet. Try again once the clip has loaded.'
                this.stop = null
                return
            }
            media.currentTime = target
            await media.play()
        } catch {
            this.error = 'We couldn’t play this clip. Try the other player or leave it for later.'
        }
    }
}">
    @if($panel['audio_url'] || $panel['video_url'])
        <div class="grid gap-3 md:grid-cols-2">
            @if($panel['audio_url'])
                <div>
                    <p class="mb-1 text-xs text-gray-500">Listen</p>
                    <audio src="{{ $panel['audio_url'] }}" class="w-full" controls preload="none" x-on:play="selectPlayer($event.target)" x-on:timeupdate="stopAtEnd($event.target)">
                        Your browser does not support audio playback.
                    </audio>
                </div>
            @endif
            @if($panel['video_url'])
                <div>
                    <p class="mb-1 text-xs text-gray-500">Watch</p>
                    <video src="{{ $panel['video_url'] }}" class="w-full rounded-md bg-black" controls preload="none" x-on:play="selectPlayer($event.target)" x-on:timeupdate="stopAtEnd($event.target)"></video>
                </div>
            @endif
        </div>
        <div class="flex flex-wrap items-center gap-2">
            <x-form-button type="button" variant="outline" x-on:click="play(0)">Play beginning</x-form-button>
            <x-form-button type="button" variant="outline" x-on:click="play(-20)">Play last 20 seconds</x-form-button>
        </div>
        <details>
            <summary class="min-h-11 cursor-pointer text-sm font-medium text-cbc-teal-dark underline" dusk="adjust-{{ $section->id }}">{{ $isTalk ? 'Adjust the ending' : 'Fine playback controls' }}</summary>
            <div class="flex flex-wrap items-center gap-2">
                @foreach([-5, -1, 1, 5] as $step)
                    <x-form-button type="button" class="min-h-11 min-w-11" variant="secondary" x-bind:disabled="!player"
                        x-on:click="player.currentTime = Math.max(0, player.currentTime + ({{ $step }}))">{{ $step > 0 ? '+' : '' }}{{ $step }} s</x-form-button>
                @endforeach
                @if($isTalk)
                    <x-form-button type="button" variant="outline" x-bind:disabled="!player || !spans().length"
                        x-on:click="if (captureEnding()) edited = true">End here</x-form-button>
                    <x-form-button type="button" variant="outline" x-bind:disabled="!spans().length"
                        x-on:click="play(-20, true)">Preview new ending</x-form-button>
                @endif
            </div>
            @if($isTalk)
                <p class="mt-2 text-sm text-gray-600" x-show="!spans().length" x-cloak>
                    This clip has no verified timing. Enter the ending using the full service recording time.
                </p>
            @endif
            {{-- A correction, kept beside the controls that set it rather than asked as a question of its own. --}}
            @if($isTalk && $question !== $Q::Edge)
                @if(is_array($boundaryEvidence))
                    <h3 class="font-semibold">How the recording ends</h3>
                    @if($boundaryTailText !== '')
                        <blockquote class="border-l-2 border-gray-300 pl-3">“{{ \Illuminate\Support\Str::length($boundaryTailText) > 280 ? '…'.\Illuminate\Support\Str::substr($boundaryTailText, -280) : $boundaryTailText }}”</blockquote>
                    @endif
                    @if(!empty($followingSections[0]['title']))
                        <p>Next in the service · {{ $followingSections[0]['title'] }}</p>
                    @endif
                @endif
                <x-input label="Where should the talk finish?"
                        wire:model="sectionEdits.{{ $section->id }}.end_time"
                        hint="Use minutes:seconds from the service recording. Shortening the clip creates a new version for you to check before publication." />
            @endif
        </details>
        <p role="alert" x-text="error" class="text-sm text-cbc-crimson"></p>
    @elseif(isset($recordingAudio[$run->id]))
        <audio controls preload="none" class="w-full" aria-label="Listen to this part of the service"
            src="{{ $recordingAudio[$run->id] }}#t={{ $section->start_time }},{{ $section->end_time }}"></audio>
    @else
        <p class="text-sm text-gray-600">There’s no clip to play. Use the details below or leave this for later.</p>
    @endif
</div>
