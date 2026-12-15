<div class="space-y-3" x-data="{
    player: null, stop: null, error: '',
    selectPlayer(media) {
        if (this.player && this.player !== media) this.player.pause()
        this.player = media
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
                this.stop = String(value).split(':').reduce((total, part) => total * 60 + Number(part), 0) - {{ (float) $section->start_time }}
                if (!(this.stop > 0 && this.stop <= media.duration + 1)) {
                    this.error = 'Choose an ending within the clip.'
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
                    <x-form-button type="button" variant="outline" x-bind:disabled="!player"
                        x-on:click="player.pause(); edited = true
                            const time = {{ (float) $section->start_time }} + player.currentTime
                            $wire.set('sectionEdits.{{ $section->id }}.end_time', Math.floor(time / 60) + ':' + (time % 60).toFixed(3).padStart(6, '0'), false)">
                        End here
                    </x-form-button>
                    <x-form-button type="button" variant="outline" x-on:click="play(-20, true)">Preview new ending</x-form-button>
                @endif
            </div>
        </details>
        <p role="alert" x-text="error" class="text-sm text-cbc-crimson"></p>
    @elseif(isset($recordingAudio[$run->id]))
        <audio controls preload="none" class="w-full" aria-label="Listen to this part of the service"
            src="{{ $recordingAudio[$run->id] }}#t={{ $section->start_time }},{{ $section->end_time }}"></audio>
    @else
        <p class="text-sm text-gray-600">There’s no clip to play. Use the details below or leave this for later.</p>
    @endif
</div>
