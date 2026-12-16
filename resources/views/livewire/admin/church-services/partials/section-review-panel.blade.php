{{-- Inline section review panel: expects $panel (section, confirmable, audio_url,
     video_url), $sectionTypeOptions, $preacherOptions, and $sectionPublishingEnabled. --}}
@php
    $section = $panel['section'];
    $publicationSpeaker = $section->publicationTalkSpeaker();
    $predictedSpeaker = $section->predictedTalkSpeaker();
    $isTalk = $section->section_type === \App\Enums\ServiceSectionType::ShortTalk;
    $reviewReasons = is_array($panel['reasons'] ?? null) ? $panel['reasons'] : [];
    $boundaryEvidence = $section->metadata?->toArray()['short_talk_boundary'] ?? null;
    $boundaryTail = is_array($boundaryEvidence['tail'] ?? null) ? $boundaryEvidence['tail'] : [];
    $followingSections = is_array($boundaryEvidence['following_sections'] ?? null)
        ? $boundaryEvidence['following_sections']
        : [];
    $boundaryTailText = is_string($boundaryTail['text'] ?? null) ? trim($boundaryTail['text']) : '';
    // Only offer Confirm when a one-click confirm will actually clear the section
    // (unmatched songs and pending speaker reviews are resolved via their own
    // controls, not by Confirm).
    $hasManualReviewAction = (bool) ($panel['confirmable'] ?? false);
    $awaitingApproval = $sectionPublishingEnabled && $section->publication_status === \App\Enums\ServiceSectionPublicationStatus::PendingApproval;
    $detailsConfirmed = $section->hasResolvedTalkType() && $section->hasResolvedTalkSpeaker();
    $needsDetails = ! $hasManualReviewAction && ! ($awaitingApproval && $detailsConfirmed);
    $hasDetailErrors = $errors->has("sectionEdits.{$section->id}.*") || $errors->has("outputEdgeTimes.{$section->id}.*");
    $songQuestion = $awaitingApproval && $section->section_type === \App\Enums\ServiceSectionType::Song
        ? \App\Services\ChurchService\Structure\SongCheckQuestion::for(array_values(array_filter(array_column(
            $section->metadata?->toArray()['song_publication_review']['reasons'] ?? [], 'kind'), 'is_string')))
        : null;
    $refusedEdge = $this->refusedEdgeFor($section);
    $canPublish = $refusedEdge === null && $awaitingApproval && ($panel['audio_url'] || $panel['video_url']) && $detailsConfirmed;
@endphp

