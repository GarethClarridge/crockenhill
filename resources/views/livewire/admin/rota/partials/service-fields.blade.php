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

<div class="space-y-3">
    <x-checkbox label="No service at Crockenhill" wire:model="serviceForm.notHeldHere" />
    <div wire:show="serviceForm.notHeldHere" wire:cloak>
        <x-input label="Reason, or where it is instead" wire:model="serviceForm.notHeldReason" placeholder="e.g. 5 Churches" />
    </div>
</div>

@include('livewire.admin.rota.partials.person-fields', ['label' => 'Leader', 'chosen' => 'leaderId', 'typed' => 'leader'])

@if($editingService->isMorning())
<fieldset class="border-t border-gray-200 pt-4">
    <legend class="float-left mb-3 w-full font-semibold text-gray-900">Children’s talk</legend>
    <div class="clear-both space-y-4">
        @include('livewire.admin.rota.partials.person-fields', ['label' => 'Speaker', 'chosen' => 'childrensTalkSpeakerId', 'typed' => 'childrensTalkSpeaker'])
        <div class="grid gap-4 sm:grid-cols-2">
            <x-input label="Series" wire:model="serviceForm.childrensTalkSeries" list="rota-talk-series" autocomplete="off" />
            <x-input label="Title" wire:model="serviceForm.childrensTalkTitle" autocomplete="off" />
        </div>
    </div>
</fieldset>

<fieldset class="border-t border-gray-200 pt-4">
    <legend class="float-left mb-3 w-full font-semibold text-gray-900">Mission slot</legend>
    <div class="clear-both space-y-4">
        <div class="grid gap-4 sm:grid-cols-2">
            <x-input label="Speaker" wire:model="serviceForm.missionSpeaker" list="rota-names" autocomplete="off" />
            <x-input label="Partner" wire:model="serviceForm.missionPartner" list="rota-partners" autocomplete="off" />
        </div>
    </div>
</fieldset>
@else
    <x-textarea label="Prayer topics" wire:model="serviceForm.prayerTopics" rows="2" maxlength="500" />
@endif

<x-input label="Bible reader" wire:model="serviceForm.reader" list="rota-names" autocomplete="off" />

<fieldset class="border-t border-gray-200 pt-4">
    <legend class="float-left mb-3 w-full font-semibold text-gray-900">Sermon</legend>
    <div class="clear-both space-y-4">
        @include('livewire.admin.rota.partials.person-fields', ['label' => 'Preacher', 'chosen' => 'preacherId', 'typed' => 'visitingPreacher'])
        <div class="grid gap-4 sm:grid-cols-2">
            <x-input label="Series" wire:model="serviceForm.sermonSeries" list="rota-sermon-series" autocomplete="off" />
            <x-input label="Title" wire:model="serviceForm.sermonTitle" autocomplete="off" />
        </div>
        <x-input label="Passage" wire:model="serviceForm.passage" placeholder="e.g. John 3:16-21" autocomplete="off" />
    </div>
</fieldset>

<fieldset class="border-t border-gray-200 pt-4">
    <legend class="float-left mb-3 w-full font-semibold text-gray-900">Communion</legend>
    <div class="clear-both space-y-4">
        <x-checkbox label="Communion at this service" wire:model="serviceForm.communion" />
        <div wire:show="serviceForm.communion" wire:cloak class="grid gap-4 sm:grid-cols-2">
            <x-input label="Leading" wire:model="serviceForm.communionLeader" list="rota-names" autocomplete="off" />
            <x-input label="Praying" wire:model="serviceForm.communionPrayer" list="rota-names" autocomplete="off" />
            <div class="sm:col-span-2">
                <x-input label="Distributing" wire:model="serviceForm.communionDistribution" placeholder="Names, with commas between them" autocomplete="off" />
            </div>
        </div>
    </div>
</fieldset>

<fieldset class="border-t border-gray-200 pt-4">
    <legend class="float-left mb-3 w-full font-semibold text-gray-900">Needs cover</legend>
    <div class="clear-both grid grid-cols-2 gap-3">
        @foreach(\App\Enums\RotaRole::at($editingService->service, communion: true) as $role)
            <div @if(in_array($role, \App\Enums\RotaRole::communion(), true)) wire:show="serviceForm.communion" wire:cloak @endif>
                <x-checkbox :label="$role->label()" wire:model="serviceForm.needsCover" :value="$role->value" :id="'needs-cover-'.$role->value" />
            </div>
        @endforeach
    </div>
</fieldset>
