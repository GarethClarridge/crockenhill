<datalist id="rota-names">
    @foreach($nameSuggestions as $suggestion)<option value="{{ $suggestion }}"></option>@endforeach
</datalist>

<div class="space-y-3">
    <x-checkbox label="Not held here" wire:model="serviceForm.notHeldHere" />
    <div wire:show="serviceForm.notHeldHere" wire:cloak>
        <x-input label="Why, or where instead" wire:model="serviceForm.notHeldReason" placeholder="e.g. 5 Churches" />
    </div>
</div>

<x-input label="Leader" wire:model="serviceForm.leader" list="rota-names" autocomplete="off" />

<div class="grid gap-4 sm:grid-cols-2">
    <x-select label="Preacher" wire:model="serviceForm.preacherId" placeholder="Not chosen, or a visitor" :options="$preacherOptions" />
    <div wire:show="! serviceForm.preacherId">
        <x-input label="Or a visitor’s name" id="serviceForm-visitingPreacher" wire:model="serviceForm.visitingPreacher" autocomplete="off" />
    </div>
</div>

<x-input label="Passage to be preached on" wire:model="serviceForm.passage" placeholder="e.g. John 3:16-21" autocomplete="off" />

<x-input label="Bible reader" wire:model="serviceForm.reader" list="rota-names" autocomplete="off" />

@if($editingService->isMorning())
    <datalist id="rota-partners">
        @foreach($partnerSuggestions as $partner)<option value="{{ $partner }}"></option>@endforeach
    </datalist>
    <div class="grid gap-4 sm:grid-cols-2">
        <x-input label="Children’s talk" wire:model="serviceForm.childrensTalkSpeaker" list="rota-names" autocomplete="off" hint="Who is giving it" />
        <x-input label="Children’s talk passage or subject" wire:model="serviceForm.childrensTalkSubject" autocomplete="off" />
        <x-input label="Mission" wire:model="serviceForm.missionSpeaker" list="rota-names" autocomplete="off" hint="Who is giving it" />
        <x-input label="Mission partner" wire:model="serviceForm.missionPartner" list="rota-partners" autocomplete="off" />
    </div>
@else
    <x-textarea label="Prayer topics" wire:model="serviceForm.prayerTopics" rows="2" maxlength="500" />
@endif

<div class="space-y-3">
    <x-checkbox label="Communion" wire:model="serviceForm.communion" />
    <div wire:show="serviceForm.communion" wire:cloak class="grid gap-4 sm:grid-cols-2">
        <x-input label="Leading communion" wire:model="serviceForm.communionLeader" list="rota-names" autocomplete="off" />
        <x-input label="Praying at communion" wire:model="serviceForm.communionPrayer" list="rota-names" autocomplete="off" />
        <div class="sm:col-span-2">
            <x-input label="Distributing communion" wire:model="serviceForm.communionDistribution" autocomplete="off" placeholder="Names, with commas between them" />
        </div>
    </div>
</div>

<fieldset>
    <legend class="mb-2 text-sm font-medium text-gray-700">Needs cover</legend>
    <div class="grid grid-cols-2 gap-3">
        @foreach(\App\Enums\RotaRole::at($editingService->service, communion: true) as $role)
            <div @if(in_array($role, \App\Enums\RotaRole::communion(), true)) wire:show="serviceForm.communion" wire:cloak @endif>
                <x-checkbox :label="$role->label()" wire:model="serviceForm.needsCover" :value="$role->value" :id="'needs-cover-'.$role->value" />
            </div>
        @endforeach
    </div>
</fieldset>
