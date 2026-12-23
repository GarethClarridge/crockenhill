@php
    use App\Enums\ServiceSectionPublicationStatus;

    $serviceAudio = $serviceAudio ?? null;
    $reviewPanel = ($item['section_id'] ?? null) !== null
        ? (($sectionReviewPanels ?? [])[$item['section_id']] ?? null)
        : null;
    $mergeSecondaryId = ($item['section_id'] ?? null) !== null
        ? (($mergeCandidatePairs ?? [])[$item['section_id']] ?? null)
        : null;
    $hasRequeueAction = ($sectionPublishingEnabled ?? false)
        && ($item['section_id'] ?? null) !== null
        && $item['publication_status'] === ServiceSectionPublicationStatus::Rejected;
    $interruptedTalkEndingId = ($item['section_id'] ?? null) !== null
        ? (($interruptedTalkPairs ?? [])[$item['section_id']] ?? null)
        : null;
    $canSplit = ($item['section_id'] ?? null) !== null
        && $item['publication_status'] !== ServiceSectionPublicationStatus::Published
        && ($reviewPanel !== null || ($item['type'] ?? null) === \App\Enums\ServiceSectionType::ShortTalk);
    $structureQuestions = ($item['section_id'] ?? null) !== null
        ? (($ensembleQuestionsBySection ?? [])[$item['section_id']] ?? [])
        : [];
    $summary = trim((string) ($item['description'] ?? ''));
    $excerpt = trim((string) ($item['transcript_excerpt'] ?? ''));
    $showExcerpt = $excerpt !== '' && strcasecmp($excerpt, $summary) !== 0;
@endphp

