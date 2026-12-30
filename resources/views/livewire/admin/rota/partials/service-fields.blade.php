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

<div class="grid gap-4 sm:grid-cols-2">
    <x-input label="Children’s talk" wire:model="serviceForm.childrensTalkSpeaker" list="rota-names" autocomplete="off" hint="Who is giving it" />
    <x-input label="Children’s talk passage or subject" wire:model="serviceForm.childrensTalkSubject" autocomplete="off" />
</div>

<x-checkbox label="Communion" wire:model="serviceForm.communion" />

<fieldset>
    <legend class="mb-2 text-sm font-medium text-gray-700">Needs cover</legend>
    <div class="grid grid-cols-2 gap-3">
        @foreach(\App\Enums\RotaRole::cases() as $role)
            <x-checkbox :label="$role->label()" wire:model="serviceForm.needsCover" :value="$role->value" :id="'needs-cover-'.$role->value" />
        @endforeach
    </div>
</fieldset>
