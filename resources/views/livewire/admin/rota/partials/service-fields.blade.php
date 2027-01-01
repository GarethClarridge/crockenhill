@use('App\Enums\RotaMaterial')
@use('App\Enums\RotaRole')
{{-- A change that decides who does something else refreshes the form, once the field is left. --}}
@php($draft = $serviceForm->draft())
<datalist id="rota-names">
    @foreach($nameSuggestions as $suggestion)<option value="{{ $suggestion }}"></option>@endforeach
</datalist>
<datalist id="rota-partners">
    @foreach($partnerSuggestions as $suggestion)<option value="{{ $suggestion }}"></option>@endforeach
</datalist>
<datalist id="rota-sermon-series">
    @foreach($sermonSeriesSuggestions as $suggestion)<option value="{{ $suggestion }}"></option>@endforeach
</datalist>
<datalist id="rota-talk-series">
    @foreach($talkSeriesSuggestions as $suggestion)<option value="{{ $suggestion }}"></option>@endforeach
</datalist>

<div class="space-y-3" x-on:change="$wire.$refresh()">
    <x-checkbox label="No service at Crockenhill" wire:model="serviceForm.notHeldHere" />
    <div wire:show="serviceForm.notHeldHere" wire:cloak>
        <x-input label="Reason, or where it is instead" wire:model="serviceForm.notHeldReason" placeholder="e.g. 5 Churches" />
    </div>
</div>

<div class="space-y-3" x-on:change="$wire.$refresh()">
    @include('livewire.admin.rota.partials.person-fields', ['label' => 'Leader', 'chosen' => 'leaderId', 'typed' => 'leader'])
    @include('livewire.admin.rota.partials.needs-cover', ['role' => RotaRole::Leader])
</div>

@if($editingService->isMorning())
<fieldset class="border-t border-gray-200 pt-4">
    <legend class="float-left mb-3 w-full font-semibold text-gray-900">Children’s talk</legend>
    <div class="clear-both space-y-4">
        <x-checkbox label="Children’s talk this morning" wire:model="serviceForm.hasChildrensTalk" />
        <p wire:show="! serviceForm.hasChildrensTalk" wire:cloak class="text-sm text-gray-600">None this morning. Anything already saved here is kept, but not used, until this is ticked again.</p>
        <div wire:show="serviceForm.hasChildrensTalk" wire:cloak class="space-y-4">
            @include('livewire.admin.rota.partials.person-fields', ['label' => 'Speaker', 'chosen' => 'childrensTalkSpeakerId', 'typed' => 'childrensTalkSpeaker'])
            <div class="grid gap-4 sm:grid-cols-2">
                <x-input label="Series" wire:model="serviceForm.childrensTalkSeries" list="rota-talk-series" autocomplete="off" />
                <x-input label="Title" wire:model="serviceForm.childrensTalkTitle" autocomplete="off" />
            </div>
            @include('livewire.admin.rota.partials.slot-series', ['material' => RotaMaterial::ChildrensTalk])
            @include('livewire.admin.rota.partials.needs-cover', ['role' => RotaRole::ChildrensTalk])
        </div>
    </div>
</fieldset>

<fieldset class="border-t border-gray-200 pt-4">
    <legend class="float-left mb-3 w-full font-semibold text-gray-900">Mission slot</legend>
    <div class="clear-both space-y-4">
        <x-checkbox label="Mission slot this morning" wire:model="serviceForm.hasMissionSlot" />
        <p wire:show="! serviceForm.hasMissionSlot" wire:cloak class="text-sm text-gray-600">None this morning. Anything already saved here is kept, but not used, until this is ticked again.</p>
        <div wire:show="serviceForm.hasMissionSlot" wire:cloak class="space-y-4">
            <div class="grid gap-4 sm:grid-cols-2">
                <x-input label="Speaker" wire:model="serviceForm.missionSpeaker" list="rota-names" autocomplete="off" />
                <x-input label="Partner organisation" wire:model="serviceForm.missionPartner" list="rota-partners" autocomplete="off" />
            </div>
            @include('livewire.admin.rota.partials.needs-cover', ['role' => RotaRole::Mission])
        </div>
    </div>
</fieldset>
@else
    <x-textarea label="Prayer topics" wire:model="serviceForm.prayerTopics" rows="2" maxlength="500" />
@endif

<div x-on:change="$wire.$refresh()">
    @include('livewire.admin.rota.partials.usual-person', ['role' => RotaRole::Reader, 'label' => 'Bible reader', 'field' => 'reader'])
</div>

<fieldset class="border-t border-gray-200 pt-4">
    <legend class="float-left mb-3 w-full font-semibold text-gray-900">Sermon</legend>
    <div class="clear-both space-y-4">
        @include('livewire.admin.rota.partials.person-fields', ['label' => 'Preacher', 'chosen' => 'preacherId', 'typed' => 'visitingPreacher'])
        @include('livewire.admin.rota.partials.needs-cover', ['role' => RotaRole::Preacher])
        <div class="grid gap-4 sm:grid-cols-2">
            <x-input label="Series" wire:model="serviceForm.sermonSeries" list="rota-sermon-series" autocomplete="off" />
            <x-input label="Title" wire:model="serviceForm.sermonTitle" autocomplete="off" />
        </div>
        <x-input label="Passage" wire:model="serviceForm.passage" placeholder="e.g. John 3:16-21" autocomplete="off" />
        @include('livewire.admin.rota.partials.slot-series', ['material' => RotaMaterial::Sermon])
    </div>
</fieldset>

<fieldset class="border-t border-gray-200 pt-4" x-on:change="$wire.$refresh()">
    <legend class="float-left mb-3 w-full font-semibold text-gray-900">Communion</legend>
    <div class="clear-both space-y-4">
        <x-checkbox label="Communion at this service" wire:model="serviceForm.communion" />
        <div wire:show="serviceForm.communion" wire:cloak class="space-y-4">
            <div class="space-y-3">
                <x-input label="Leading" wire:model="serviceForm.communionLeader" list="rota-names" autocomplete="off" />
                @include('livewire.admin.rota.partials.needs-cover', ['role' => RotaRole::CommunionLeader])
            </div>
            @include('livewire.admin.rota.partials.usual-person', ['role' => RotaRole::CommunionPrayer, 'label' => 'Praying', 'field' => 'communionPrayer'])
            @if(RotaRole::CommunionDistribution->usuallyDoneBy($editingService->service))
                @include('livewire.admin.rota.partials.usual-person', ['role' => RotaRole::CommunionDistribution, 'label' => 'Distributing', 'field' => 'communionDistribution', 'several' => true])
            @else
                <div class="space-y-3">
                    <x-input label="Distributing" wire:model="serviceForm.communionDistribution" placeholder="Names, with commas between them" autocomplete="off" />
                    @include('livewire.admin.rota.partials.needs-cover', ['role' => RotaRole::CommunionDistribution])
                </div>
            @endif
        </div>
    </div>
</fieldset>
