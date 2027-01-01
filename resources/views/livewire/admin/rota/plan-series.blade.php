@use('App\Enums\RotaMaterial')
@use('App\Livewire\Forms\RotaSeriesFormData')
<div>
    @if($saved)
        {{-- The rota is taking this away. --}}
    @elseif($schedule === null)
        <x-admin.dialog wire:key="plan-series-form" title="Plan a series" submit="preview" close="$wire.$parent.closeSeries()" data-rota-plan-series="form">
            <div class="grid gap-4 sm:grid-cols-2">
                <x-select label="What" wire:model.live="form.material" :options="$materialOptions" />
                <x-select label="Service" wire:model.live="form.service" :options="$serviceOptions" />
            </div>
            <x-select label="Start with" wire:model.live="form.source" :options="[
                ['id' => RotaSeriesFormData::NEW, 'name' => 'New titles'],
                ['id' => RotaSeriesFormData::LINKED, 'name' => ($material === RotaMaterial::Sermon ? 'Sermons' : 'Talks').' already on the rota'],
            ]" />

            @if($isLinked)
                <x-input label="Series name" wire:model="form.name" autocomplete="off" required hint="Services that already have a series name keep their own" />
                <fieldset>
                    <legend class="mb-2 text-sm font-medium text-gray-700">Which ones are in the series</legend>
                    <div class="space-y-1">
                        @forelse($linkable as $plan)
                            <div class="py-2 lg:py-1" wire:key="linkable-{{ $material->value }}-{{ $plan->id }}">
                                <x-checkbox :id="'link-'.$plan->id" wire:model="form.chosen" :value="$plan->id"
                                    :label="$plan->sunday->date->format('j F Y').': '.implode(' · ', array_filter($plan->material($material)))" />
                            </div>
                        @empty
                            <p class="text-sm text-gray-600">None of the coming {{ lcfirst($material->label()) }} can be chosen. Each needs a title{{ $material === RotaMaterial::Sermon ? ' or passage' : '' }}, and can be in only one series.</p>
                        @endforelse
                    </div>
                    @foreach(['form.chosen', 'form.chosen.*'] as $field)
                        @error($field)<p class="mt-1 text-sm text-red-600" role="alert">{{ $message }}</p>@enderror
                    @endforeach
                </fieldset>
            @else
                <x-select label="First Sunday" wire:model="form.firstSunday" :options="$sundayOptions" placeholder="Choose a Sunday" required />
                @if($material === RotaMaterial::ChildrensTalk)
                    <div class="flex flex-wrap items-end gap-3">
                        <div class="min-w-48 flex-1">
                            <x-select label="Books of the Bible, starting from" wire:model="firstBook" :options="$bookOptions" />
                        </div>
                        <x-form-button type="button" variant="outline" size="sm" class="min-h-11 lg:min-h-9" wire:click="fillBooks">Fill in the books</x-form-button>
                    </div>
                @endif
                <x-input label="Series name" wire:model="form.name" autocomplete="off" required />
                <x-textarea label="Titles, one on each line" wire:model="form.titles" rows="8" required />
                @if($material === RotaMaterial::Sermon)
                    <x-textarea label="Passages, one on each line (optional)" wire:model="form.passages" rows="8"
                        hint="In the same order as the titles. Leave a line blank for a sermon with none." />
                @endif
            @endif

            <x-slot:buttons>
                <x-form-button type="button" variant="outline" wire:click="$parent.closeSeries()">Cancel</x-form-button>
                <x-form-button variant="primary" wire:target="preview" loading-label="Checking...">Preview</x-form-button>
            </x-slot:buttons>
        </x-admin.dialog>
    @else
        <x-admin.dialog wire:key="plan-series-preview" :title="'Preview: '.trim($form->name)" submit="save" close="$wire.$parent.closeSeries()" data-rota-plan-series="preview">
            @if($changedElsewhere)
                <x-alert type="error" title="Someone else has changed the rota since this preview">
                    <p>Nothing was saved. The preview below is up to date: check it, then save.</p>
                </x-alert>
            @endif
            <p class="text-sm text-gray-600" tabindex="-1" x-init="$nextTick(() => $el.focus())">
                Nothing is saved yet.
                @if($isLinked)
                    These services keep their dates and words. One with no series name gets this one.
                @else
                    {{ $material->label() }} in the {{ $service->value }}, one a week. Speakers, notes and everything else stay as they are.
                @endif
            </p>

            <ul class="divide-y divide-gray-200 text-sm" aria-label="Sundays">
                @foreach($schedule->dates as $date)
                    @php($day = $date->date->format('j F Y'))
                    @php($speaker = $date->plan?->namedPerson($material->role()))
                    <li wire:key="preview-{{ $date->date->toDateString() }}" class="flex items-center gap-x-3 py-2 lg:py-1">
                        <div class="min-w-0 flex-1 sm:flex sm:gap-x-3">
                            <p class="shrink-0 font-semibold text-gray-900 sm:w-40">{{ $day }}</p>
                            <div class="min-w-0 wrap-break-word">
                                @if($date->item)
                                    <p>{{ $date->item->label() }}@if($speaker)<span class="text-gray-600">, {{ $speaker }}</span>@endif</p>
                                @else
                                    <p class="text-gray-600">Passed over: {{ $date->reason }}</p>
                                @endif
                                @if($notes = $date->plan?->sunday->notes)<p class="text-gray-600">{{ $notes }}</p>@endif
                            </div>
                        </div>
                        @if(! $isLinked && ($date->item || $date->leftOut))
                            {{-- With no wire:target it stays pressable, so a keyboard keeps its place. --}}
                            <x-form-button type="button" variant="outline" size="sm" class="min-h-11 shrink-0 lg:min-h-8" wire:target="" wire:click="toggleSunday('{{ $date->date->toDateString() }}')">
                                {{ $date->leftOut ? 'Use' : 'Leave out' }}<span class="sr-only"> {{ $day }}</span>
                            </x-form-button>
                        @endif
                    </li>
                @endforeach
            </ul>

            @if($schedule->waiting !== [])
                <x-alert type="warning" :title="count($schedule->waiting).' with no date yet'">
                    <p>{{ $lastSunday ? 'The rota goes up to '.\Carbon\CarbonImmutable::parse($lastSunday)->format('j F Y').'.' : 'There are no Sundays left on the rota.' }} These are kept in the series: {{ implode(', ', array_map(fn ($item) => $item->label(), $schedule->waiting)) }}</p>
                </x-alert>
            @endif

            <x-slot:buttons>
                <x-form-button type="button" variant="outline" wire:click="$parent.closeSeries()">Cancel</x-form-button>
                <x-form-button type="button" variant="outline" wire:click="backToForm">Back</x-form-button>
                <x-form-button variant="primary" icon="check" wire:target="save" loading-label="Saving...">Save this series</x-form-button>
            </x-slot:buttons>
        </x-admin.dialog>
    @endif
</div>
