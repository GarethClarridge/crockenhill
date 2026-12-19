@php
    $review = \App\Services\ChurchService\SectionPublication\TalkReplacementApproval::pendingReview($section);
    $speech = $section->metadata->raw['publication_candidate_extraction']['talk_speech_change'] ?? null;
    $release = $section->publishedSermon?->publication_state === \App\Enums\SermonPublicationState::Published
        ? $section->publishedSermon : null;
    $storage = app(\App\Services\Sermon\SermonStorageService::class);
    $params = ['serviceSection' => $section, 'candidate' => $review['candidate_id']];
    $local = $release?->assetDisk() === 'public' && config('filesystems.disks.public.driver') === 'local';
    $recordings = [
        'Published recording' => [
            $local && $release->audio_file_path
                ? route('admin.services.section-publications.preview-audio', $params + ['release' => $release->id])
                : ($release ? $storage->getAudioDeliveryUrl($release) : null),
            $local && $release->video_file_path
                ? route('admin.services.section-publications.preview-video', $params + ['release' => $release->id])
                : ($release ? $storage->getVideoDeliveryUrl($release) : null),
        ],
        'Proposed recording' => [
            $section->extracted_audio_path ? route('admin.services.section-publications.preview-audio', $params) : null,
            $section->extracted_video_path ? route('admin.services.section-publications.preview-video', $params) : null,
        ],
    ];
@endphp
<div class="space-y-4" wire:key="replacement-{{ $review['id'] }}">
    <p>{{ match ($review['reason']) {
        'speech_changed' => 'The new cut changes which words are heard.',
        'classification_changed' => 'The talk details have changed.',
        'approval_unverified' => 'The previous approval could not be verified.',
        'media_changed' => 'The recording or processing has changed.',
        default => 'We could not verify whether the same speech is included.',
    } }}</p>
    <div class="space-y-2 text-sm">
        @forelse($speech['changes'] ?? [] as $change)
            <p class="break-words">
                <strong>{{ $change['direction'] === 'lost' ? 'Lost' : 'Gained' }}</strong>
                · {{ number_format($change['start'], 2) }}–{{ number_format($change['end'], 2) }} seconds into the service
                @if($change['words']) “{{ implode(' ', $change['words']) }}” @endif
                @if($change['uncertain']) <strong>Speech uncertain. Check by listening.</strong>
                @elseif(!$change['words']) No spoken words detected.
                @endif
            </p>
        @empty
            <p>{{ ($speech['changes'] ?? null) === [] && empty($speech['reason']) ? 'No change in speech detected.' : 'Speech comparison unavailable. Listen to both recordings.' }}</p>
        @endforelse
    </div>
    <div class="grid gap-4 lg:grid-cols-2">
        @foreach($recordings as $label => [$audio, $video])
            <div class="min-w-0 space-y-2">
                <h4 class="font-semibold">{{ $label }}</h4>
                @if($audio)
                    <audio class="w-full" controls preload="none" aria-label="{{ $label }} audio" src="{{ $audio }}"></audio>
                @endif
                @if($video)
                    <video class="aspect-video w-full rounded-md" controls playsinline preload="metadata" aria-label="{{ $label }} video" src="{{ $video }}"></video>
                @elseif(!$audio)
                    <p>Recording unavailable.</p>
                @endif
            </div>
        @endforeach
    </div>
    <p class="text-sm">Replacing changes the public recording immediately. Keeping it dismisses only this proposed cut.</p>
    <div class="flex flex-wrap gap-2">
        @foreach(['Keep published recording', 'Replace published recording'] as $replace => $label)
            <x-form-button type="button" :variant="$replace ? 'primary' : 'outline'"
                wire:click="decideTalkReplacement({{ $section->media_processing_log_id }}, {{ $section->id }}, '{{ $review['candidate_id'] }}', '{{ $review['id'] }}', {{ $replace ? 'true' : 'false' }})"
                wire:target="decideTalkReplacement">
                {{ $label }}
            </x-form-button>
        @endforeach
    </div>
</div>
