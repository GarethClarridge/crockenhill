<x-admin.page
    title="Sunday rota"
    description="Both services, what still needs arranging, and what has arrived. Only admins can see this."
    :show-heading="false"
>
    @include('livewire.admin.rota.partials.print-styles', ['page' => 'A4 portrait'])

    <x-slot:actions>
        <div class="flex flex-wrap gap-2" data-print-hide>
            <x-button :link="$rotaUrl" variant="outline" icon="arrow-left" inline>Back to the rota</x-button>
            <x-form-button type="button" variant="outline" icon="printer" x-on:click="window.print()">Print</x-form-button>
        </div>
    </x-slot:actions>

    @include('livewire.admin.rota.partials.last-move')

    <div class="space-y-6 print:space-y-3 print:text-sm" data-rota-print>
        <h2 class="hidden font-display text-2xl print:block">{{ $day->format('l j F Y') }}</h2>

        @include('livewire.admin.rota.partials.arranging')

        @if($sunday)
            <section class="flex flex-wrap items-center gap-x-4 gap-y-1" aria-labelledby="sunday-notes-heading">
                <h2 id="sunday-notes-heading" class="font-semibold text-gray-900">Notes</h2>
                <p @class(['text-gray-600' => ! $sunday->notes])>{{ $sunday->notes ?? 'None' }}</p>
                @include('livewire.admin.rota.partials.date-label')
                @include('livewire.admin.rota.partials.note-button')
                @if($sunday->latestChange)
                    <p class="text-xs text-gray-600" data-print-hide>Changed by {{ $sunday->latestChange->byline() }}</p>
                @endif
            </section>
        @endif

        <div class="grid items-start gap-6 lg:grid-cols-2 print:grid-cols-2 print:gap-3">
            @foreach($services as $entry)
                @include('livewire.admin.rota.partials.sunday-service', $entry)
            @endforeach
        </div>

        @if($otherService)
            <p class="text-sm text-gray-700" data-print-hide>
                Another service is recorded on this date as “Other”. It is not matched to the morning or the evening.
                <x-button :link="route('admin.services.show', $otherService)" variant="outline" size="sm" class="min-h-11 lg:min-h-0" inline>Open the other service</x-button>
            </p>
        @endif

        @if($sunday)
            <livewire:admin.rota.edit-rota-notices :sunday-id="$sunday->id" :key="'notices-'.$sunday->id" />
        @endif

        {{-- Anything more about the whole Sunday goes here, such as its service plans (#1587). --}}
    </div>

    @if($editingService || $editingSunday)
        @include('livewire.admin.rota.partials.editor')
    @endif
    @include('livewire.admin.rota.partials.series-dialogs')
</x-admin.page>
