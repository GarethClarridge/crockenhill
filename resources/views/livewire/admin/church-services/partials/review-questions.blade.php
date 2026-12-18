@php
    $byRun = collect($processingRunViews)->keyBy('run.id');
@endphp
@foreach($checks as $key => $check)
    @php
        $panel = isset($check['section']) ? $sectionReviewPanels[$check['section']] : null;
        $recording = isset($check['run']) ? $byRun[$check['run']] : null;
        $run = $recording?->run;
    @endphp
    <section wire:key="check-{{ $key }}" id="{{ $key }}" tabindex="-1" data-check
        class="scroll-mt-20 rounded-lg border border-gray-200 bg-white p-4 shadow-sm sm:p-6"
        x-data="{ later: false }"
        x-init="$watch('later', value => $dispatch('review-paused', { later: value, key: '{{ $key }}' }))"
        x-on:hashchange.window="if ($el.contains(document.getElementById(location.hash.slice(1)))) later = false">
        @if(count($checks) > 1)
            <p class="text-sm text-gray-500">Check {{ $loop->iteration }} of {{ $loop->count }} remaining</p>
        @endif
        <h2 class="font-display text-2xl">{{ $check['question'] }}</h2>
        @if($run && count($processingRunViews) > 1)
            <p class="text-sm text-gray-600">{{ $recording === $primaryProcessingRunView ? 'Latest recording' : 'Earlier recording' }} · uploaded {{ $run->created_at?->format('j F Y H:i') }}</p>
        @endif
        <div x-show="!later" class="mt-3 space-y-4">
            @if($key === 'plan')
                @include('livewire.admin.church-services.partials.evidence-review', [
                    'proposals' => $evidenceProposals,
                    'changedSinceLoad' => $evidenceChangedSinceLoad,
                ])
            @elseif($key === 'service')
                @if($churchService->pending_structure_merge_source !== null)
                    <p>Two versions of this plan need reconciling. Leave this for the service administrator.</p>
                @else
                    <p>Check the order below. Edit the plan if it needs correcting. Confirming the plan won’t publish a recording.</p>
                    <a href="#service-record" class="inline-flex min-h-11 items-center text-cbc-teal-dark underline">Read the order of service</a>
                    <x-form-button type="button" variant="primary" wire:click="markServiceReviewed({{ $churchService->id }})">The plan is correct</x-form-button>
                @endif
            @elseif(isset($check['groupSignature']))
                <ol class="list-decimal space-y-2 pl-5">
                    @foreach($check['talks'] as $talk)
                        <li>
                            <a class="text-cbc-teal-dark underline" href="#service-section-{{ $talk->id }}">
                                {{ $talk->title ?: 'Talk' }} · {{ \App\Support\ServiceTimestamp::format($talk->start_time) }}–{{ \App\Support\ServiceTimestamp::format($talk->end_time) }}
                            </a>
                        </li>
                    @endforeach
                </ol>
                <p>If a talk continues after a reading or prayer, open its first part above and choose the merge option in the service record.</p>
                <x-form-button type="button" wire:click="confirmSeparateTalks({{ $check['run'] }}, '{{ $check['groupSignature'] }}')">
                    Yes, they’re separate talks
                </x-form-button>
            @elseif($panel)
                @php $item = collect($recording->serviceFlow)->firstWhere('section_id', $panel['section']->id); @endphp
                @if(isset($sectionEdits[$panel['section']->id]))
                    @include('livewire.admin.church-services.partials.section-review-panel')
                @else
                    <p>{{ $panel['section']->title }} needs checking. Finish any edits, then reload to see the latest details.</p>
                    <x-button :link="route('admin.services.show', $churchService)" variant="outline" inline wire:navigate>Reload review</x-button>
                @endif
            @elseif(isset($check['ensemble']))
                @include('livewire.admin.church-services.partials.ensemble-question', [
                    'panel' => $ensembleReviewPanels[$run->id],
                    'question' => $ensembleReviewPanels[$run->id]['questions'][$check['ensemble']],
                ])
            @else
                @include('livewire.admin.church-services.partials.recording-questions', ['processingRunView' => $recording])
            @endif
        </div>
        <p x-cloak x-show="later" role="status" class="mt-2 text-gray-700">{{ isset($check['ensemble']) ? 'Skipped for this visit. Nothing was saved, so it stays on your list.' : 'Still to check. This will stay on your list.' }}</p>
        <x-form-button type="button" variant="ghost" class="mt-2 min-h-11" x-on:click="
            later = !later
            $el.closest('[data-check]').querySelectorAll('audio,video').forEach(player => player.pause())
            if (later) {
                const next = $el.closest('[data-check]').nextElementSibling
                if (next?.matches('[data-check]')) $nextTick(() => next.focus())
            }
        ">
            <span x-text="later ? 'Return to this question' : @js(isset($check['ensemble']) ? 'Skip for now without saving' : 'I’m not sure — leave for later')">Leave for later</span>
        </x-form-button>
    </section>
@endforeach
@foreach($ensembleReviewPanels as $runId => $answers)
    @if($answers['recorded'] !== [] || $answers['awaiting_recut'])
        @include('livewire.admin.church-services.partials.ensemble-review', ['panel' => $answers, 'run' => $byRun[$runId]->run])
    @endif
@endforeach
