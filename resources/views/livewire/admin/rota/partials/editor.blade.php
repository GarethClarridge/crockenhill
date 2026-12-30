@php
    $entrySunday = $editingService->sunday ?? $editingSunday;
    $editorTitle = $editingService
        ? $editingService->service->label().' service, '.$entrySunday->date->format('j F Y')
        : $entrySunday->date->format('j F Y');
@endphp

<div
    wire:key="rota-editor-{{ $editingService ? 'service' : 'sunday' }}-{{ ($editingService ?? $editingSunday)->id }}"
    x-data="{ open: true }"
    x-trap.noscroll="open"
    x-on:keydown.escape.window="$wire.closeEditor()"
    class="fixed inset-0 z-[90] flex items-end justify-center bg-black/50 sm:items-center sm:p-6"
    role="dialog"
    aria-modal="true"
    aria-labelledby="rota-editor-heading"
    data-rota-editor
>
    <form
        wire:submit="{{ $editingService ? 'saveService' : 'saveSunday' }}"
        class="flex max-h-full w-full max-w-2xl flex-col rounded-t-lg bg-white shadow-xl sm:rounded-lg"
    >
        <h2 id="rota-editor-heading" class="border-b border-gray-200 px-4 py-3 font-display text-2xl sm:px-6">{{ $editorTitle }}</h2>

        <div class="space-y-5 overflow-y-auto px-4 py-4 sm:px-6">
            @if($changedElsewhere)
                <x-alert type="error" title="Someone else has changed this since you opened it">
                    <p>Your changes are not saved. The latest change is first under “History” below.</p>
                    <x-form-button type="button" variant="outline" size="sm" class="mt-2" wire:click="reopen">
                        Drop my changes and show theirs
                    </x-form-button>
                </x-alert>
            @endif

            @if($editingService)
                @include('livewire.admin.rota.partials.service-fields')
            @else
                <datalist id="rota-partners">
                    @foreach($partnerSuggestions as $partner)<option value="{{ $partner }}"></option>@endforeach
                </datalist>
                <x-input label="Mission partner" wire:model="sundayForm.missionPartner" list="rota-partners" autocomplete="off" />
                <x-textarea label="Notes" wire:model="sundayForm.notes" rows="2" maxlength="500" placeholder="e.g. Easter Sunday" />
            @endif

            @if($history->isNotEmpty())
                <details class="border-t border-gray-200 pt-3" @if($changedElsewhere) open @endif>
                    <summary class="min-h-11 cursor-pointer py-2 text-sm font-semibold">History · last changed by {{ $history->first()->byline() }}</summary>
                    <ol class="space-y-3 text-sm">
                        @foreach($history as $change)
                            <li wire:key="rota-change-{{ $change->id }}">
                                <p class="font-medium">{{ $change->byline() }}</p>
                                <ul>
                                    @foreach($change->changes as $line)
                                        <li>{{ $line['field'] }}: {{ $line['from'] ?? 'blank' }} → {{ $line['to'] ?? 'blank' }}</li>
                                    @endforeach
                                </ul>
                            </li>
                        @endforeach
                    </ol>
                </details>
            @endif
        </div>

        <div class="flex justify-end gap-2 border-t border-gray-200 px-4 py-3 sm:px-6">
            <x-form-button type="button" variant="outline" wire:click="closeEditor">Cancel</x-form-button>
            @unless($changedElsewhere)
                <x-form-button variant="primary" icon="check" loading-label="Saving..."
                    wire:target="{{ $editingService ? 'saveService' : 'saveSunday' }}">Save</x-form-button>
            @endunless
        </div>
    </form>
</div>
