{{-- The Alpine state of a recording player, on the recording clock. Expects $player (see
     ShowChurchService::ensemblePlayer) and $playerKey, which pauses every other player on play. --}}
        offset: {{ $player['offset'] }},
        bounds: @js($player['bounds']),
        previews: @js(array_map(static fn (array $preview): array => ['start' => $preview['start'], 'end' => $preview['end']], $player['previews'])),
        active: null, stop: null, now: null, error: '',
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
            this.$dispatch('ensemble-playing', @js($playerKey))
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