<div class="space-y-4" x-data="{ edited: false }"
     x-on:input="if (!$event.target.closest('[data-output-times]')) edited = true"
     x-on:details-saved.window="if ($event.detail.sectionId === {{ $section->id }}) edited = false"
     wire:key="section-review-panel-{{ $section->id }}">
    <h3 class="text-lg font-semibold">{{ $section->title ?: $section->section_type->label() }}</h3>
    <p class="text-sm text-gray-600">
        {{ $publicationSpeaker['preacher_name'] ?? $section->section_type->label() }}
        · {{ \App\Support\ServiceTimestamp::format((float) $section->start_time) }}–{{ \App\Support\ServiceTimestamp::format((float) $section->end_time) }}
        @if(!empty($item['duration_formatted'])) · {{ $item['duration_formatted'] }} long @endif
    </p>
    @if(!empty($item['description']) && $item['description'] !== 'No description available' && $item['description'] !== $section->title)
        <p class="max-w-3xl">{{ $item['description'] }}</p>
    @endif
    @if(!empty($item['title_suffix']) && $item['title_suffix'] !== $section->title)
        <p class="font-semibold">{{ $item['title_suffix'] }}</p>
    @endif
    @foreach($reviewReasons as $reason)
        @if($reason['key'] === 'song_publication_review' && $songQuestion !== null)
            {{-- Asked beside its answers below, so both are on screen together. --}}
        @elseif($reason['key'] === 'song_publication_review')
            <p class="text-amber-900">{{ str($reason['label'])->after('Song boundary review: ') }}</p>
        @elseif($reason['key'] === 'unmatched_song')
            <p>We couldn’t identify the song. Check its title and choose the right item from the plan if you recognise it.</p>
        @endif
    @endforeach
    @if($refusedEdge === null && isset($sectionCheckFocus[$section->id]) && $sectionCheckFocus[$section->id]['player']['previews'] !== [])
        @php
            $checkPlayer = $sectionCheckFocus[$section->id]['player'];
            $checkWhole = $sectionCheckFocus[$section->id]['focus']['whole'];
            $checkKey = 'section-'.$section->id;
        @endphp
        <div class="space-y-3" data-section-check-previews="{{ $section->id }}"
            x-data="{ @include('livewire.admin.church-services.partials.recording-player-state', ['player' => $checkPlayer, 'playerKey' => $checkKey]) }"
            x-on:ensemble-playing.window="if ($event.detail !== @js($checkKey)) pause()">
            @include('livewire.admin.church-services.partials.recording-previews', [
                'player' => $checkPlayer,
                'whole' => $checkWhole,
                'canPlayWhole' => $checkPlayer['source'] === 'recording',
            ])
        </div>
        <p class="text-sm font-medium text-gray-900">The clip as it will be published</p>
    @endif
    @include('livewire.admin.church-services.partials.clip-preview')
    @if($isTalk)
        <div class="grid gap-3 rounded-lg border border-cbc-teal/20 bg-cbc-teal-light/10 p-3 md:grid-cols-2">
            <x-select
                label="Talk type"
                wire:model="sectionEdits.{{ $section->id }}.talk_type"
                :options="collect(\App\Enums\TalkType::nonSermon())->map(fn ($type) => ['id' => $type->value, 'name' => $type->label()])->push(['id' => 'none', 'name' => 'None of these types (do not publish)'])->all()"
                placeholder="Choose the talk type..."
                :hint="$section->publicationTalkType() ? 'Confirmed: '.$section->publicationTalkType()->label() : 'Choose the type you remember.'"
                dusk="talk-type-{{ $section->id }}"
            />

            <x-input
                label="Who spoke?"
                wire:model="speakerEdits.{{ $section->id }}.speaker_name"
                list="speakers-{{ $section->id }}" maxlength="255"
                hint="Enter the speaker's name directly if they are not in the list. Leave it blank if this was not a talk."
            />

            <datalist id="speakers-{{ $section->id }}">
                @foreach($preacherOptions as $speaker)
                    <option value="{{ $speaker['name'] }}"></option>
                @endforeach
            </datalist>
        </div>
        <p class="text-sm text-gray-600">Choose Family Talk for a talk aimed at children and families, Partner Update for news from a mission partner, Testimony for a personal story of faith or Church Update for church news and other short reports.</p>
        @if($section->metadata?->talkType?->proposed)
            <p class="text-sm">Suggested type · {{ $section->metadata->talkType->proposed->label() }}</p>
        @endif
        @if(!$publicationSpeaker && !empty($predictedSpeaker['preacher_name']))
            <p class="text-sm">Possible speaker · {{ $predictedSpeaker['preacher_name'] }}</p>
        @endif
        @if(is_array($boundaryEvidence) && $refusedEdge === null)
            <h3 class="font-semibold">Does the recording end in the right place?</h3>
            @if($boundaryTailText !== '')
                <blockquote class="border-l-2 border-gray-300 pl-3">“{{ \Illuminate\Support\Str::length($boundaryTailText) > 280 ? '…'.\Illuminate\Support\Str::substr($boundaryTailText, -280) : $boundaryTailText }}”</blockquote>
            @endif
            @if(!empty($followingSections[0]['title']))
                <p>Next in the service · {{ $followingSections[0]['title'] }}</p>
            @endif
        @endif
        @if($refusedEdge === null)
            <x-input label="Where should the talk finish?"
                wire:model="sectionEdits.{{ $section->id }}.end_time"
                hint="Use minutes:seconds from the service recording. Shortening the clip creates a new version for you to check before publication." />
        @endif
    @endif
    @if($section->section_type === \App\Enums\ServiceSectionType::Sermon && is_array($section->metadata?->raw['sermon_boundary'] ?? null))
        <x-card heading="Include in the sermon recording">
            <p class="mb-3 text-sm">Choose the reading, sermon and closing prayer where appropriate. We’ll join them in service order.</p>
            @foreach($section->metadata->raw['sermon_boundary']['risks'] ?? [] as $risk)
                <p class="text-sm text-amber-800" role="alert">{{ $risk['detail'] }}</p>
            @endforeach
            <div x-data="{
                selected() {
                    return String(this.$wire.sectionEdits[{{ $section->id }}].sermon_section_ids || '').split(',').map(value => value.trim()).filter(Boolean)
                },
                choose() {
                    const ids = Array.from(this.$root.querySelectorAll('input:checked'), input => input.value)
                    this.$wire.set('sectionEdits.{{ $section->id }}.sermon_section_ids', ids.join(', '), false)
                }
            }">
                @foreach($panel['composition_sections'] ?? [] as $candidate)
                    <div class="min-h-11">
                        <x-checkbox id="include-{{ $section->id }}-{{ $candidate->id }}" value="{{ $candidate->id }}"
                            label="{{ $candidate->section_type->label() }} · {{ $candidate->title }} ({{ \App\Support\ServiceTimestamp::format((float) $candidate->start_time) }})"
                            x-bind:checked="selected().includes('{{ $candidate->id }}')" x-on:change="choose()"
                            dusk="include-{{ $section->id }}-{{ $candidate->id }}" />
                    </div>
                @endforeach
            </div>
            @error("sectionEdits.{$section->id}.sermon_section_ids")
                <p role="alert" class="text-cbc-crimson">{{ $message }}</p>
            @enderror
        </x-card>
    @endif

    @php
        $edgePanel = $this->outputEdgePanelFor($section);
    @endphp
    @if($refusedEdge !== null && $edgePanel !== null)
        <div class="space-y-3" data-refused-edge="{{ $section->id }}">
            <p>{{ match (true) {
                $isTalk && $refusedEdge['edge'] === 'start' => 'We couldn’t tell which of the first words belong to the talk.',
                $isTalk => 'We couldn’t tell where the talk’s last thought finishes.',
                $section->section_type === \App\Enums\ServiceSectionType::Song => 'We couldn’t tell where the singing '.($refusedEdge['edge'] === 'start' ? 'starts.' : 'ends.'),
                default => 'We couldn’t place the clip’s '.$refusedEdge['edge'].' from its words.',
            } }} Choose the line it {{ $refusedEdge['edge'] === 'start' ? 'starts on' : 'ends on' }}, or keep it where it is. Saving cuts the clip again.</p>
            <div data-output-times>
                @include('livewire.admin.church-services.partials.output-edges', ['section' => $section, 'edgePanel' => $edgePanel, 'onlyEdge' => $refusedEdge['edge'], 'keepTime' => $refusedEdge['time']])
            </div>
        </div>
    @endif
    <details x-ref="details" @if((!$isTalk && $needsDetails) || $hasDetailErrors) open @endif>
        <summary class="min-h-11 cursor-pointer py-2 font-medium text-cbc-teal-dark">Change details or timing</summary>
        @if($edgePanel !== null && $refusedEdge === null)
            <div data-output-times>
                @include('livewire.admin.church-services.partials.output-edges', ['section' => $section, 'edgePanel' => $edgePanel])
            </div>
        @endif

        <div class="grid gap-3 py-3 md:grid-cols-[12rem_minmax(0,1fr)]">
            <x-select
                label="What happened?"
                wire:model="sectionEdits.{{ $section->id }}.section_type"
                :options="$sectionTypeOptions"
            />

            <x-input
                label="Title"
                wire:model="sectionEdits.{{ $section->id }}.title"
                maxlength="255"
            />
        </div>

        @php
            $serviceItemOptions = $this->serviceItemOptionsFor($section);
        @endphp
        @if($serviceItemOptions !== [])
            <x-select
                label="Which part of the plan does this belong to?"
                wire:model="sectionEdits.{{ $section->id }}.church_service_item_id"
                :options="$serviceItemOptions"
                placeholder="None"
                hint="Saving moves the item here from any other section of this recording."
                dusk="section-item-{{ $section->id }}"
            />
        @endif

    </details>
    <details>
        <summary class="min-h-11 cursor-pointer py-2 text-sm">Why am I being asked?</summary>
        <p>{{ collect($reviewReasons)->pluck('label')->implode(' · ') }}</p>
    </details>
    <p x-cloak x-show="edited" class="text-sm">Save your changes to confirm the updated details.</p>
    <div class="flex items-end" @unless($needsDetails) x-show="edited" @endunless>
        <x-form-button
            type="button"
            class="min-h-11"
            variant="primary"
            wire:click="saveSection({{ $section->id }})"
            dusk="save-section-{{ $section->id }}"
            wire:target="saveSection({{ $section->id }})"
        >
            Save and confirm details
        </x-form-button>
    </div>
    @if($awaitingApproval && $isTalk)
        <p class="text-sm text-gray-600">Saving the talk type and speaker publishes the clip, unless it’s a testimony or something else still needs checking.</p>
    @elseif($awaitingApproval)
        <p x-cloak x-show="edited" class="text-sm text-gray-600">Saving details won’t publish this clip.</p>
    @endif
    @if($hasManualReviewAction || $sectionPublishingEnabled)
        <div>
            @if($songQuestion !== null && $canPublish)
                <div x-show="!edited" class="mb-3 space-y-2">
                    <h4 class="text-lg font-semibold" data-song-question="{{ $section->id }}">{{ $songQuestion['question'] }}</h4>
                    @if($songQuestion['checks'] !== [])
                        <ul class="list-disc pl-5" data-song-checks="{{ $section->id }}">
                            @foreach($songQuestion['checks'] as $check)
                                <li>{{ $check }}</li>
                            @endforeach
                        </ul>
                    @endif
                </div>
            @endif
            <div x-show="!edited" class="flex flex-wrap gap-2">
                {{-- Publishing confirms the section as well, so a clip ready to publish has one answer, not two. --}}
                @if($hasManualReviewAction && ! $canPublish)
                    <x-form-button
                        type="button"
                        class="min-h-11"
                        variant="primary"
                        icon="check"
                        wire:click="confirmSection({{ $section->id }})"
                        wire:target="confirmSection({{ $section->id }})"
                        loading-label="Confirming..."
                    >
                        This is correct
                    </x-form-button>
                @endif

                @if($sectionPublishingEnabled)
                    @if($awaitingApproval)
                        @if($refusedEdge !== null)
                            {{-- The refused edge is the question; the clip publishes once its new cut passes. --}}
                        @elseif(!$panel['audio_url'] && !$panel['video_url'])
                            <p class="text-sm">The clip isn’t ready for publication. Check again when the recording is available.</p>
                        @elseif(!$detailsConfirmed)
                            <p class="text-sm">Save the talk type and speaker before approving publication.</p>
                        @else
                            <x-form-button
                                type="button"
                                class="min-h-11"
                                variant="primary"
                                wire:click="approve({{ $section->id }})"
                                wire:target="approve({{ $section->id }})"
                            >
                                {{ $songQuestion['yes'] ?? 'Publish this clip' }}
                            </x-form-button>
                            @if(($songQuestion['no']['action'] ?? null) === 'timing')
                                <x-form-button
                                    type="button"
                                    class="min-h-11"
                                    variant="outline"
                                    x-on:click="$refs.details.open = true; $nextTick(() => $refs.details.scrollIntoView({ block: 'start' }))"
                                    dusk="adjust-song-{{ $section->id }}"
                                >
                                    {{ $songQuestion['no']['label'] }}
                                </x-form-button>
                            @endif
                        @endif
                    @endif

                    @if(in_array($section->publication_status, [
                        \App\Enums\ServiceSectionPublicationStatus::PendingApproval,
                        \App\Enums\ServiceSectionPublicationStatus::Approved,
                    ], true))
                        <x-form-button
                            type="button"
                            class="min-h-11"
                            variant="outline"
                            wire:click="reject({{ $section->id }})"
                            wire:target="reject({{ $section->id }})"
                        >
                            {{ ($songQuestion['no']['action'] ?? null) === 'reject' ? $songQuestion['no']['label'] : 'Don’t publish this clip' }}
                        </x-form-button>
                    @endif

                    @if($section->publication_status === \App\Enums\ServiceSectionPublicationStatus::Rejected)
                        <x-form-button
                            type="button"
                            class="min-h-11"
                            variant="outline"
                            wire:click="requeue({{ $section->id }})"
                            wire:target="requeue({{ $section->id }})"
                        >
                            Send for review again
                        </x-form-button>
                    @endif
                @endif
            </div>
        </div>
    @endif

</div>
