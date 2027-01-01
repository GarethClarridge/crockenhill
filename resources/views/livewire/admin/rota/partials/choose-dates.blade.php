<div class="space-y-4" x-data="{ choosing: false }" data-print-hide data-rota-dates>
    <div class="flex flex-wrap items-center gap-x-6 gap-y-3">
        {{-- With no wire:target these stay pressable while the page loads, so a keyboard keeps its place. --}}
        <div class="flex flex-wrap items-center gap-2" role="group" aria-label="Dates shown">
            @if($hasPrevious)
                <x-form-button type="button" variant="outline" size="sm" class="min-h-11 lg:min-h-9" wire:target="" wire:click="previousDates">
                    Previous<span class="sr-only"> dates</span>
                </x-form-button>
            @endif
            <x-form-button type="button" variant="outline" size="sm" class="min-h-11 lg:min-h-9" wire:target="" wire:click="thisSunday">This Sunday</x-form-button>
            @if($hasNext)
                <x-form-button type="button" variant="outline" size="sm" class="min-h-11 lg:min-h-9" wire:target="" wire:click="nextDates">
                    Next<span class="sr-only"> dates</span>
                </x-form-button>
            @endif
            @if($hasThisTerm)
                <x-form-button type="button" variant="outline" size="sm" class="min-h-11 lg:min-h-9" wire:target="" wire:click="thisTerm">This term</x-form-button>
            @endif
            @if($hasNextTerm)
                <x-form-button type="button" variant="outline" size="sm" class="min-h-11 lg:min-h-9" wire:target="" wire:click="nextTerm">Next term</x-form-button>
            @endif
            <x-form-button type="button" variant="outline" size="sm" class="min-h-11 lg:min-h-9" icon="calendar"
                x-on:click="choosing = ! choosing" x-bind:aria-expanded="choosing" aria-controls="rota-choose-dates">Choose dates</x-form-button>
        </div>
        <p class="font-semibold text-gray-900" role="status">{{ $datesTitle }}</p>
        <x-checkbox label="Only show gaps" wire:model.live="gaps"
            hint="Coming services marked “needs cover”, or with no leader or preacher" />
    </div>
    @if($missingTerm)
        <p class="text-sm text-gray-600">{{ $missingTerm }}</p>
    @endif

    <form id="rota-choose-dates" wire:submit="showChosenDates" x-show="choosing" x-cloak
        class="flex flex-wrap items-start gap-x-6 gap-y-4 rounded-lg border border-gray-300 bg-white p-4">
        <div class="w-40">
            <x-select label="A whole year" wire:model.live="chosenYear" :options="$yearOptions" placeholder="Choose a year" />
        </div>
        <div class="w-full sm:w-80">
            <x-select label="A school term" wire:model.live="chosenTerm" :options="$termOptions" placeholder="Choose a term"
                hint="With the holidays after it. Kent County Council’s dates: some schools set their own." />
        </div>
        <div class="w-44">
            <x-input type="date" label="First date" wire:model="chosenFrom" required />
        </div>
        <div class="w-44">
            <x-input type="date" label="Last date" wire:model="chosenTo" required />
        </div>
        <div class="sm:pt-6">
            <x-form-button variant="primary" size="sm" class="min-h-11 lg:min-h-9" wire:target="showChosenDates">Show these dates</x-form-button>
        </div>
    </form>
</div>
