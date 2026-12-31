{{-- One service on a Sunday's own page: the plan, then what has arrived for it, which never overrules the plan. --}}
<section
    id="{{ $service->value }}"
    wire:key="sunday-{{ $service->value }}"
    tabindex="-1"
    aria-labelledby="{{ $service->value }}-heading"
    @if($focus === $service->value) x-data x-init="$nextTick(() => ($el.scrollIntoView({ block: 'start' }), $el.focus({ preventScroll: true })))" @endif
    class="scroll-mt-4 break-inside-avoid rounded-lg focus:outline-none focus-visible:ring-2 focus-visible:ring-cbc-teal"
>
    <x-card>
        <div class="mb-3 flex items-start justify-between gap-3">
            <h2 id="{{ $service->value }}-heading" class="font-display text-2xl text-gray-900">{{ $service->label() }}</h2>
            @if($plan)
                @include('livewire.admin.rota.partials.edit-service-button', ['nameShown' => false])
            @endif
        </div>

        @if($plan === null)
            <p class="text-gray-600">{{ $isComing ? 'Not on the rota yet. The rota page can add it.' : 'Nothing was planned here.' }}</p>
        @else
            @if($plan->not_held_here)
                <p>{{ $plan->notHeldLabel() }}</p>
            @else
                <dl class="space-y-1">
                    @include('livewire.admin.rota.partials.service-details', ['without' => [], 'showOmitted' => true, 'showUsual' => true])
                </dl>
            @endif
            @include('livewire.admin.rota.partials.calendar-warning')
            @if($calendarIsUnclear && ! $plan->not_held_here)
                <p class="mt-1 text-xs text-gray-600" data-print-hide>The church calendar does not clearly show this service.</p>
            @endif
            @if($plan->latestChange)
                <p class="mt-1 text-xs text-gray-600" data-print-hide>Changed by {{ $plan->latestChange->byline() }}</p>
            @endif
        @endif

        @include('livewire.admin.rota.partials.service-record')
    </x-card>
</section>
