<x-admin.page :title="$song->title" :description="$song->alternate_title ?: null">
    <x-slot:actions>
        <x-button link="{{ route('admin.services.songs.index') }}" variant="outline" inline>
            Back to songs
        </x-button>
    </x-slot:actions>

    <div class="grid grid-cols-1 gap-6 lg:grid-cols-3">
        <div class="space-y-6 lg:col-span-2">
            <x-card heading="Lyrics">
                @if($song->lyrics_plain)
                    <pre class="whitespace-pre-wrap text-sm text-gray-800">{{ $song->lyrics_plain }}</pre>
                @else
                    <p class="text-sm text-gray-500">No parsed plain-text lyrics available for this song.</p>
                @endif

                @if($parseWarnings !== [])
                    <div class="mt-4 space-y-2">
                        @foreach($parseWarnings as $warning)
                            <x-alert type="warning">{{ $warning }}</x-alert>
                        @endforeach
                    </div>
                @endif
            </x-card>

            <x-card heading="Song videos">
                @if($videos !== [])
                    <div class="space-y-6">
                        @foreach($videos as $video)
                            <div wire:key="song-video-{{ $video['id'] }}" class="rounded-lg border border-gray-200 overflow-hidden">
                                @if($video['is_audio'])
                                    <audio src="{{ $video['url'] }}" class="w-full p-3" controls preload="none">
                                        Your browser does not support the audio element.
                                    </audio>
                                @else
                                    <video
                                        src="{{ $video['url'] }}"
                                        class="w-full rounded-t-lg bg-black"
                                        controls
                                        preload="none"
                                    >
                                        Your browser does not support the video element.
                                    </video>
                                @endif
                                <div class="flex items-center justify-between px-4 py-3 bg-gray-50">
                                    <div class="flex items-center gap-3 text-sm">
                                        <span class="font-medium text-gray-900">{{ $video['recorded_date'] ?? '—' }}</span>
                                        @if($video['duration'] !== null)
                                            <span class="text-gray-500">{{ gmdate('i:s', (int) $video['duration']) }}</span>
                                        @endif
                                        @if($video['is_featured'])
                                            <span class="inline-flex items-center rounded-full bg-cbc-teal-light/15 px-2 py-0.5 text-xs font-medium text-cbc-teal-dark">
                                                Featured
                                            </span>
                                        @endif
                                        @if($video['quiet_recording'])
                                            <span class="inline-flex items-center rounded-full bg-gray-200 px-2 py-0.5 text-xs font-medium text-gray-700">
                                                Partly very quiet
                                            </span>
                                        @endif
                                    </div>
                                    <div class="flex items-center gap-3">
                                        @if($video['is_featured'])
                                            <x-form-button type="button" variant="outline" size="xs" wire:click="unfeatureVideo({{ $video['id'] }})">
                                                Unfeature
                                            </x-form-button>
                                        @else
                                            <x-form-button type="button" variant="outline" size="xs" wire:click="featureVideo({{ $video['id'] }})">
                                                Feature
                                            </x-form-button>
                                        @endif
                                        <x-form-button type="button" variant="outline" size="xs"
                                            wire:click="toggleQuietRecording({{ $video['id'] }})"
                                            aria-pressed="{{ $video['quiet_recording'] ? 'true' : 'false' }}"
                                        >
                                            {{ $video['quiet_recording'] ? 'Clear quiet flag' : 'Flag as quiet' }}
                                        </x-form-button>
                                        <x-form-button type="button" variant="danger" size="xs"
                                            wire:click="deleteVideo({{ $video['id'] }})"
                                            wire:confirm="Delete this video recording?"
                                            aria-label="Delete video recording from {{ $video['recorded_date'] ?? 'unknown date' }}"
                                        >
                                            Delete
                                        </x-form-button>
                                    </div>
                                </div>
                            </div>
                        @endforeach
                    </div>
                @else
                    <p class="text-sm text-gray-500">No video recordings saved for this song yet.</p>
                @endif
            </x-card>

            <x-card heading="Recent usage">
                <div class="mb-4 flex flex-wrap items-center gap-2">
                    <x-badge :variant="$familiarity->badgeVariant()">{{ $familiarity->label() }}</x-badge>
                    <p class="text-sm text-gray-600">{{ $familiarity->description() }}</p>
                </div>

                @if($usageByYear !== [])
                    <p class="text-sm text-gray-500">Usage by Year</p>
                    <div
                        x-data="{ bars: @json($usageByYear) }"
                        class="mt-6 w-full"
                        aria-label="Bar chart of song usage by year">
                        @php $maxCount = max(array_column($usageByYear, 'count')); @endphp

                        <table class="sr-only">
                            <caption>Song usage by year</caption>
                            <thead>
                                <tr>
                                    <th scope="col">Year</th>
                                    <th scope="col">Uses</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach($usageByYear as $entry)
                                    <tr>
                                        <td>{{ $entry['year'] }}</td>
                                        <td>{{ $entry['count'] }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>

                        <div
                            class="overflow-x-auto"
                            x-init="$el.scrollLeft = $el.scrollWidth"
                            aria-hidden="true">
                            <div class="relative flex items-end gap-2" style="height: 120px; min-width: max-content;">
                                @foreach($usageByYear as $entry)
                                    @php $heightPx = $maxCount > 0 ? round(($entry['count'] / $maxCount) * 120) : 0; @endphp
                                    <div class="group relative flex flex-col items-center justify-end" style="height: 120px; width: 36px;">
                                        <span class="absolute -top-5 text-xs font-medium text-gray-600 opacity-0 transition-opacity group-hover:opacity-100">{{ $entry['count'] }}</span>
                                        <div
                                            class="w-full rounded-t bg-cbc-teal transition-colors group-hover:bg-cbc-teal-dark"
                                            style="height: {{ $heightPx }}px;"
                                            title="{{ $entry['year'] }}: {{ $entry['count'] }} uses"></div>
                                    </div>
                                @endforeach
                            </div>
                            <div class="mt-1 flex gap-2" style="min-width: max-content;">
                                @foreach($usageByYear as $entry)
                                    <div class="text-center text-xs text-gray-500" style="width: 36px;">{{ $entry['year'] }}</div>
                                @endforeach
                            </div>
                        </div>
                    </div>
                @else
                    <p class="text-sm text-gray-500">No usage history found for this song.</p>
                @endif
            </x-card>
        </div>

        <div class="space-y-6">
            <x-card heading="Bible passages">
                <div class="space-y-4 text-sm">
                    @if($curatedPassages->isNotEmpty())
                        <ul class="space-y-2" aria-label="Linked passages">
                            @foreach($curatedPassages as $passage)
                                <li wire:key="passage-{{ $passage->id }}" class="flex items-center justify-between gap-3">
                                    <span class="font-medium">{{ $passage->reference }}</span>
                                    <x-form-button type="button" variant="outline" size="xs"
                                        wire:click="removePassage({{ $passage->id }})"
                                        aria-label="Remove {{ $passage->reference }}"
                                    >
                                        Remove
                                    </x-form-button>
                                </li>
                            @endforeach
                        </ul>
                    @else
                        <p class="text-gray-500">No passages linked yet.</p>
                    @endif

                    <form wire:submit="addPassages" class="space-y-2">
                        <x-input
                            wire:model="newPassages"
                            label="Add passages"
                            hint="For example, Psalm 23; John 10:11-18"
                            autocomplete="off"
                        />
                        <x-form-button type="submit" variant="outline" size="sm" wire:target="addPassages">Add</x-form-button>
                    </form>

                    @if($suggestedPassages->isNotEmpty())
                        <div class="space-y-2 border-t border-gray-200 pt-4">
                            <h3 class="font-medium">Suggested by AI</h3>
                            <p class="text-xs text-gray-500">
                                @if(config('songs.scripture.show_suggestions'))
                                    Members see suggestions rated {{ number_format((float) config('songs.scripture.minimum_confidence'), 2) }} or higher.
                                @else
                                    Members cannot see these. Add the ones that are right.
                                @endif
                            </p>
                            <ul class="space-y-2" aria-label="Suggested passages">
                                @foreach($suggestedPassages as $passage)
                                    <li wire:key="passage-{{ $passage->id }}" class="flex items-center justify-between gap-3">
                                        <span>{{ $passage->reference }} <span class="text-xs text-gray-500">{{ number_format((float) $passage->confidence, 2) }}</span></span>
                                        <span class="flex gap-2">
                                            <x-form-button type="button" variant="outline" size="xs"
                                                wire:click="acceptPassage({{ $passage->id }})"
                                                aria-label="Add {{ $passage->reference }}"
                                            >
                                                Add
                                            </x-form-button>
                                            <x-form-button type="button" variant="outline" size="xs"
                                                wire:click="removePassage({{ $passage->id }})"
                                                aria-label="Remove suggestion {{ $passage->reference }}"
                                            >
                                                Remove
                                            </x-form-button>
                                        </span>
                                    </li>
                                @endforeach
                            </ul>
                        </div>
                    @endif
                </div>
            </x-card>

            <x-card heading="Authors">
                <div class="space-y-2 text-sm">
                    @forelse($song->authors as $author)
                        <div>
                            <p class="font-medium">{{ $author->display_name }}</p>
                            <p class="text-xs text-gray-500">{{ $author->pivot->author_type ?: 'Unknown role' }}</p>
                        </div>
                    @empty
                        <p class="text-gray-500">No authors linked.</p>
                    @endforelse
                </div>
            </x-card>

            <x-card heading="Songbooks">
                <div class="space-y-2 text-sm">
                    @forelse($song->books as $book)
                        <div>
                            <p class="font-medium">{{ $book->name }}</p>
                            <p class="text-xs text-gray-500">
                                Entry {{ $book->pivot->entry }}@if($book->publisher), {{ $book->publisher }}@endif
                            </p>
                        </div>
                    @empty
                        <p class="text-gray-500">No songbook entries linked.</p>
                    @endforelse
                </div>
            </x-card>

            <x-card heading="Song Metadata">
                <x-metadata-list stacked :items="[
                    ['label' => 'Alternate title', 'value' => $song->alternate_title ?: '-'],
                    ['label' => 'CCLI',            'value' => $song->ccli_number ?: '-'],
                    ['label' => 'Verse order',     'value' => $song->verse_order ?: '-'],
                    ['label' => 'Usage count',     'value' => $usageCount],
                    ['label' => 'Last used',       'value' => is_string($lastUsedDate) ? \Illuminate\Support\Carbon::parse($lastUsedDate)->format('j M Y') : '-'],
                ]" class="space-y-3" />
            </x-card>
        </div>
    </div>
</x-admin.page>
