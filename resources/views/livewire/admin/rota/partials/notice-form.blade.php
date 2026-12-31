<form wire:submit="saveNotice" class="mt-3 space-y-3" data-print-hide data-notice-form>
    <x-textarea :label="$label" wire:model="text" id="notice-text" rows="3" maxlength="1000" autofocus hint="A sentence or two, as it should be read out." />
    <div class="flex gap-2">
        <x-form-button variant="primary" icon="check" loading-label="Saving..." wire:target="saveNotice">Save</x-form-button>
        <x-form-button type="button" variant="outline" wire:click="closeNotice">Cancel</x-form-button>
    </div>
</form>
