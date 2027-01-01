@php
    /** @var \App\Data\ChurchServiceProcessingRunView $processingRunView */
    $run = $processingRunView->run;
@endphp

<div id="processing-run-{{ $run->id }}" wire:key="processing-run-{{ $run->id }}" class="space-y-4">
    @include('livewire.admin.church-services.partials.recorded-parts')

    @if($processingRunView->isWaitingForSections())
        <p class="rounded-lg bg-sky-50 px-4 py-3 text-sm text-sky-800" role="status">
            Sections are not available yet. Processing is still in progress.
        </p>
    @elseif($processingRunView->isFailedWithoutSections())
        <p class="rounded-lg border border-rose-200 bg-rose-50 px-4 py-3 text-sm text-rose-800" role="alert">
            No sections were produced from this upload.
        </p>
    @elseif(! $processingRunView->hasClassifiedSections())
        <p class="text-sm text-gray-500">We couldn’t identify any parts of this recording.</p>
    @endif

    @if($run->canBeRetriedByAdmin())
        <div class="flex flex-wrap items-center justify-between gap-3 rounded-lg border border-rose-200 bg-rose-50 px-4 py-3">
            <p class="min-w-0 break-words text-sm text-rose-800">Processing stopped. {{ $run->operatorFailureMessage() }}</p>
            <x-form-button
                type="button"
                variant="primary"
                size="sm"
                wire:click="retryRecording({{ $run->id }})"
                wire:target="retryRecording({{ $run->id }})"
                loading-label="Starting..."
            >
                Try again
            </x-form-button>
        </div>
    @endif

    @include('livewire.admin.church-services.partials.service-flow', [
        'serviceFlow' => $processingRunView->serviceFlow,
    ])

    <details class="rounded-lg border border-gray-200 bg-gray-50">
        <summary class="min-h-11 cursor-pointer px-4 py-3 text-sm font-semibold text-gray-800 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-cbc-teal">
            Technical processing details
        </summary>
        <div class="space-y-4 border-t border-gray-200 p-4">
            <p class="text-sm">Uploaded {{ $run->created_at?->format('j F Y H:i') }} · {{ $run->status->label() }}</p>
            @if($run->error_message)
                <p class="break-words text-sm">{{ $run->operatorFailureMessage() }}</p>
            @endif
            <dl class="grid gap-3 text-xs sm:grid-cols-2">
                <div>
                    <dt class="text-gray-500">Run ID</dt>
                    <dd class="break-all font-mono text-gray-800">{{ $run->processing_id }}</dd>
                </div>
                @if($run->original_filename)
                    <div>
                        <dt class="text-gray-500">Source filename</dt>
                        <dd class="break-all text-gray-800">{{ $run->original_filename }}</dd>
                    </div>
                @endif
            </dl>

            @if($processingRunView->hasProcessingTimeline())
                @include('livewire.admin.church-services.partials.processing-step-timeline', [
                    'processingTimeline' => $processingRunView->processingTimeline,
                ])
            @endif

            <div class="border-t border-gray-200 pt-4">
                <x-form-button
                    type="button"
                    variant="danger"
                    size="sm"
                    icon="trash"
                    wire:click="deleteUpload({{ $run->id }})"
                    wire:target="deleteUpload({{ $run->id }})"
                    wire:confirm="Delete this livestream upload? This will remove the processing run, projected service items, and any sermons or assets created from it."
                >
                    Delete upload
                </x-form-button>
            </div>
        </div>
    </details>
</div>
