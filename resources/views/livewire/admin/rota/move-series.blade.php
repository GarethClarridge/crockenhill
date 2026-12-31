@use('App\Enums\RotaMoveCause')
@use('App\Enums\RotaMoveChoice')
<div>
    @php($close = '$wire.$parent.cancelMove()')
    @if($saved)
        {{-- The rota is taking this away. --}}
    @elseif($move === null)
        <x-admin.dialog wire:key="move-series-stale" title="Nothing was saved" :close="$close" data-rota-move="stale">
            <x-alert type="error" title="Someone else has changed this service since you opened it">
                <p>Go back to see what changed. What you typed is still there.</p>
            </x-alert>
            <x-slot:buttons>
                <x-form-button type="button" variant="outline" wire:click="$parent.cancelMove()">Back</x-form-button>
            </x-slot:buttons>
        </x-admin.dialog>
    @else
        <x-admin.dialog wire:key="move-series" :title="$plan ? 'Save '.$plan->sunday->date->format('j F Y').', '.$plan->service->value : 'Find dates'" submit="save" :close="$close" data-rota-move="preview">
            @if($changedElsewhere)
                <x-alert type="error" title="The rota has changed since this preview">
                    <p>Nothing was saved. The preview below is up to date: check it, then save.</p>
                </x-alert>
            @endif
            @foreach($move->series as $series)
                @php($material = $series->series->material)
                <section class="space-y-4" wire:key="move-{{ $material->value }}" aria-label="{{ $series->series->name }}" data-rota-move-series="{{ $material->value }}">
                    @if($series->cause === RotaMoveCause::Waiting)
                        <p class="text-sm text-gray-600">Each {{ $material->one() }} in “{{ $series->series->name }}” ({{ $series->series->kind() }}) with no date goes where it belongs in the order. Those after it make way.</p>
                    @elseif($series->cause === RotaMoveCause::PassageNoted)
                        <x-alert type="info" :title="'Check the passages in “'.$series->series->name.'”'" data-rota-passages>
                            @foreach($series->check->notices as $notice)<p>{{ $notice }}</p>@endforeach
                            <p>If that is what you want, save. If not, go back and change the passage.</p>
                        </x-alert>
                    @else
                        @if($series->check)
                            <x-alert type="info" :title="'Check the passages in “'.$series->series->name.'”'" data-rota-passages>
                                @foreach($series->check->notices as $notice)<p>{{ $notice }}</p>@endforeach
                            </x-alert>
                        @endif
                        <x-radio-group
                            wire:model.live="choices.{{ $material->value }}"
                            :label="match ($series->cause) {
                                RotaMoveCause::Freed => 'This Sunday now has room for a '.$material->one().'. What should happen to the series “'.$series->series->name.'”?',
                                RotaMoveCause::PassageCovers, RotaMoveCause::PassageMeets => 'What should happen to the later sermons?',
                                default => '“'.$series->label.'” from the series “'.$series->series->name.'” was planned here. What should happen to it?',
                            }"
                            :options="array_map(fn (RotaMoveChoice $choice): array => ['id' => $choice->value, ...match ($choice) {
                                RotaMoveChoice::MoveOn => ['name' => 'Move it and the rest of the series on', 'hint' => 'It goes to the next Sunday with room, and the others make way in order.'],
                                RotaMoveChoice::Hold => ['name' => 'Keep the later dates as they are', 'hint' => 'It stays in the series with no date for now.'],
                                RotaMoveChoice::Remove => ['name' => 'Take it out of the series', 'hint' => 'The later dates stay as they are.'],
                                RotaMoveChoice::BringForward => ['name' => 'Bring the series forward', 'hint' => 'The next one comes here, and the others follow in order.'],
                                RotaMoveChoice::GiveDates => ['name' => 'Find dates'],
                                RotaMoveChoice::MarkCovered => [
                                    'name' => count($series->check->covered) === 1 ? 'Mark it as covered and bring the later ones forward' : 'Mark them as covered and bring the later ones forward',
                                    'hint' => $series->check->next ? 'The next one then starts where this one ends: '.$series->check->nextPassage.'.' : 'The history keeps what was planned.',
                                ],
                                RotaMoveChoice::StartNext => ['name' => 'Change the next one to '.$series->check->nextPassage, 'hint' => 'It keeps its date, and ends where it did.'],
                                RotaMoveChoice::Leave => match ($series->cause) {
                                    RotaMoveCause::Freed => ['name' => 'Leave the series on the dates it has'],
                                    RotaMoveCause::PassageCovers, RotaMoveCause::PassageMeets => ['name' => 'Keep the planned dates and passages', 'hint' => 'Only the service you edited changes.'],
                                    default => ['name' => 'Nothing: this is the same '.$material->one().', reworded'],
                                },
                            }], $series->cause->choices())"
                        />
                    @endif

                    @if($series->hasSpeakers)
                        <x-checkbox wire:model.live="withSpeakers.{{ $material->value }}" :label="'Move the speakers too, each with their own '.$material->one()"
                            hint="Otherwise they keep the dates they have agreed. Leaders, notes and other duties never move." />
                    @endif

                    @if($series->problems !== [])
                        <x-alert type="error" title="The speakers can’t move yet">
                            <ul class="mt-1 list-disc space-y-1 pl-5">
                                @foreach($series->problems as $problem)<li>{{ $problem }}</li>@endforeach
                            </ul>
                            <p class="mt-1">Cancel and change those services first, or leave the speakers on their dates.</p>
                        </x-alert>
                    @elseif($series->speakersMoving !== [])
                        <div class="text-sm">
                            <p class="font-medium text-gray-900">Speakers who change date. Check with each of them.</p>
                            <ul class="mt-1 list-disc space-y-1 pl-5">
                                @foreach($series->speakersMoving as $speaker)<li>{{ $speaker }}</li>@endforeach
                            </ul>
                        </div>
                    @endif

                    <div class="text-sm" aria-live="polite" data-rota-move-summary>
                        <p class="font-medium text-gray-900">
                            {{ $series->dates === [] ? 'No Sunday has room, so nothing changes.' : trans_choice('{1} 1 Sunday changes.|[2,*] :count Sundays change.', $series->changedServices()) }}
                            {{ $series->waiting === [] ? '' : trans_choice('{1} 1 has no date.|[2,*] :count have no date.', count($series->waiting)) }}
                            Nothing is saved yet.
                        </p>
                    </div>

                    @include('livewire.admin.rota.partials.move-dates')

                    @if($series->waiting !== [])
                        <x-alert type="warning" :title="count($series->waiting).' with no date'">
                            <p>Kept in the series, to be given {{ count($series->waiting) === 1 ? 'a date' : 'dates' }} later: {{ implode(', ', $series->waiting) }}.
                                @if($series->choice !== RotaMoveChoice::Hold) No Sunday left on the rota has room. @endif
                            </p>
                        </x-alert>
                    @endif
                </section>
            @endforeach
            @if(count($edit) > 3)
                {{-- More than the words, so it came from the service's form. --}}
                <p class="text-sm text-gray-600">Anything else you changed on this service is saved at the same time.</p>
            @endif

            <x-slot:buttons>
                <x-form-button type="button" variant="outline" wire:click="$parent.cancelMove()">{{ $plan ? 'Back to the service' : 'Cancel' }}</x-form-button>
                @if($move->canBeSaved())
                    <x-form-button variant="primary" icon="check" wire:target="save" loading-label="Saving...">{{ $plan ? 'Save all of this' : 'Save these dates' }}</x-form-button>
                @endif
            </x-slot:buttons>
        </x-admin.dialog>
    @endif
</div>
