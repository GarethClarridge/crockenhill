@if($processingRunView->offersSegmentConfirmation && isset($segmentConfirmations[$run->id]))
    <div>
        <p class="mb-2 text-sm">Choose the speech that contains the sermon. Processing will continue with your selection.</p>
        @if(!$segmentConfirmations[$run->id]['source_available'])
            <p role="alert">The original recording is unavailable. Ask the administrator to restore it before choosing.</p>
        @endif
        @include('livewire.admin.church-services.partials.segment-confirmation', [
            'segmentAudio' => $recordingAudio[$run->id] ?? null,
            'segments' => $segmentConfirmations[$run->id]['segments'],
            'confirmedSegmentId' => $segmentConfirmations[$run->id]['confirmed_segment_id'],
            'requiresReview' => true,
            'sourceAvailable' => $segmentConfirmations[$run->id]['source_available'],
            'confirming' => false,
            'confirmCall' => fn ($segment): string => "confirmRunSegment({$run->id}, {$segment->id})",
            'returnLink' => null,
        ])
    </div>
@endif

@if($check['noSermon'])
    <section class="space-y-3 rounded-lg border border-amber-200 bg-amber-50/50 p-4" id="no-sermon-{{ $run->id }}">

        <p class="text-sm text-gray-700">If one of the sections is the sermon, change its type to Sermon. If this recording has none, say why.</p>
        <x-textarea label="What happened instead of a sermon?" wire:model="noSermonExplanation.{{ $run->id }}" rows="2" />
        <x-form-button type="button" variant="primary" size="xs"
            wire:click="confirmNoSermon({{ $run->id }})"
            wire:target="confirmNoSermon({{ $run->id }})"
            wire:loading.attr="disabled">Confirm no sermon</x-form-button>
    </section>
@endif

@if(isset($ensembleReviewPanels[$run->id]))
    @include('livewire.admin.church-services.partials.ensemble-review', [
        'panel' => $ensembleReviewPanels[$run->id],
        'run' => $run,
    ])
@endif