<li @if(in_array($item['section_id'], $transitions ?? [], true)) x-cloak x-show="showAll" @endif
    id="service-section-{{ $item['section_id'] }}" class="scroll-mt-24 py-3" wire:key="service-record-row-{{ $item['section_id'] }}">
    @include('livewire.admin.church-services.partials.service-record-row-summary')

    @if($structureQuestions !== [])
        <p class="mt-2 text-sm sm:ml-28" data-structure-question-link>
            @foreach($structureQuestions as $structureQuestion)
                <a href="#{{ $structureQuestion['anchor'] }}" class="inline-flex min-h-11 items-center gap-1 rounded-full bg-amber-100 px-3 py-1 text-xs font-medium text-amber-900 underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-cbc-teal">
                    Check what happened here · {{ $structureQuestion['label'] }} →
                </a>
            @endforeach
        </p>
    @endif

    <details class="text-sm sm:ml-28" @if($item['section_id'] && ($pendingSectionMerge['primary_id'] ?? $pendingInterruptedTalkMerge ?? null) === $item['section_id']) open @endif>
        <summary class="min-h-11 cursor-pointer py-3 text-cbc-teal-dark">
            {{ $serviceAudio ? 'Listen and see details' : 'Details' }}
            @if($canSplit || $mergeSecondaryId || $interruptedTalkEndingId || $hasRequeueAction)
                and corrections
            @endif
        </summary>
        @if($serviceAudio && $item['start_time'] !== null)
            <audio class="w-full" preload="none" controls aria-label="Listen to {{ $item['detected_title'] }}"
                src="{{ $serviceAudio }}#t={{ $item['start_time'] }},{{ $item['end_time'] }}"></audio>
        @endif
        <p class="text-gray-500">{{ match ($item['row_type']) {
            'matched' => 'Matches plan',
            'mismatched' => 'Mismatch',
            default => 'Recording only',
        } }}</p>
        @if($item['planned_context'] && $item['row_type'] !== 'unplanned')
            <p>{{ $item['planned_context'] }}</p>
        @endif
        @if($summary !== '')
            <p class="mt-2 max-w-3xl leading-relaxed text-gray-600">{{ $summary }}</p>
        @endif

        @if($showExcerpt)
            <blockquote class="mt-2 max-w-3xl border-l-2 border-gray-200 pl-3 italic leading-relaxed text-gray-600">
                “{{ $excerpt }}”
            </blockquote>
        @endif

        <div class="space-y-3">
            @if($item['mismatch_reason'])
                <div class="rounded-lg border border-amber-200 bg-amber-50 p-3 text-sm text-amber-800">
                    <p class="font-medium">Plan and recording differ</p>
                    <p>{{ str($item['mismatch_reason'])->replace('_', ' ')->ucfirst() }}</p>
                </div>
            @endif

            @if($reviewPanel === null && $hasRequeueAction)
                <div class="flex flex-wrap items-center justify-between gap-3 rounded-lg border border-gray-200 bg-gray-50 px-3 py-2">
                    <p class="text-xs text-gray-600">You chose not to publish this clip.</p>
                    <x-form-button type="button" size="xs" variant="outline" wire:click="requeue({{ $item['section_id'] }})">
                        Send for review again
                    </x-form-button>
                </div>
            @endif

            @if($mergeSecondaryId !== null)
                @php $pendingSectionMergePair = $pendingSectionMerge ?? null; @endphp
                @if($pendingSectionMergePair !== null
                    && $pendingSectionMergePair['primary_id'] === $item['section_id']
                    && $pendingSectionMergePair['secondary_id'] === $mergeSecondaryId)
                    <div class="rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm">
                        <p class="font-medium text-amber-900">Merge these two {{ $item['type_label'] }} sections into one?</p>
                        <div class="mt-3 flex flex-wrap gap-2">
                            <x-form-button variant="primary" size="sm" wire:click="confirmMerge">Confirm merge</x-form-button>
                            <x-form-button variant="outline" size="sm" wire:click="cancelMerge">Cancel</x-form-button>
                        </div>
                    </div>
                @else
                    <x-form-button variant="ghost" size="sm" wire:click="initiateMerge({{ $item['section_id'] }}, {{ $mergeSecondaryId }})">
                        Merge with the next {{ $item['type_label'] }} section
                    </x-form-button>
                @endif
            @endif

            @if($interruptedTalkEndingId !== null)
                @if(($pendingInterruptedTalkMerge ?? null) === $item['section_id'])
                    <div class="rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm">
                        <p class="font-medium text-amber-900">Make this talk, the readings and prayers after it, and the next talk one talk?</p>
                        <p class="mt-1 text-amber-800">The merged clip includes everything between the two talks, including any brief introductions or greetings. Leave them separate when the next talk starts something new.</p>
                        <div class="mt-3 flex flex-wrap gap-2">
                            <x-form-button variant="primary" size="sm" wire:click="confirmInterruptedTalkMerge">Confirm merge</x-form-button>
                            <x-form-button variant="outline" size="sm" wire:click="cancelInterruptedTalkMerge">Cancel</x-form-button>
                        </div>
                    </div>
                @else
                    <x-form-button variant="ghost" size="sm" wire:click="initiateInterruptedTalkMerge({{ $item['section_id'] }})">
                        Merge the next talk and what separates it into this talk
                    </x-form-button>
                @endif
            @endif

            @if($canSplit)
                <form wire:submit="splitSection({{ $item['section_id'] }})" class="flex flex-wrap items-end gap-2">
                    <x-input
                        id="split-at-{{ $item['section_id'] }}"
                        label="Split this section at (minutes:seconds)"
                        type="text"
                        wire:model="splitTimes.{{ $item['section_id'] }}"
                        placeholder="{{ \App\Support\ServiceTimestamp::format(((float) $item['start_time'] + (float) $item['end_time']) / 2) }}"
                        class="w-32"
                    />
                    <x-form-button type="submit" variant="outline" size="sm" wire:target="splitSection({{ $item['section_id'] }})">Split in two</x-form-button>
                </form>
            @endif
        </div>
    </details>
</li>
