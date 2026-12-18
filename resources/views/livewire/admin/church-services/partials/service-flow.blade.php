@php
    $serviceAudio = $recordingAudio[$run->id] ?? null;
    [$planOnly, $recorded] = collect($serviceFlow)->partition(fn ($item) => $item['row_type'] === 'planned_only');
    $transitions = $recorded->filter(fn ($row) =>
        in_array(strtolower(trim((string) $row['detected_title'])), ['transition', 'song introduction', 'handover to the sermon'], true)
        && !isset($sectionReviewPanels[$row['section_id']])
        && !isset($ensembleQuestionsBySection[$row['section_id']])
        && $row['publication_status'] === \App\Enums\ServiceSectionPublicationStatus::NotApplicable
    )->pluck('section_id')->all();
@endphp
@if($recorded->isNotEmpty())
    <div x-data="{ showAll: false }">
        @if($transitions)
            <x-form-button type="button" variant="outline" x-on:click="showAll = !showAll" x-bind:aria-expanded="showAll">
                <span x-text="showAll ? 'Hide introductions and transitions' : 'Show introductions and transitions ({{ count($transitions) }})'">Show introductions and transitions</span>
            </x-form-button>
        @endif
        <ol class="divide-y divide-gray-200">
            @foreach($recorded as $flowItem)
                @include('livewire.admin.church-services.partials.service-flow-row', [
                    'item' => $flowItem,
                ])
            @endforeach
        </ol>
    </div>
@endif
@if($planOnly->isNotEmpty())
    <details @if($recorded->isEmpty()) open @endif>
        <summary class="min-h-11 cursor-pointer py-3 font-semibold">{{ $recorded->isEmpty() ? 'Plan only' : 'Compare other entries' }} · {{ $planOnly->count() }} unmatched</summary>
        @if($recorded->isNotEmpty())
            <p class="text-sm text-gray-600">These entries from the plan or recording may already appear above. They don’t mean something was missed or happened twice.</p>
        @endif
        <ul class="list-disc space-y-1 pl-5">
            @foreach($planOnly as $entry)
                <li>{{ $entry['planned_title'] }}</li>
            @endforeach
        </ul>
    </details>
@endif
