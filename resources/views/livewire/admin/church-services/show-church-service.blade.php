<x-admin.page
    :title="$churchService->date->format('l j F Y')"
    :description="$churchService->service->label().' service'"
    x-data="{ paused: [] }"
    x-on:review-paused="paused = $event.detail.later ? [...paused, $event.detail.key] : paused.filter(key => key !== $event.detail.key)"
>
    <x-slot:actions>
        @unless($edit)
            <x-form-button
                type="button"
                variant="outline"
                size="sm"
                icon="pencil-square"
                wire:click="startEditingOrderOfService"
            >
                Edit plan
            </x-form-button>
        @endunless
    </x-slot:actions>

    @php
        $held = $primaryProcessingRunView?->needsSermonReview ?? false;
        $complete = $reviewEmailIds === [] && $repairs === [] && $checks === [] && in_array($statusSummary->status, [
            \App\Enums\ChurchServiceRollupStatus::Ready, \App\Enums\ChurchServiceRollupStatus::Published,
        ], true);
    @endphp

    <x-card>
        <div class="flex flex-wrap items-center justify-between gap-3" role="status">
            <div @if($statusSummary->status === \App\Enums\ChurchServiceRollupStatus::Processing) wire:poll.5s @endif>
                @if($checks)
                    <h2 class="font-display text-2xl"><span class="sr-only">Needs review · </span>{{ count($checks) === 1 ? 'One thing to check' : count($checks).' things to check' }}</h2>
                    @if(count($reviewKeys) > 1)
                        <p>{{ count($reviewKeys) - count($checks) }} of {{ count($reviewKeys) }} checks complete this visit</p>
                    @endif
                @elseif($complete)
                    <h2 class="font-display text-2xl text-cbc-teal-dark">All checks complete</h2>
                    <p>You’ve finished reviewing this service.</p>
                    @foreach($primaryProcessingRunView?->run->serviceSections ?? [] as $part)
                        @if(in_array($part->publication_status, [\App\Enums\ServiceSectionPublicationStatus::Approved, \App\Enums\ServiceSectionPublicationStatus::Published], true))
                            <p>{{ $part->title }} · {{ $part->publication_status === \App\Enums\ServiceSectionPublicationStatus::Approved ? 'Approved, waiting for publication' : 'Published' }}</p>
                        @endif
                    @endforeach
                @endif
                @if($held)
                    <p>Processing is paused until the sermon has been checked.</p>
                    <x-button :link="route('admin.services.held')" variant="outline" inline wire:navigate>Review held sermons</x-button>
                @elseif($statusSummary->status === \App\Enums\ChurchServiceRollupStatus::ProcessingFailed)
                    <h2 class="font-display text-2xl">Processing failed</h2>
                @endif
                @if(!$held && (!$checks || $statusSummary->actionUrl || $statusSummary->status === \App\Enums\ChurchServiceRollupStatus::Processing))
                    <p class="text-sm text-gray-700">{{ $statusSummary->explanation }}</p>
                @endif
            </div>
            @if(!$held && $statusSummary->actionUrl)
                <x-button :link="$statusSummary->actionUrl" variant="primary" inline wire:navigate>{{ $statusSummary->actionLabel }}</x-button>
            @elseif($complete)
                <x-button :link="route('admin.services.index').'#needs-attention-heading'" variant="outline" inline wire:navigate>Choose another service to review</x-button>
            @endif
        </div>
        @foreach($reviewEmailIds as $emailId)
            <div class="mt-3">
                <x-button :link="route('admin.services.index').'#review-email-'.$emailId" variant="outline" inline wire:navigate>
                    Review the emailed order{{ count($reviewEmailIds) > 1 ? ' '.$loop->iteration : '' }}
                </x-button>
            </div>
        @endforeach
        @if(count($checks) > 1)
            <nav aria-label="Outstanding checks" class="mt-3 flex flex-wrap gap-x-4">
                @foreach($checks as $key => $check)
                    <a class="inline-flex min-h-11 items-center text-sm text-cbc-teal-dark underline" href="#{{ $key }}">
                        {{ $loop->iteration }}. {{ isset($check['section']) ? ($sectionReviewPanels[$check['section']]['section']->title ?: $check['question']) : $check['question'] }}
                    </a>
                @endforeach
            </nav>
        @endif
    </x-card>

    @if($repairs !== [])
        <x-card>
            <h2 class="font-display text-xl">For the operator</h2>
            <ul class="list-disc space-y-1 pl-5">
                @foreach($repairs as $repair)
                    <li>{{ $repair }}</li>
                @endforeach
            </ul>
        </x-card>
    @endif

    @if($warnings !== [])
        <div class="space-y-2" role="alert">
            @foreach($warnings as $warning)
                <div class="rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800">
                    {{ $warning }}
                </div>
            @endforeach
        </div>
    @endif

    @if($edit)
        <section class="space-y-3" aria-labelledby="edit-plan-heading">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <h2 id="edit-plan-heading" class="font-display text-2xl text-gray-900">Edit plan</h2>
                <div class="flex flex-wrap items-center gap-2">
                    <x-form-button type="button" variant="outline" size="sm" wire:click="cancelEditingOrderOfService">
                        Cancel
                    </x-form-button>
                    <x-form-button type="button" variant="primary" size="sm" icon="check" wire:click="save" loading-label="Saving...">
                        Save plan
                    </x-form-button>
                </div>
            </div>
            <x-card>
                <x-admin.church-services.planned-items-editor
                    :items="$items"
                    :section-type-options="$sectionTypeOptions"
                    :song-suggestions="$songSuggestions"
                    :linked-song-titles="$linkedSongTitles" />
            </x-card>
        </section>
    @endif

    @include('livewire.admin.church-services.partials.review-questions')

    <section id="service-record" class="space-y-3 scroll-mt-6" aria-labelledby="service-record-heading">
        <div>
            <h2 id="service-record-heading" class="font-display text-2xl text-gray-900">Order of service</h2>
        </div>

        <x-card>
            @if($primaryProcessingRunView)
                @include('livewire.admin.church-services.partials.processing-run-card', [
                    'processingRunView' => $primaryProcessingRunView,
                    'isPrimary' => true,
                ])
            @else
                @include('livewire.admin.church-services.partials.planned-only-list', [
                    'items' => $churchService->items,
                ])
            @endif
        </x-card>
    </section>

    @if($plannedRows !== [])
        @include('livewire.admin.church-services.partials.rota-plan')
    @elseif($rotaUrl)
        <x-button :link="$rotaUrl" variant="outline" size="sm" inline>Open this Sunday on the rota</x-button>
    @endif

    @if(count($recordings) > 1)
        <section class="space-y-3" aria-labelledby="recordings-heading">
            <h2 id="recordings-heading" class="font-display text-2xl text-gray-900">Recordings used</h2>
            <x-card>
                <ul class="divide-y divide-gray-200">
                    @foreach($recordings as $recording)
                        <li wire:key="recording-{{ $recording['id'] }}" class="py-3 first:pt-0 last:pb-0">
                            <p @class(['text-sm', 'font-medium text-gray-900' => $recording['unused'] === null, 'text-gray-600' => $recording['unused'] !== null])>
                                {{ $recording['unused'] ?? implode(' · ', $recording['used_for']) }}
                            </p>
                            <p class="mt-1 break-words text-sm text-gray-600">{{ $recording['filename'] ?? 'Unnamed file' }} · Uploaded {{ $recording['uploaded'] }}</p>
                        </li>
                    @endforeach
                </ul>
            </x-card>
        </section>
    @endif

    <details id="service-plan" class="rounded-lg bg-white p-4">
        <summary class="min-h-11 cursor-pointer py-2 font-semibold">{{ $primaryProcessingRunView ? 'Compare with the service plan' : 'About the plan' }}</summary>
        <p>{{ $planSourceLabel }} · {{ $planSourceNote }}</p>
        @if($primaryProcessingRunView)
            @include('livewire.admin.church-services.partials.planned-only-list', ['items' => $churchService->items])
        @endif
    </details>

    @if($otherProcessingRunViews !== [])
        <details class="rounded-lg border border-gray-200 bg-white">
            <summary class="min-h-11 cursor-pointer px-4 py-3 text-sm font-semibold text-gray-900 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-cbc-teal">
                Other uploads ({{ count($otherProcessingRunViews) }})
            </summary>
            <div class="space-y-4 border-t border-gray-200 p-4">
                @foreach($otherProcessingRunViews as $processingRunView)
                    @include('livewire.admin.church-services.partials.processing-run-card', [
                        'processingRunView' => $processingRunView,
                        'isPrimary' => false,
                    ])
                @endforeach
            </div>
        </details>
    @endif

    <details class="rounded-lg border border-gray-200 bg-white">
        <summary class="min-h-11 cursor-pointer px-4 py-3 text-sm font-semibold text-gray-900 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-cbc-teal">
            Import details
        </summary>
        <dl class="grid gap-4 border-t border-gray-200 p-4 text-sm sm:grid-cols-3">
            <div>
                <dt class="text-gray-500">Service record last updated</dt>
                <dd>{{ $churchService->updated_at?->format('j F Y, H:i') }} · {{ $statusSummary->status->label() }}</dd>
            </div>
            <div>
                <dt class="text-gray-500">Parse method</dt>
                <dd class="font-medium text-gray-900">{{ $importMetadata['parse_method'] ?? 'Unknown' }}</dd>
            </div>
            <div>
                <dt class="text-gray-500">Confidence</dt>
                <dd class="font-medium text-gray-900">{{ $confidenceScore !== null ? number_format($confidenceScore * 100, 0).'%' : 'Unknown' }}</dd>
            </div>
            <div>
                <dt class="text-gray-500">Filename mismatch</dt>
                <dd class="font-medium text-gray-900">{{ ($importMetadata['filename_mismatch'] ?? false) ? 'Yes' : 'No' }}</dd>
            </div>
        </dl>
    </details>
</x-admin.page>
